<?php

namespace USIPS\NCMEC\Service\Incident;

use USIPS\NCMEC\Exception\FlaggedTombstonedOwner;
use USIPS\NCMEC\Entity\Incident;
use USIPS\NCMEC\Util\TimeLimit;
use XF\Entity\Post;
use XF\Entity\Report;
use XF\Entity\Thread;
use XF\Entity\User;
use XF\Mvc\Entity\Entity;
use XF\Service\AbstractService;
use XF\Service\Report\CommenterService;

abstract class AbstractFlagger extends AbstractService
{
    /** @var Entity|null */
    protected $content;

    /** @var User|null */
    protected $contentUser;

    /** @var Creator|null */
    protected $creator;

    /** Set when the flag owner is a mapped pseudonym member whose account is gone. */
    protected $tombstonedOwner = false;

    public function __construct(\XF\App $app)
    {
        parent::__construct($app);
    }

    abstract protected function collectAdditionalContent(User $user): array;

    public function flag(): ?Incident
    {
        $actor = \XF::visitor();
        if (!$actor->user_id)
        {
            return null;
        }

        if (!$this->content)
        {
            return null;
        }

        $contentUser = $this->contentUser;
        if (!$contentUser)
        {
            return null;
        }

        /** @var Creator $creator */
        $creator = $this->service(Creator::class);
        $this->creator = $creator;

        $incident = $this->findExistingIncident($actor->user_id);
        if ($incident)
        {
            $creator->setIncident($incident);
        }
        else
        {
            $incident = $creator->createIncident($actor->user_id, $actor->username, null);
        }

        if (!$incident)
        {
            return null;
        }

        $primaryItem = $this->buildContentItem($this->content, $contentUser);
        $contentItems = [$primaryItem];

        // Mandatory reporting: failures must reach the moderator and the error
        // log. Never swallow them into a "flagged" success on an empty incident.
        $primaryTombstoned = $this->tombstonedOwner;
        $additionalItems = $this->collectAdditionalContent($contentUser);
        // Only the primary content's owner controls the loud tombstone
        // outcome; unrelated tombstoned queue content must not poison it.
        $this->tombstonedOwner = $primaryTombstoned;
        if ($additionalItems)
        {
            $contentItems = $this->mergeContentItems($contentItems, $additionalItems);
        }

        $creator->associateContentByIds($contentItems);
        $creator->associateUsersByIds([$contentUser->user_id]);

        $incident->fastUpdate('last_update_date', \XF::$time);

        $this->queueAssociationJobs($incident->incident_id, $contentItems);

        $this->closeReportsForContent($contentItems, $incident);

        $this->deleteContent($contentItems);

        if ($this->tombstonedOwner)
        {
            // The content is flagged (locked decision): the incident holds the
            // evidence rows under a placeholder owner. Fail loudly afterwards —
            // never report a clean success for an owner that cannot be linked.
            $failure = new FlaggedTombstonedOwner((int) $incident->incident_id);
            \XF::logException($failure, false);
            throw $failure;
        }

        return $incident;
    }

    protected function deleteContent(array $contentItems): void
    {
        if ($this->creator)
        {
            $this->creator->deleteContent($contentItems);
        }
    }

    protected function resolveContentUser(): ?User
    {
        if (!$this->content)
        {
            return null;
        }
        return $this->extractContentOwner($this->content);
    }

    /**
     * Resolve the real member behind pseudonymous post content through the
     * IdentityAccess choke point. Returns null when the post has no pseudonym
     * mapping or the mapping is guest-authored (flagging then behaves exactly
     * as it does for any guest content). A mapping that names a member whose
     * account is gone still flags: the caller gets an unsaved placeholder owner
     * carrying the raw id and a `[deleted #N]` byline, the incident records the
     * evidence without a user-level association, and flag() fails loudly once
     * the evidence is committed.
     */
    protected function pseudonymOwnerForFlag(Post $post): ?User
    {
        $postId = (int) $post->post_id;
        if ($postId < 1 || (int) $post->user_id !== 0)
        {
            return null;
        }

        $identityAccess = \USIPS\NCMEC\Util\PseudonymIdentity::identityAccess($this->db());
        if (!$identityAccess)
        {
            return null;
        }

        $owners = $identityAccess->memberOwnerIdsByPostIdForIncidentAssociation([$postId]);
        if (!array_key_exists($postId, $owners))
        {
            return null;
        }

        $ownerId = (int) $owners[$postId];
        if ($ownerId < 1)
        {
            return null;
        }

        $owner = $this->em()->find('XF:User', $ownerId);
        if (!$owner)
        {
            $this->tombstonedOwner = true;
            $owner = $this->em()->create('XF:User');
            $owner->set('user_id', $ownerId, ['forceSet' => true]);
            $owner->username = $this->deletedOwnerUsername($ownerId);
        }

        return $owner;
    }

    protected function buildContentItem(Entity $entity, User $owner): array
    {
        // If entity is a Thread, we should associate the first post instead
        if ($entity instanceof Thread && $entity->first_post_id)
        {
            $firstPost = $entity->FirstPost;
            if (!$firstPost instanceof Post)
            {
                $firstPost = $this->em()->find('XF:Post', $entity->first_post_id);
            }

            if ($firstPost instanceof Post)
            {
                $entity = $firstPost;
            }
        }

        return [
            'content_type' => $entity->getEntityContentType(),
            'content_id' => $entity->getEntityId(),
            'user_id' => $owner->user_id,
            'username' => \XF\Util\Str::substr($owner->username, 0, 50),
        ];
    }

    protected function findExistingIncident(int $moderatorId): ?Incident
    {
        // Incidents only get finalized_on on successful submission; while their case is
        // finalizing or halted, association is refused, so start a fresh incident instead.
        $incidents = $this->finder('USIPS\NCMEC:Incident')
            ->with('Case')
            ->where('user_id', $moderatorId)
            ->where('finalized_on', null)
            ->order('last_update_date', 'DESC')
            ->fetch(20);

        foreach ($incidents as $incident)
        {
            $case = $incident->case_id ? $incident->Case : null;
            if (!$incident->case_id || ($case && !$case->finalized_on && !$case->submitted_on))
            {
                return $incident;
            }
        }

        return null;
    }

    /** Placeholder byline for a mapped owner whose account is gone. */
    protected function deletedOwnerUsername(int $userId): string
    {
        return '[deleted #' . $userId . ']';
    }

    protected function queueAssociationJobs(int $incidentId, array $contentItems): void
    {
        $jobManager = $this->app->jobManager();

        // Default time limit for user association (can be overridden or logic changed if needed)
        $timeLimitSeconds = TimeLimit::getDefaultSeconds();

        // Serialize content references only; real owner ids and usernames are
        // resolved at run time and must never sit in xf_job/xf_failed_job.
        $jobItems = [];
        foreach ($contentItems as $item)
        {
            if (empty($item['content_type']) || empty($item['content_id']))
            {
                continue;
            }

            $jobItems[] = [
                'content_type' => $item['content_type'],
                'content_id' => (int) $item['content_id'],
            ];
        }

        $jobManager->enqueue('USIPS\NCMEC:AssociateContent', [
            'incident_id' => $incidentId,
            'content_items' => $jobItems,
            'time_limit_seconds' => 0,
        ]);

        $jobManager->enqueue('USIPS\NCMEC:AssociateUser', [
            'incident_id' => $incidentId,
            'content_items' => $jobItems,
            'resolve_users_from_content' => true,
            'time_limit_seconds' => $timeLimitSeconds,
        ]);
    }

    protected function mergeContentItems(array $existing, array $additional): array
    {
        $indexed = [];

        foreach ($existing as $item)
        {
            $key = $item['content_type'] . '-' . $item['content_id'];
            $indexed[$key] = $item;
        }

        foreach ($additional as $item)
        {
            if (!isset($item['content_type'], $item['content_id']))
            {
                continue;
            }

            $key = $item['content_type'] . '-' . $item['content_id'];
            if (!isset($indexed[$key]))
            {
                $indexed[$key] = $item;
            }
        }

        return array_values($indexed);
    }

    protected function collectUserContentItems(User $user, int $timeLimitSeconds): array
    {
        $items = [];
        $cutoffTime = ($timeLimitSeconds === 0) ? 0 : (\XF::$time - $timeLimitSeconds);

        // Collect posts
        $posts = $this->finder('XF:Post')
            ->where('user_id', $user->user_id)
            ->where('post_date', '>=', $cutoffTime)
            ->fetch();

        foreach ($posts as $post)
        {
            $items[] = $this->buildContentItem($post, $user);
        }

        // Collect threads
        $threads = $this->finder('XF:Thread')
            ->where('user_id', $user->user_id)
            ->where('post_date', '>=', $cutoffTime)
            ->fetch();

        foreach ($threads as $thread)
        {
            if ($thread->first_post_id)
            {
                $firstPost = $thread->FirstPost ?: $this->em()->find('XF:Post', $thread->first_post_id);
                if ($firstPost instanceof \XF\Entity\Post)
                {
                    $items[] = $this->buildContentItem($firstPost, $user);
                }
            }
        }

        // Collect profile posts
        $profilePosts = $this->finder('XF:ProfilePost')
            ->where('user_id', $user->user_id)
            ->where('post_date', '>=', $cutoffTime)
            ->fetch();

        foreach ($profilePosts as $profilePost)
        {
            $items[] = $this->buildContentItem($profilePost, $user);
        }

        // Collect profile post comments
        $profilePostComments = $this->finder('XF:ProfilePostComment')
            ->where('user_id', $user->user_id)
            ->where('comment_date', '>=', $cutoffTime)
            ->fetch();

        foreach ($profilePostComments as $comment)
        {
            $items[] = $this->buildContentItem($comment, $user);
        }

        return $items;
    }

    protected function extractContentOwner(Entity $entity): ?User
    {
        if ($entity instanceof User)
        {
            return $entity;
        }

        if (isset($entity->User) && $entity->User instanceof User)
        {
            return $entity->User;
        }

        if ($entity instanceof Post)
        {
            $pseudonymOwner = $this->pseudonymOwnerForFlag($entity);
            if ($pseudonymOwner)
            {
                return $pseudonymOwner;
            }
        }

        if ($entity instanceof Thread && $entity->first_post_id)
        {
            $firstPost = $entity->FirstPost;
            if (!$firstPost instanceof Post)
            {
                $firstPost = $this->em()->find('XF:Post', $entity->first_post_id);
            }

            if ($firstPost instanceof Post)
            {
                $pseudonymOwner = $this->pseudonymOwnerForFlag($firstPost);
                if ($pseudonymOwner)
                {
                    return $pseudonymOwner;
                }
            }
        }

        if ($entity->isValidColumn('user_id'))
        {
            $userId = (int) $entity->get('user_id');
            if ($userId)
            {
                return $this->em()->find('XF:User', $userId);
            }
        }

        return null;
    }

    protected function closeReportsForContent(array $contentItems, Incident $incident, array $processed = []): void
    {
        if ($this->creator)
        {
            $this->creator->setIncident($incident);
            $this->creator->closeReportsForContent($contentItems, $processed);
        }
    }
}
