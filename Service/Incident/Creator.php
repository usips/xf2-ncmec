<?php

namespace USIPS\NCMEC\Service\Incident;

use USIPS\NCMEC\Entity\Incident;
use USIPS\NCMEC\Exception\IncidentAssociationBatchFailure;
use USIPS\NCMEC\RecoveryDisposition;
use USIPS\NCMEC\Util\TimeLimit;
use XF\Entity\Attachment;
use XF\Entity\Post;
use XF\Entity\Report;
use XF\Entity\Thread;
use XF\Entity\User;
use XF\Mvc\Entity\Entity;
use XF\Service\AbstractService;
use XF\Service\Report\CommenterService;
use XF\Util\Str;

class Creator extends AbstractService
{
    protected $incident;
    protected function withIncidentAssociationTransaction(callable $callback)
    {
        $incidentId = $this->incident ? (int)$this->incident->incident_id : 0;
        return RecoveryDisposition::withIncidentAssociationTransaction($this->app, $incidentId, $callback);
    }

    protected function withAssociationItemTransaction(callable $callback)
    {
        try
        {
            return RecoveryDisposition::withTransaction($this->db(), $callback);
        }
        catch (\Throwable $e)
        {
            // Entity::save() catches Exception but not Error; an Error after
            // source insertion can leave a rolled-back entity attached to the
            // manager. Make later reads reflect the restored database state.
            $this->em()->clearEntityCache();
            throw $e;
        }
    }

    public function __construct(\XF\App $app)
    {
        parent::__construct($app);
    }

    public function setIncident(Incident $incident)
    {
        $this->incident = $incident;
    }

    public function createIncident($userId, $username, $title = null)
    {
        $this->db()->beginTransaction();

        if (!$title || !trim($title))
        {
            $title = 'Incident created on ' . \XF::language()->dateTime(\XF::$time);
        }

        $incident = $this->em()->create('USIPS\NCMEC:Incident');
        $incident->title = $title;
        $incident->user_id = $userId;
        $incident->username = \XF\Util\Str::substr($username, 0, 50);
        $incident->save();

        $this->setIncident($incident);

        $this->db()->commit();

        return $incident;
    }

    // Attachment association methods
    public function associateAttachments(iterable $attachments)
    {
        return $this->withIncidentAssociationTransaction(function () use ($attachments)
        {
            return $this->associateAttachmentsUnlocked($attachments);
        });
    }

    private function associateAttachmentsUnlocked(iterable $attachments)
    {
        $dataIds = [];

        foreach ($attachments as $attachment)
        {
            if (!$attachment instanceof Attachment || !$attachment->Data)
            {
                continue;
            }

            $dataId = (int) $attachment->Data->data_id;
            if ($dataId)
            {
                $dataIds[] = $dataId;
            }
        }

        if ($dataIds)
        {
            $this->associateAttachmentsByDataIds(array_unique($dataIds));
        }
    }

    public function disassociateAttachments(array $dataIds)
    {
        return $this->withIncidentAssociationTransaction(function () use ($dataIds)
        {
            return $this->disassociateAttachmentsUnlocked($dataIds);
        });
    }

    private function disassociateAttachmentsUnlocked(array $dataIds)
    {
        $attachmentManager = $this->service('USIPS\NCMEC:Incident\AttachmentManager');
        
        foreach ($dataIds as $dataId)
        {
            $attachmentManager->removeAttachmentFromIncident($this->incident->incident_id, $dataId);
        }
    }

    /**
     * Associate arbitrary attachment payloads by data id and ensure uploader users are linked.
     */
    public function associateAttachmentsByDataIds(array $dataIds)
    {
        return $this->withIncidentAssociationTransaction(function () use ($dataIds)
        {
            return $this->associateAttachmentsByDataIdsUnlocked($dataIds);
        });
    }

    private function associateAttachmentsByDataIdsUnlocked(array $dataIds)
    {
        $dataIds = array_unique(array_map('intval', $dataIds));
        if (!$dataIds)
        {
            return;
        }

        $attachmentManager = $this->service('USIPS\NCMEC:Incident\AttachmentManager');

        $attachmentDataSet = $this->finder('XF:AttachmentData')
            ->where('data_id', $dataIds)
            ->with('User')
            ->fetch();

        if (!$attachmentDataSet)
        {
            return;
        }

        $identityAccess = $this->pseudonymIdentityAccess();
        $uploaderIdsByDataId = $identityAccess
            ? $identityAccess->attachmentOwnerIdsByDataIdForIncidentAssociation($dataIds)
            : [];
        $userIds = [];
        $failures = [];

        foreach ($attachmentDataSet as $data)
        {
            $dataId = (int) $data->data_id;
            try
            {
                $this->withAssociationItemTransaction(function () use ($data, $dataId, $uploaderIdsByDataId, $attachmentManager, &$userIds): void
                {
                    $userId = array_key_exists($dataId, $uploaderIdsByDataId)
                        ? (int) $uploaderIdsByDataId[$dataId]
                        : (int) $data->user_id;
                    if (!$userId)
                    {
                        return;
                    }

                    $user = $data->User && (int) $data->User->user_id === $userId
                        ? $data->User
                        : $this->em()->find('XF:User', $userId);
                    $username = $user
                        ? Str::substr($user->username, 0, 50)
                        : $this->deletedOwnerUsername($userId);

                    $created = $attachmentManager->addAttachmentToIncident(
                        $this->incident->incident_id,
                        $dataId,
                        $userId,
                        $username
                    );

                    if ($created)
                    {
                        $attachmentManager->updateIncidentCount($dataId);
                    }

                    $userIds[] = $userId;
                });
            }
            // Only validation (PrintableException) failures are isolated per item; any other
            // error may leave the transaction unusable, so it aborts the whole batch to keep evidence consistent.
            catch (\XF\PrintableException $e)
            {
                $failures[] = 'attachment data #' . $dataId;
                \XF::logException($e, false, 'NCMEC incident attachment association failed for data #' . $dataId . ': ');
            }
        }

        if ($userIds)
        {
            $this->associateUsersByIds(array_unique($userIds));
        }

        $this->throwIfAssociationFailed($failures);
    }

    // User association methods
    /**
     * Ensure each attachment uploader is recorded as an incident user without duplicating logic.
     */
    public function associateAttachmentUsers(iterable $attachments)
    {
        return $this->withIncidentAssociationTransaction(function () use ($attachments)
        {
            return $this->associateAttachmentUsersUnlocked($attachments);
        });
    }

    private function associateAttachmentUsersUnlocked(iterable $attachments)
    {
        $attachmentList = [];
        $dataIds = [];
        foreach ($attachments as $attachment)
        {
            if (!$attachment instanceof Attachment || !$attachment->Data)
            {
                continue;
            }
            $attachmentList[] = $attachment;
            $dataIds[] = (int) $attachment->Data->data_id;
        }

        $identityAccess = $this->pseudonymIdentityAccess();
        $uploaderIdsByDataId = $identityAccess
            ? $identityAccess->attachmentOwnerIdsByDataIdForIncidentAssociation($dataIds)
            : [];
        $userIds = [];

        foreach ($attachmentList as $attachment)
        {
            $dataId = (int) $attachment->Data->data_id;
            $userId = array_key_exists($dataId, $uploaderIdsByDataId)
                ? (int) $uploaderIdsByDataId[$dataId]
                : (int) $attachment->Data->user_id;
            if ($userId)
            {
                $userIds[] = $userId;
            }
        }

        if ($userIds)
        {
            $this->associateUsersByIds(array_unique($userIds));
        }
    }

    /**
     * Link users to the active incident, refreshing usernames and user-field state as needed.
     */
    public function associateUsersByIds(array $userIds)
    {
        return $this->withIncidentAssociationTransaction(function () use ($userIds)
        {
            return $this->associateUsersByIdsUnlocked($userIds);
        });
    }

    private function associateUsersByIdsUnlocked(array $userIds)
    {
        $userIds = array_unique(array_map('intval', $userIds));
        if (!$userIds)
        {
            return;
        }

        /** @var \USIPS\NCMEC\Service\UserField $userFieldService */
        $userFieldService = $this->service('USIPS\NCMEC:UserField');

        foreach ($userIds as $userId)
        {
            $user = $this->em()->find('XF:User', $userId);
            if (!$user)
            {
                continue;
            }

            $desiredUsername = Str::substr($user->username, 0, 50);

            $existing = $this->finder('USIPS\NCMEC:IncidentUser')
                ->where('incident_id', $this->incident->incident_id)
                ->where('user_id', $userId)
                ->fetchOne();

            if ($existing)
            {
                if ($existing->username !== $desiredUsername)
                {
                    $existing->username = $desiredUsername;
                    $existing->save();
                }

                continue;
            }

            $incidentUser = $this->em()->create('USIPS\NCMEC:IncidentUser');
            $incidentUser->incident_id = $this->incident->incident_id;
            $incidentUser->user_id = $userId;
            $incidentUser->username = $desiredUsername;
            $incidentUser->save();

            $userFieldService->updateIncidentField($userId, true);
        }

        /** @var \USIPS\NCMEC\Service\UserPromotion $userPromotionService */
        $userPromotionService = $this->service('USIPS\NCMEC:UserPromotion');
        $userPromotionService->updateUsers($userIds);
    }

    /**
     * High-level helper that links a user and, optionally, their recent content and attachments.
     */
    public function associateUserCascade(int $userId, ?int $timeLimitSeconds = null, bool $includeContent = true, bool $includeAttachments = true): void
    {
        $this->withIncidentAssociationTransaction(function () use ($userId, $timeLimitSeconds, $includeContent, $includeAttachments)
        {
            $this->associateUserCascadeUnlocked($userId, $timeLimitSeconds, $includeContent, $includeAttachments);
        });
    }

    private function associateUserCascadeUnlocked(int $userId, ?int $timeLimitSeconds = null, bool $includeContent = true, bool $includeAttachments = true): void
    {
        $userId = (int) $userId;
        if (!$userId)
        {
            return;
        }

        $limit = TimeLimit::resolve($timeLimitSeconds);

        $this->associateUsersByIds([$userId]);

        if ($includeContent)
        {
            $contentItems = $this->collectUserContentWithinTimeLimit($userId, $limit);
            if ($contentItems)
            {
                $this->associateContentCascade($contentItems);
                $this->closeReportsForContent($contentItems);
                $this->deleteContent($contentItems);
            }
        }

        if ($includeAttachments)
        {
            $attachmentDataIds = $this->collectUserAttachmentDataWithinTimeLimit($userId, $limit);
            if ($attachmentDataIds)
            {
                $this->associateAttachmentsByDataIds($attachmentDataIds);
            }
        }
    }

    public function disassociateUsers(array $userIds)
    {
        return $this->withIncidentAssociationTransaction(function () use ($userIds)
        {
            return $this->disassociateUsersUnlocked($userIds);
        });
    }

    private function disassociateUsersUnlocked(array $userIds)
    {
        if (!$userIds)
        {
            return;
        }

        // Find all content associated with this incident and the specified users
        $incidentContents = $this->finder('USIPS\NCMEC:IncidentContent')
            ->where('incident_id', $this->incident->incident_id)
            ->where('user_id', $userIds)
            ->fetch();

        // Collect content pairs
        $contentPairs = [];
        foreach ($incidentContents as $ic)
        {
            $contentPairs[] = [$ic->content_type, $ic->content_id];
        }

        // Disassociate the content
        $this->disassociateContent($contentPairs);

        // Remove any attachment data rows that were directly linked to the user (including drafts)
        $incidentAttachments = $this->finder('USIPS\NCMEC:IncidentAttachmentData')
            ->where('incident_id', $this->incident->incident_id)
            ->where('user_id', $userIds)
            ->fetch();

        if ($incidentAttachments->count())
        {
            $dataIds = $incidentAttachments->pluckNamed('data_id');
            $this->disassociateAttachments($dataIds);
        }

        // Finally, disassociate the users
        $this->db()->delete('xf_usips_ncmec_incident_user', 'incident_id = ? AND user_id IN (' . $this->db()->quote($userIds) . ')', $this->incident->incident_id);

        // Update user field for each disassociated user
        $userFieldService = $this->service('USIPS\NCMEC:UserField');
        foreach ($userIds as $userId)
        {
            $stillInIncident = $userFieldService->checkUserInAnyIncident($userId);
            $userFieldService->updateIncidentField($userId, $stillInIncident);
        }

        /** @var \USIPS\NCMEC\Service\UserPromotion $userPromotionService */
        $userPromotionService = $this->service('USIPS\NCMEC:UserPromotion');
        $userPromotionService->updateUsers($userIds);
    }

    // Content association methods
    public function associateContent(iterable $attachments)
    {
        return $this->withIncidentAssociationTransaction(function () use ($attachments)
        {
            return $this->associateContentUnlocked($attachments);
        });
    }

    private function associateContentUnlocked(iterable $attachments)
    {
        $contentKeys = [];
        foreach ($attachments as $attachment)
        {
            if ($attachment->content_id != 0)
            {
                $key = $attachment->content_type . '-' . $attachment->content_id;
                if (!isset($contentKeys[$key]))
                {
                    $contentKeys[$key] = [
                        'content_type' => $attachment->content_type,
                        'content_id' => $attachment->content_id,
                        'attachment' => $attachment
                    ];
                }
            }
        }

        $postIds = [];
        foreach ($contentKeys as $data)
        {
            if ($data['content_type'] === 'post')
            {
                $postIds[] = (int) $data['content_id'];
            }
        }
        $identityAccess = $this->pseudonymIdentityAccess();
        $authorIdsByPostId = ($identityAccess && $postIds)
            ? $identityAccess->memberOwnerIdsByPostIdForIncidentAssociation($postIds)
            : [];
        $userIds = [];
        $failures = [];
        $recorded = [];

        foreach ($contentKeys as $key => $data)
        {
            try
            {
                $this->withAssociationItemTransaction(function () use ($key, $data, $authorIdsByPostId, &$userIds, &$recorded): void
                {
                    $entity = $this->getContentEntity($data['content_type']);
                    if (!$entity)
                    {
                        return;
                    }

                    $content = $this->em()->find($entity, $data['content_id']);
                    if (!$content)
                    {
                        return;
                    }

                    $contentId = (int) $data['content_id'];
                    $hasPseudonymMapping = $data['content_type'] === 'post'
                        && array_key_exists($contentId, $authorIdsByPostId);
                    $userId = $hasPseudonymMapping
                        ? (int) $authorIdsByPostId[$contentId]
                        : (int) $content->user_id;
                    if (!$userId)
                    {
                        // Skipped items must not come back in the result: callers
                        // close reports for everything returned, and nothing was
                        // recorded for this content.
                        return;
                    }
                    $user = $content->User && (int) $content->User->user_id === $userId
                        ? $content->User
                        : $this->em()->find('XF:User', $userId);
                    $username = $user
                        ? Str::substr($user->username, 0, 50)
                        : $this->deletedOwnerUsername($userId);

                    // Refresh stale public-owner rows so an earlier zero-owner association
                    // cannot survive after the private NCMEC attribution is available.
                    $existing = $this->finder('USIPS\NCMEC:IncidentContent')
                        ->where('incident_id', $this->incident->incident_id)
                        ->where('content_type', $data['content_type'])
                        ->where('content_id', $data['content_id'])
                        ->fetchOne();
                    if ($existing)
                    {
                        $changed = false;
                        if ((int) $existing->user_id !== $userId)
                        {
                            $existing->user_id = $userId;
                            $changed = true;
                        }
                        // A placeholder byline must never replace a recorded real
                        // one; it only fills rows that have no better attribution.
                        if ($existing->username !== $username
                            && !(!$user && !$this->isDeletedOwnerPlaceholder($existing->username)))
                        {
                            $existing->username = $username;
                            $changed = true;
                        }
                        if ($changed)
                        {
                            $existing->save();
                        }
                    }
                    else
                    {
                        $incidentContent = $this->em()->create('USIPS\NCMEC:IncidentContent');
                        $incidentContent->incident_id = $this->incident->incident_id;
                        $incidentContent->content_type = $data['content_type'];
                        $incidentContent->content_id = $data['content_id'];
                        $incidentContent->user_id = $userId;
                        $incidentContent->username = $username;
                        $incidentContent->save();
                    }

                    // Only a private pseudonym attribution authorizes linking the
                    // author as an incident user here. Public content authors are
                    // linked by the caller's own user-association step; flagging
                    // every public author of attachment-bearing content over-links.
                    if ($hasPseudonymMapping)
                    {
                        $userIds[] = $userId;
                    }

                    $recorded[$key] = $data;
                });
            }
            // Only validation (PrintableException) failures are isolated per item; any other
            // error may leave the transaction unusable, so it aborts the whole batch to keep evidence consistent.
            catch (\XF\PrintableException $e)
            {
                $failures[] = $data['content_type'] . ' #' . (int) $data['content_id'];
                \XF::logException($e, false, 'NCMEC incident content association failed for '
                    . $data['content_type'] . ' #' . (int) $data['content_id'] . ': ');
            }
        }

        if ($userIds)
        {
            $this->associateUsersByIds(array_unique($userIds));
        }

        $this->throwIfAssociationFailed($failures);

        return array_values($recorded);
    }

    /**
     * Attach content records to the incident, hydrating missing owner details when possible.
     */
    public function associateContentByIds(array $contentItems)
    {
        return $this->withIncidentAssociationTransaction(function () use ($contentItems)
        {
            return $this->associateContentByIdsUnlocked($contentItems);
        });
    }

    private function associateContentByIdsUnlocked(array $contentItems)
    {
        $pendingUserIds = [];
        $postIds = [];
        foreach ($contentItems as $contentData)
        {
            if (($contentData['content_type'] ?? null) === 'post' && !empty($contentData['content_id']))
            {
                $postIds[] = (int) $contentData['content_id'];
            }
        }
        $identityAccess = $this->pseudonymIdentityAccess();
        $authorIdsByPostId = ($identityAccess && $postIds)
            ? $identityAccess->memberOwnerIdsByPostIdForIncidentAssociation($postIds)
            : [];

        $failures = [];
        foreach ($contentItems as $contentData)
        {
            try
            {
                $this->withAssociationItemTransaction(function () use ($contentData, $authorIdsByPostId, &$pendingUserIds): void
                {
                    if (empty($contentData['content_type']) || empty($contentData['content_id']))
                    {
                        return;
                    }

                    $contentType = $contentData['content_type'];
                    $contentId = (int) $contentData['content_id'];
                    $userId = isset($contentData['user_id']) ? (int) $contentData['user_id'] : 0;
                    $username = $contentData['username'] ?? '';
                    if ($contentType === 'post' && array_key_exists($contentId, $authorIdsByPostId)
                        && (int) $authorIdsByPostId[$contentId] > 0)
                    {
                        $userId = (int) $authorIdsByPostId[$contentId];
                        $author = $this->em()->find('XF:User', $userId);
                        $username = $author
                            ? Str::substr($author->username, 0, 50)
                            : $this->deletedOwnerUsername($userId);
                    }

                    if (!$userId || $username === '')
                    {
                        $entity = $this->findContentEntityInstance($contentType, $contentId);
                        if ($entity)
                        {
                            $owner = $this->resolveContentOwner($entity);
                            if ($owner)
                            {
                                if (!$userId)
                                {
                                    $userId = $owner->user_id;
                                }
                                if ($username === '')
                                {
                                    $username = Str::substr($owner->username, 0, 50);
                                }
                            }
                        }
                    }

                    if (!$userId)
                    {
                        return;
                    }
                    if ($username === '')
                    {
                        // The preserved owner account no longer exists; keep the
                        // attribution instead of recording an empty byline.
                        $username = $this->deletedOwnerUsername($userId);
                    }

                    $username = Str::substr($username, 0, 50);

                    $existing = $this->finder('USIPS\NCMEC:IncidentContent')
                        ->where('incident_id', $this->incident->incident_id)
                        ->where('content_type', $contentType)
                        ->where('content_id', $contentId)
                        ->fetchOne();

                    if ($existing)
                    {
                        // A placeholder byline must never replace a recorded real
                        // one; it only fills rows that have no better attribution.
                        $keepUsername = $this->isDeletedOwnerPlaceholder($username)
                            && !$this->isDeletedOwnerPlaceholder($existing->username);
                        if ((int) $existing->user_id !== $userId || ($existing->username !== $username && !$keepUsername))
                        {
                            $existing->user_id = $userId;
                            if (!$keepUsername)
                            {
                                $existing->username = $username;
                            }
                            $existing->save();
                        }

                        $pendingUserIds[] = $userId;
                        return;
                    }

                    $incidentContent = $this->em()->create('USIPS\NCMEC:IncidentContent');
                    $incidentContent->incident_id = $this->incident->incident_id;
                    $incidentContent->content_type = $contentType;
                    $incidentContent->content_id = $contentId;
                    $incidentContent->user_id = $userId;
                    $incidentContent->username = $username;
                    $incidentContent->save();
                    $pendingUserIds[] = $userId;
                });
            }
            // Only validation (PrintableException) failures are isolated per item; any other
            // error may leave the transaction unusable, so it aborts the whole batch to keep evidence consistent.
            catch (\XF\PrintableException $e)
            {
                $failures[] = ($contentData['content_type'] ?? '?') . ' #' . (int) ($contentData['content_id'] ?? 0);
                \XF::logException($e, false, 'NCMEC incident content association failed for '
                    . ($contentData['content_type'] ?? '?') . ' #' . (int) ($contentData['content_id'] ?? 0) . ': ');
            }
        }

        if ($pendingUserIds)
        {
            $this->associateUsersByIds(array_unique($pendingUserIds));
        }

        $this->throwIfAssociationFailed($failures);
    }

    /**
     * Associate content while cascading any attachment and uploader relationships in one pass.
     */
    public function associateContentCascade(array $contentItems): void
    {
        $this->withIncidentAssociationTransaction(function () use ($contentItems)
        {
            $this->associateContentCascadeUnlocked($contentItems);
        });
    }

    private function associateContentCascadeUnlocked(array $contentItems): void
    {
        $normalized = $this->normalizeContentItems($contentItems);
        if (!$normalized)
        {
            return;
        }

        $prepared = [];
        $attachmentDataIds = [];
        $postIds = [];
        $userIds = [];

        foreach ($normalized as $item)
        {
            $contentType = $item['content_type'];
            $contentId = $item['content_id'];
            if ($contentType === 'post')
            {
                $postIds[] = $contentId;
            }

            $entity = $this->findContentEntityInstance($contentType, $contentId);
            if (!$entity)
            {
                continue;
            }

            $owner = null;
            if (!empty($item['user_id']) && !empty($item['username']))
            {
                $owner = $this->em()->find('XF:User', (int) $item['user_id']);
            }
            if (!$owner)
            {
                $owner = $this->resolveContentOwner($entity);
            }

            $userId = $owner ? $owner->user_id : (int) ($item['user_id'] ?? 0);
            $username = $item['username'] ?? '';
            if ($username === '' && $owner)
            {
                $username = Str::substr($owner->username, 0, 50);
            }

            if ($userId)
            {
                $userIds[] = $userId;
            }

            $prepared[] = [
                'content_type' => $contentType,
                'content_id' => $contentId,
                'user_id' => $userId,
                'username' => $username,
            ];

            $attachments = $this->finder('XF:Attachment')
                ->where('content_type', $contentType)
                ->where('content_id', $contentId)
                ->with(['Data', 'Data.User'])
                ->fetch();

            /** @var Attachment $attachment */
            foreach ($attachments as $attachment)
            {
                if (!$attachment->Data)
                {
                    continue;
                }

                $attachmentDataIds[] = $attachment->Data->data_id;

                if ($attachment->Data->user_id)
                {
                    $userIds[] = (int) $attachment->Data->user_id;
                }
            }
        }

        $identityAccess = $this->pseudonymIdentityAccess();
        if ($identityAccess && $postIds)
        {
            $authorIdsByPostId = $identityAccess->memberOwnerIdsByPostIdForIncidentAssociation($postIds);
            foreach ($prepared as &$item)
            {
                $postId = (int) $item['content_id'];
                if ($item['content_type'] !== 'post' || !array_key_exists($postId, $authorIdsByPostId)
                    || (int) $authorIdsByPostId[$postId] < 1)
                {
                    continue;
                }

                $userId = (int) $authorIdsByPostId[$postId];
                $item['user_id'] = $userId;
                $userIds[] = $userId;
                $author = $this->em()->find('XF:User', $userId);
                $item['username'] = $author ? Str::substr($author->username, 0, 50) : '';
            }
            unset($item);
        }
        if ($identityAccess && $attachmentDataIds)
        {
            $userIds = array_merge($userIds,
                $identityAccess->attachmentOwnerIdsForPreservation($attachmentDataIds));
        }

        if ($prepared)
        {
            $this->associateContentByIds($prepared);
        }

        if ($userIds)
        {
            $this->associateUsersByIds(array_unique(array_filter($userIds)));
        }

        if ($attachmentDataIds)
        {
            $this->associateAttachmentsByDataIds(array_unique($attachmentDataIds));
        }
    }

    public function disassociateContent($contentPairs)
    {
        return $this->withIncidentAssociationTransaction(function () use ($contentPairs)
        {
            return $this->disassociateContentUnlocked($contentPairs);
        });
    }

    private function disassociateContentUnlocked($contentPairs)
    {
        if (!$contentPairs)
        {
            return;
        }

        // Find all attachments on this content
        $attachmentConditions = [];
        foreach ($contentPairs as [$contentType, $contentId])
        {
            $attachmentConditions[] = ['content_type' => $contentType, 'content_id' => $contentId];
        }
        $attachments = $this->finder('XF:Attachment')
            ->whereOr($attachmentConditions)
            ->fetch();

        $dataIds = [];
        foreach ($attachments as $attachment)
        {
            $dataIds[] = $attachment->data_id;
        }

        // Disassociate attachment data
        if ($dataIds)
        {
            $this->disassociateAttachments($dataIds);
        }

        // Disassociate content
        foreach ($contentPairs as [$contentType, $contentId])
        {
            $this->db()->delete('xf_usips_ncmec_incident_content', 'incident_id = ? AND content_type = ? AND content_id = ?', [$this->incident->incident_id, $contentType, $contentId]);
        }
    }

    // Helper methods
    /**
     * Resolve a content type to its entity class using local overrides plus XenForo's registry.
     */
    protected function getContentEntity(string $contentType): ?string
    {
        $entities = [
            'post' => 'XF:Post',
            'thread' => null, // Explicitly excluded
            'profile_post' => 'XF:ProfilePost',
        ];

        if (array_key_exists($contentType, $entities))
        {
            return $entities[$contentType];
        }

        return \XF::app()->getContentTypeEntity($contentType, false) ?: null;
    }

    /**
     * Look up a concrete entity instance for the supplied content reference if possible.
     */
    protected function findContentEntityInstance(string $contentType, int $contentId): ?Entity
    {
        $entityClass = $this->getContentEntity($contentType);
        if (!$entityClass)
        {
            return null;
        }

        return $this->em()->find($entityClass, $contentId);
    }

    /**
     * Normalize mixed content descriptors into a predictable associative array structure.
     */
    protected function normalizeContentItems(array $contentItems): array
    {
        $normalized = [];

        foreach ($contentItems as $item)
        {
            if ($item instanceof Entity)
            {
                $contentType = $item->getEntityContentType();
                if ($contentType === 'thread')
                {
                    continue;
                }

                $normalized[] = [
                    'content_type' => $contentType,
                    'content_id' => $item->getEntityId(),
                    'user_id' => $item->isValidColumn('user_id') ? (int) $item->get('user_id') : 0,
                    'username' => '',
                ];
                continue;
            }

            if (!is_array($item))
            {
                continue;
            }

            if (isset($item['content_type'], $item['content_id']))
            {
                if ($item['content_type'] === 'thread')
                {
                    continue;
                }

                $normalized[] = [
                    'content_type' => $item['content_type'],
                    'content_id' => (int) $item['content_id'],
                    'user_id' => isset($item['user_id']) ? (int) $item['user_id'] : 0,
                    'username' => $item['username'] ?? '',
                ];
                continue;
            }

            if (count($item) >= 2)
            {
                if ($item[0] === 'thread')
                {
                    continue;
                }

                $normalized[] = [
                    'content_type' => $item[0],
                    'content_id' => (int) $item[1],
                    'user_id' => isset($item[2]) ? (int) $item[2] : 0,
                    'username' => $item[3] ?? '',
                ];
            }
        }

        return $normalized;
    }

    /**
     * Attempt to determine the owning user for an arbitrary content entity.
     */
    protected function resolveContentOwner(?Entity $entity): ?User
    {
        if (!$entity)
        {
            return null;
        }

        if ($entity instanceof User)
        {
            return $entity;
        }

        if (isset($entity->User) && $entity->User instanceof User)
        {
            return $entity->User;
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

    /**
     * Collects all content for a user within a specified time limit
     * @param int $userId The user ID to collect content for
     * @param int $timeLimitSeconds Time limit in seconds (0 = no limit)
     * @return array Array of content items with type, id, and user info
     */
    public function collectUserContentWithinTimeLimit($userId, ?int $timeLimitSeconds = null)
    {
        $userId = (int) $userId;
        if (!$userId)
        {
            return [];
        }

        $timeLimitSeconds = TimeLimit::resolve($timeLimitSeconds);
        $contentItems = [];

        // Get the user once to avoid multiple queries
        $user = $this->em()->find('XF:User', $userId);
        if (!$user)
        {
            return $contentItems;
        }

        // Only check content types we know have user_id and date fields
        $contentTypesToCheck = [
            'post',
            // 'thread', // Explicitly excluded to avoid double reporting
            'profile_post',
            'conversation_message',
            'resource_update',
            'xfmg_media',
            'xfmg_album',
            'xfmg_comment'
        ];

        foreach ($contentTypesToCheck as $contentType)
        {
            $entityClass = \XF::app()->getContentTypeEntity($contentType, false);
            if (!$entityClass)
            {
                continue;
            }

            try
            {
                // Get the date field for this content type
                $dateField = $this->getContentDateField($contentType);
                if (!$dateField)
                {
                    continue;
                }

                $finder = $this->finder($entityClass)
                    ->where('user_id', $userId);

                // Apply time limit if specified
                if ($timeLimitSeconds > 0)
                {
                    $cutoffTime = \XF::$time - $timeLimitSeconds;
                    $finder->where($dateField, '>=', $cutoffTime);
                }

                $contents = $finder->fetch();
                foreach ($contents as $content)
                {
                    $contentItems[] = [
                        'content_type' => $contentType,
                        'content_id' => $content->getEntityId(),
                        'user_id' => $content->user_id,
                        'username' => $user->username,
                        'date' => $content->{$dateField}
                    ];
                }
            }
            catch (\Exception $e)
            {
                // Skip content types that don't work with this approach
                continue;
            }
        }

        $identityAccess = $this->pseudonymIdentityAccess();
        if ($identityAccess)
        {
            $cutoffTime = $timeLimitSeconds > 0 ? max(0, \XF::$time - $timeLimitSeconds) : 0;
            $knownPosts = [];
            foreach ($contentItems as $contentItem)
            {
                if (($contentItem['content_type'] ?? null) === 'post')
                {
                    $knownPosts[(int) $contentItem['content_id']] = true;
                }
            }
            foreach ($identityAccess->postIdsForMemberPreservation($userId, $cutoffTime) as $postId)
            {
                $postId = (int) $postId;
                if ($postId > 0 && !isset($knownPosts[$postId]))
                {
                    $contentItems[] = [
                        'content_type' => 'post',
                        'content_id' => $postId,
                        'user_id' => $userId,
                        'username' => Str::substr($user->username, 0, 50),
                        'date' => null,
                    ];
                    $knownPosts[$postId] = true;
                }
            }
        }

        return $contentItems;
    }

    /**
     * Collects all attachments for a user within a specified time limit
     * @param int $userId The user ID to collect attachments for
     * @param int $timeLimitSeconds Time limit in seconds (0 = no limit) (defaults to 48 hours)
     * @return array Array of attachment data IDs
     */
    public function collectUserAttachmentDataWithinTimeLimit($userId, ?int $timeLimitSeconds = null)
    {
        $userId = (int) $userId;
        if (!$userId)
        {
            return [];
        }

        $timeLimitSeconds = TimeLimit::resolve($timeLimitSeconds);
        // Query attachment data directly since xf_attachment doesn't have user_id
        $finder = $this->finder('XF:AttachmentData')
            ->where('user_id', $userId);

        // Apply time limit if specified
        if ($timeLimitSeconds > 0)
        {
            $cutoffTime = \XF::$time - $timeLimitSeconds;
            $finder->where('upload_date', '>=', $cutoffTime);
        }

        $attachmentData = $finder->fetch();

        $dataIds = [];
        foreach ($attachmentData as $data)
        {
            $dataIds[] = $data->data_id;
        }

        $identityAccess = $this->pseudonymIdentityAccess();
        if ($identityAccess)
        {
            $cutoffTime = $timeLimitSeconds > 0 ? max(0, \XF::$time - $timeLimitSeconds) : 0;
            $dataIds = array_merge($dataIds,
                $identityAccess->attachmentDataIdsForMemberPreservation($userId, $cutoffTime));
        }

        return array_values(array_unique(array_map('intval', $dataIds)));
    }

    /** Placeholder byline for preserved attribution whose owner account is gone. */
    protected function deletedOwnerUsername(int $userId): string
    {
        return '[deleted #' . $userId . ']';
    }

    /** Whether a byline is a placeholder rather than a recorded real username. */
    protected function isDeletedOwnerPlaceholder(string $username): bool
    {
        return strpos($username, '[deleted #') === 0;
    }

    /**
     * Item-level failures surface only after the rest of the batch was
     * recorded; completing silently would lose evidence without any trace.
     *
     * @param string[] $failures
     */
    protected function throwIfAssociationFailed(array $failures): void
    {
        if ($failures)
        {
            throw new IncidentAssociationBatchFailure(
                (int)$this->incident->incident_id,
                'NCMEC incident ' . $this->incident->incident_id . ' association failed for: '
                . implode(', ', $failures)
            );
        }
    }

    protected function pseudonymIdentityAccess()
    {
        return \USIPS\NCMEC\Util\PseudonymIdentity::identityAccess(\XF::app()->db());
    }

    /**
     * Gets the appropriate date field name for a content type
     * @param string $contentType The content type
     * @return string|null The date field name or null if not applicable
     */
    protected function getContentDateField($contentType)
    {
        $dateFields = [
            'post' => 'post_date',
            // 'thread' => 'post_date', // threads use the first post date
            'profile_post' => 'post_date',
            'conversation_message' => 'message_date',
            'resource_update' => 'post_date',
            'resource_version' => 'release_date',
            'xfmg_media' => 'media_date',
            'xfmg_album' => 'album_date',
            'xfmg_comment' => 'comment_date',
        ];

        return $dateFields[$contentType] ?? null;
    }

    public function deleteContent(array $contentItems): void
    {
        // Content is no longer deleted, but hidden via Finder filtering.
        // We keep this method stub for compatibility with existing calls.
        return;
    }

    public function closeReportsForContent(array $contentItems, array $processed = []): void
    {
        foreach ($contentItems as $item)
        {
            if (empty($item['content_type']) || empty($item['content_id']))
            {
                continue;
            }

            $this->closeReportsByContentRef($item['content_type'], $item['content_id'], $processed);

            if ($item['content_type'] !== 'thread')
            {
                continue;
            }

            $thread = $this->em()->find('XF:Thread', (int) $item['content_id']);
            if (!$thread instanceof Thread || !$thread->first_post_id)
            {
                continue;
            }

            $firstPost = $thread->FirstPost;
            if (!$firstPost instanceof Post)
            {
                $firstPost = $this->em()->find('XF:Post', $thread->first_post_id);
            }

            if (!$firstPost instanceof Post)
            {
                continue;
            }

            $threadOwnerId = (int) ($item['user_id'] ?? 0);
            if ($threadOwnerId)
            {
                // A pseudonymous first post stores user_id=0; compare against
                // the privately mapped owner, not the public zero, or every
                // such comparison mismatches and first-post reports stay open.
                $firstPostOwnerId = (int) $firstPost->user_id;
                if (!$firstPostOwnerId)
                {
                    $identityAccess = $this->pseudonymIdentityAccess();
                    if ($identityAccess)
                    {
                        $firstPostId = (int) $firstPost->post_id;
                        $owners = $identityAccess->memberOwnerIdsByPostIdForIncidentAssociation([$firstPostId]);
                        $firstPostOwnerId = (int) ($owners[$firstPostId] ?? 0);
                    }
                }
                if ($firstPostOwnerId !== $threadOwnerId)
                {
                    continue;
                }
            }

            $this->closeReportsByContentRef('post', $firstPost->post_id, $processed);
        }
    }

    protected function closeReportsByContentRef(string $contentType, int $contentId, array &$processed): void
    {
        $reports = $this->finder('XF:Report')
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->where('report_state', ['open', 'assigned'])
            ->fetch();

        /** @var Report $report */
        foreach ($reports as $report)
        {
            if (isset($processed[$report->report_id]))
            {
                continue;
            }

            $this->closeReport($report);
            $processed[$report->report_id] = true;
        }
    }

    protected function closeReport(Report $report): void
    {
        $commentMessage = $this->buildIncidentReferenceMessage();

        try
        {
            /** @var CommenterService $commenter */
            $commenter = $this->service(CommenterService::class, $report);
            $commenter->setMessage($commentMessage);
            $commenter->setReportState('resolved');

            if (!$commenter->validate($errors))
            {
                \XF::logError('Failed to close report #' . $report->report_id . ' while flagging CSAM: ' . implode('; ', $errors));
                return;
            }

            $commenter->save();
            $commenter->sendNotifications();
        }
        catch (\Throwable $e)
        {
            \XF::logException($e, false, 'Failed to close report while flagging CSAM: ');
        }
    }

    protected function buildIncidentReferenceMessage(): string
    {
        $url = $this->app->router('admin')->buildLink('canonical:ncmec-incidents/view', $this->incident);
        $title = \XF::escapeString($this->incident->title);

        return sprintf('[B]Flagged as CSAM[/B] in [url="%s"]%s[/url].', $url, $title);
    }
}
