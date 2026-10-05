<?php

namespace USIPS\NCMEC\Tests\Integration;

use USIPS\NCMEC\Entity\Incident;
use USIPS\NCMEC\Job\AssociateContent;
use USIPS\NCMEC\Job\AssociateUser;
use USIPS\NCMEC\Service\Incident\Creator;
use USIPS\NCMEC\Service\Incident\ModeratorFlagger;
use XF\Job\JobResult;

/** Controllable Creator double for job failure-semantics tests. */
class FailingIncidentCreator extends Creator
{
    public static bool $failContentCascade = false;
    public static bool $failUserCascade = false;

    public function associateContentCascade(array $contentItems): void
    {
        if (self::$failContentCascade)
        {
            throw new \RuntimeException('fixture content cascade failure');
        }
        parent::associateContentCascade($contentItems);
    }

    public function associateUserCascade(int $userId, ?int $timeLimitSeconds = null, bool $includeContent = true, bool $includeAttachments = true): void
    {
        if (self::$failUserCascade)
        {
            throw new \RuntimeException('fixture user cascade failure');
        }
        parent::associateUserCascade($userId, $timeLimitSeconds, $includeContent, $includeAttachments);
    }
}

/**
 * Behavioural coverage for incident association owners: hidden (pseudonymous)
 * owners resolve through the private mapping, tombstoned owners keep their
 * attribution with a placeholder byline, one bad item cannot abort a batch,
 * and association jobs fail loudly instead of completing silently.
 */
final class IncidentCreatorOwnerTest extends RuntimeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['xf_hb_pseudonym_post', 'xf_hb_pseudonym_attachment_owner'] as $table)
        {
            self::assertTrue(\XF::db()->getSchemaManager()->tableExists($table),
                'Pseudonym owner fixtures require GuestPosts 1.4.0+: ' . $table);
        }
        FailingIncidentCreator::$failContentCascade = false;
        FailingIncidentCreator::$failUserCascade = false;
    }

    public function testHiddenOwnerResolvesThroughPseudonymMapping(): void
    {
        $fixture = $this->caseFixture();
        $ownerId = $this->subject();
        $ownerName = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $ownerId);
        [, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');

        $this->creator($fixture['incident_id'])->associateContentByIds([
            ['content_type' => 'post', 'content_id' => $postId, 'user_id' => 0, 'username' => 'Orange Cow'],
        ]);

        $row = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$fixture['incident_id'], 'post', $postId]);
        self::assertNotNull($row, 'The pseudonymous post must be recorded as incident content.');
        self::assertSame($ownerId, (int) $row['user_id'], 'The private member owner must be attributed.');
        self::assertSame($ownerName, $row['username'], 'The byline must be the real member, not the pseudonym.');
        self::assertSame(1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
            WHERE incident_id = ? AND user_id = ?', [$fixture['incident_id'], $ownerId]),
            'A pseudonym-mapped author must be linked as an incident user.');
    }

    public function testContentAssociationLinksAuthorOnlyWithPseudonymMapping(): void
    {
        $fixture = $this->caseFixture();
        $incidentId = $fixture['incident_id'];

        // Public post: author attribution is recorded, but the author must not
        // be linked as an incident user by content association alone.
        $publicAuthorId = $this->subject();
        [, $publicPostId] = $this->forumThreadPost($publicAuthorId, 'PublicAuthor');
        $publicAttachmentId = $this->attachmentFor($this->subject(), 'post', $publicPostId);
        $publicAttachment = \XF::em()->find('XF:Attachment', $publicAttachmentId);
        self::assertNotNull($publicAttachment);

        $this->creator($incidentId)->associateContent([$publicAttachment]);

        $row = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$incidentId, 'post', $publicPostId]);
        self::assertNotNull($row, 'The public post must be recorded as incident content.');
        self::assertSame($publicAuthorId, (int) $row['user_id']);
        self::assertSame(0, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
            WHERE incident_id = ? AND user_id = ?', [$incidentId, $publicAuthorId]),
            'A public author must not be linked as an incident user without a pseudonym mapping.');

        // Pseudonymous post: the mapped owner is attributed and linked.
        $hiddenOwnerId = $this->subject();
        [, $hiddenPostId] = $this->pseudonymPost($hiddenOwnerId, 'Purple Teapot');
        $hiddenAttachmentId = $this->attachmentFor($this->subject(), 'post', $hiddenPostId);
        $hiddenAttachment = \XF::em()->find('XF:Attachment', $hiddenAttachmentId);
        self::assertNotNull($hiddenAttachment);

        $this->creator($incidentId)->associateContent([$hiddenAttachment]);

        $row = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$incidentId, 'post', $hiddenPostId]);
        self::assertNotNull($row);
        self::assertSame($hiddenOwnerId, (int) $row['user_id']);
        self::assertSame(1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
            WHERE incident_id = ? AND user_id = ?', [$incidentId, $hiddenOwnerId]),
            'A pseudonym-mapped author must be linked as an incident user.');
    }

    public function testTombstonedOwnerKeepsAttributionWithPlaceholder(): void
    {
        $fixture = $this->caseFixture();
        $incidentId = $fixture['incident_id'];

        $ownerId = $this->subject();
        [, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');
        $this->tombstone($ownerId);

        $this->creator($incidentId)->associateContentByIds([
            ['content_type' => 'post', 'content_id' => $postId, 'user_id' => 0, 'username' => 'Orange Cow'],
        ]);

        $row = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$incidentId, 'post', $postId]);
        self::assertNotNull($row, 'A tombstoned owner must not drop the evidence row.');
        self::assertSame($ownerId, (int) $row['user_id'], 'The preserved attribution keeps the deleted member id.');
        self::assertSame('[deleted #' . $ownerId . ']', $row['username']);
        self::assertSame(0, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
            WHERE incident_id = ? AND user_id = ?', [$incidentId, $ownerId]),
            'A deleted member cannot be linked as an incident user.');
    }

    public function testTombstonedAttachmentUploaderKeepsPlaceholder(): void
    {
        $fixture = $this->caseFixture();
        $incidentId = $fixture['incident_id'];

        $uploaderId = $this->subject();
        $dataId = $this->insert('xf_attachment_data', ['user_id' => $uploaderId, 'filename' => 'owner-evidence.txt',
            'file_hash' => md5('tombstone'), 'file_key' => bin2hex(random_bytes(16)), 'file_size' => 9, 'attach_count' => 0]);
        $this->insert('xf_hb_pseudonym_attachment_owner', ['data_id' => $dataId, 'real_user_id' => $uploaderId,
            'create_date' => \XF::$time]);
        $this->tombstone($uploaderId);

        $this->creator($incidentId)->associateAttachmentsByDataIds([$dataId]);

        $row = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_attachment_data
            WHERE incident_id = ? AND data_id = ?', [$incidentId, $dataId]);
        self::assertNotNull($row, 'A tombstoned uploader must not drop the evidence row.');
        self::assertSame($uploaderId, (int) $row['user_id']);
        self::assertSame('[deleted #' . $uploaderId . ']', $row['username']);
    }

    public function testFlaggingPseudonymousContentResolvesTheRealOwner(): void
    {
        $actorId = $this->subject();
        \XF::setVisitor(\XF::em()->find('XF:User', $actorId));
        $ownerId = $this->subject();
        $ownerName = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $ownerId);
        [, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');
        $post = \XF::em()->find('XF:Post', $postId);
        self::assertNotNull($post);
        self::assertSame(0, (int) $post->user_id);

        $incident = (new ModeratorFlagger(\XF::app(), $post))->flag();

        self::assertInstanceOf(Incident::class, $incident,
            'Flagging pseudonymous member content must create an incident, not silently skip.');
        $row = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$incident->incident_id, 'post', $postId]);
        self::assertNotNull($row);
        self::assertSame($ownerId, (int) $row['user_id'], 'The flag must attribute the real member owner.');
        self::assertSame($ownerName, $row['username'], 'The flag must not record the pseudonym as the byline.');
        self::assertSame(1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
            WHERE incident_id = ? AND user_id = ?', [$incident->incident_id, $ownerId]),
            'The flag cascade must link the real owner as an incident user.');
    }

    public function testFlaggingPseudonymousContentWithTombstonedOwnerFailsClosed(): void
    {
        $actorId = $this->subject();
        \XF::setVisitor(\XF::em()->find('XF:User', $actorId));
        $ownerId = $this->subject();
        [, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');
        $this->tombstone($ownerId);
        $post = \XF::em()->find('XF:Post', $postId);
        self::assertNotNull($post);
        $incidentsBefore = (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident');

        $thrown = null;
        try
        {
            (new ModeratorFlagger(\XF::app(), $post))->flag();
        }
        catch (\RuntimeException $e)
        {
            $thrown = $e;
        }

        self::assertNotNull($thrown,
            'A mapped owner whose account is gone must error loudly, never degrade to the pseudonym.');
        self::assertStringContainsString('no longer exists', $thrown->getMessage());
        self::assertSame($incidentsBefore, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident'),
            'A failed flag must not create a partially attributed incident.');
    }

    public function testFlaggingGuestPseudonymousContentKeepsGuestBehavior(): void
    {
        $actorId = $this->subject();
        \XF::setVisitor(\XF::em()->find('XF:User', $actorId));
        [, $postId] = $this->pseudonymPost(0, 'Orange Cow');
        $post = \XF::em()->find('XF:Post', $postId);
        self::assertNotNull($post);
        $incidentsBefore = (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident');

        $incident = (new ModeratorFlagger(\XF::app(), $post))->flag();

        self::assertNull($incident, 'Guest-authored content has no member owner to flag, as before.');
        self::assertSame($incidentsBefore, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident'));
    }

    public function testOneItemFailureDoesNotAbortBatchAndThrows(): void
    {
        $fixture = $this->caseFixture();
        $incidentId = $fixture['incident_id'];

        $ownerId = $this->subject();
        [, $postId] = $this->pseudonymPost($ownerId);
        $badType = str_repeat('x', 30); // Exceeds the incident content type column.

        $thrown = null;
        try
        {
            $this->creator($incidentId)->associateContentByIds([
                ['content_type' => $badType, 'content_id' => 424242, 'user_id' => $ownerId, 'username' => 'BrokenItem'],
                ['content_type' => 'post', 'content_id' => $postId, 'user_id' => 0, 'username' => 'Orange Cow'],
            ]);
        }
        catch (\RuntimeException $e)
        {
            $thrown = $e;
        }

        self::assertNotNull($thrown, 'An item failure must surface instead of completing silently.');
        self::assertStringContainsString('association failed', $thrown->getMessage());
        self::assertSame(1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$incidentId, 'post', $postId]),
            'One bad item must not abort the rest of the batch.');
    }

    public function testAssociateContentJobFailsInsteadOfCompletingSilently(): void
    {
        $fixture = $this->caseFixture();
        FailingIncidentCreator::$failContentCascade = true;
        $this->swapIncidentCreator();

        $job = new AssociateContent(\XF::app(), 0, [
            'incident_id' => $fixture['incident_id'],
            'content_items' => [['content_type' => 'post', 'content_id' => 1]],
            'time_limit_seconds' => 0,
        ]);
        $result = $job->run(0.1);

        self::assertSame(JobResult::RESULT_FAILED, $result->result,
            'A failed association must be recorded as a failed job, not a silent completion.');
    }

    public function testAssociateUserJobFailsAfterIsolatingEachUser(): void
    {
        $fixture = $this->caseFixture();
        FailingIncidentCreator::$failUserCascade = true;
        $this->swapIncidentCreator();

        $firstUser = $this->subject();
        $secondUser = $this->subject();
        $data = [
            'incident_id' => $fixture['incident_id'],
            'user_ids' => [$firstUser, $secondUser],
            'time_limit_seconds' => -1,
        ];

        $result = null;
        for ($step = 0; $step < 10; $step++)
        {
            $job = new AssociateUser(\XF::app(), 0, $data);
            $result = $job->run(0.1);
            if ($result->result !== JobResult::RESULT_RESUME)
            {
                break;
            }
            $data = $result->data;
        }

        self::assertNotNull($result);
        self::assertSame(JobResult::RESULT_FAILED, $result->result,
            'Per-user failures must turn the completed rebuild into a visible failure.');
        $failedIds = array_map('intval', $result->data['failed_user_ids'] ?? []);
        sort($failedIds);
        self::assertSame([min($firstUser, $secondUser), max($firstUser, $secondUser)], $failedIds,
            'Every failing user must be recorded while the rest of the batch still runs.');
    }

    private function swapIncidentCreator(): void
    {
        $container = \XF::app()->container();
        $factories = (new \ReflectionProperty($container, 'factory'))->getValue($container);
        $current = $factories['service'][0];
        $container->factory('service', function ($class, array $params, $container) use ($current)
        {
            $resolved = ltrim(\XF::stringToClass($class, '\\%s\\Service\\%s'), '\\');
            if ($resolved === 'USIPS\\NCMEC\\Service\\Incident\\Creator')
            {
                return new FailingIncidentCreator(\XF::app(), ...$params);
            }
            return $current($class, $params, $container);
        }, false);
    }

    private function creator(int $incidentId): Creator
    {
        $creator = \XF::app()->service('USIPS\\NCMEC:Incident\\Creator');
        $creator->setIncident(\XF::em()->find('USIPS\\NCMEC:Incident', $incidentId));
        return $creator;
    }

    /** @return array{0:int,1:int} [thread_id, post_id] */
    private function forumThreadPost(int $userId, string $username): array
    {
        $nodeId = $this->insert('xf_node', ['title' => 'NCMEC owner fixture forum', 'description' => '', 'node_type_id' => 'Forum']);
        $this->insert('xf_forum', ['node_id' => $nodeId, 'forum_type_id' => 'discussion', 'type_config' => '[]']);
        $threadId = $this->insert('xf_thread', ['node_id' => $nodeId, 'title' => 'NCMEC owner fixture thread',
            'user_id' => $userId, 'username' => $username, 'post_date' => \XF::$time,
            'last_post_date' => \XF::$time, 'discussion_state' => 'visible', 'discussion_type' => 'discussion', 'reply_count' => 0]);
        $postId = $this->insert('xf_post', ['thread_id' => $threadId, 'user_id' => $userId, 'username' => $username,
            'post_date' => \XF::$time, 'message' => 'Owner fixture post', 'message_state' => 'visible', 'position' => 0]);
        \XF::db()->update('xf_thread', ['first_post_id' => $postId, 'last_post_id' => $postId], 'thread_id = ?', $threadId);
        return [$threadId, $postId];
    }

    /** @return array{0:int,1:int} [thread_id, post_id] */
    private function pseudonymPost(int $ownerId, string $pseudonym = 'Orange Cow'): array
    {
        [$threadId, $postId] = $this->forumThreadPost(0, $pseudonym);
        $this->insert('xf_hb_pseudonym_post', [
            'post_id' => $postId,
            'thread_id' => $threadId,
            'pseudo_id' => 321,
            'avatar_set' => 'generic',
            'real_user_id' => $ownerId,
            'create_date' => \XF::$time,
        ]);
        return [$threadId, $postId];
    }

    private function attachmentFor(int $uploaderId, string $contentType, int $contentId): int
    {
        $dataId = $this->insert('xf_attachment_data', ['user_id' => $uploaderId, 'filename' => 'owner-fixture.txt',
            'file_hash' => md5('owner fixture' . $contentId), 'file_key' => bin2hex(random_bytes(16)),
            'file_size' => 13, 'attach_count' => 1]);
        return $this->insert('xf_attachment', ['data_id' => $dataId, 'content_type' => $contentType,
            'content_id' => $contentId, 'attach_date' => \XF::$time]);
    }

    private function tombstone(int $userId): void
    {
        $db = \XF::db();
        $db->delete('xf_user_option', 'user_id = ?', $userId);
        $db->delete('xf_user_profile', 'user_id = ?', $userId);
        $db->delete('xf_user', 'user_id = ?', $userId);
        \XF::em()->clearEntityCache();
    }
}
