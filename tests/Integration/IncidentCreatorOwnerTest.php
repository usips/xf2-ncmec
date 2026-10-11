<?php

namespace USIPS\NCMEC\Tests\Integration;

use USIPS\NCMEC\Entity\Incident;
use USIPS\NCMEC\Exception\FlaggedTombstonedOwner;
use USIPS\NCMEC\Job\AssociateContent;
use USIPS\NCMEC\Job\AssociateUser;
use USIPS\NCMEC\Preservation;
use USIPS\NCMEC\Service\Incident\Creator;
use USIPS\NCMEC\Service\Incident\ModeratorFlagger;
use USIPS\NCMEC\SubmissionCleanup;
use XF\Job\JobResult;

/** Controllable Creator double for job failure-semantics tests. */
class FailingIncidentCreator extends Creator
{
    public static bool $failContentCascade = false;
    public static bool $failUserCascade = false;
    public static bool $skipUserCascade = false;
    public static ?\Throwable $failAfterContentOwnerLookup = null;
    public static ?\Throwable $failAfterAttachmentOwnerLookup = null;
    public static array $userCascadeCalls = [];

    public function associateContentCascade(array $contentItems): void
    {
        if (self::$failContentCascade)
        {
            throw new \RuntimeException('fixture content cascade failure');
        }
        parent::associateContentCascade($contentItems);
        $failure = self::$failAfterContentOwnerLookup;
        self::$failAfterContentOwnerLookup = null;
        if ($failure)
        {
            throw $failure;
        }
    }

    public function associateAttachmentsByDataIds(array $dataIds)
    {
        parent::associateAttachmentsByDataIds($dataIds);
        $failure = self::$failAfterAttachmentOwnerLookup;
        self::$failAfterAttachmentOwnerLookup = null;
        if ($failure)
        {
            throw $failure;
        }
    }

    public function associateUserCascade(int $userId, ?int $timeLimitSeconds = null, bool $includeContent = true, bool $includeAttachments = true): void
    {
        self::$userCascadeCalls[] = $userId;
        if (self::$failUserCascade)
        {
            throw new \RuntimeException('fixture user cascade failure');
        }
        if (self::$skipUserCascade)
        {
            return;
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
        FailingIncidentCreator::$skipUserCascade = false;
        FailingIncidentCreator::$failAfterContentOwnerLookup = null;
        FailingIncidentCreator::$failAfterAttachmentOwnerLookup = null;
        FailingIncidentCreator::$userCascadeCalls = [];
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

    public function testFlaggingPseudonymousContentWithTombstonedOwnerFlagsWithPlaceholder(): void
    {
        $actorId = $this->subject();
        \XF::setVisitor(\XF::em()->find('XF:User', $actorId));
        $actorName = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $actorId);
        $ownerId = $this->subject();
        $ownerName = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $ownerId);
        [, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');
        $this->tombstone($ownerId);
        $post = \XF::em()->find('XF:Post', $postId);
        self::assertNotNull($post);
        $incidentsBefore = (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident');
        $errorLogWatermark = (int) \XF::db()->fetchOne('SELECT COALESCE(MAX(error_id), 0) FROM xf_error_log');

        $thrown = null;
        try
        {
            (new ModeratorFlagger(\XF::app(), $post))->flag();
        }
        catch (FlaggedTombstonedOwner $e)
        {
            $thrown = $e;
        }

        // Locked decision: flag anyway with a placeholder owner, then fail loudly.
        self::assertNotNull($thrown,
            'A mapped owner whose account is gone must fail loudly after the evidence is recorded.');
        $incidentId = $thrown->getIncidentId();
        self::assertGreaterThan(0, $incidentId);
        self::assertSame(
            'The pseudonym owner account no longer exists. Evidence was recorded with a placeholder owner'
            . ' and must be reviewed manually.',
            $thrown->getMessage(),
            'The public exception message must stay generic; the incident id is available only through its getter.'
        );
        self::assertStringContainsString('placeholder owner', $thrown->getMessage());
        self::assertStringContainsString('must be reviewed manually', $thrown->getMessage());
        self::assertStringNotContainsString('incident', strtolower($thrown->getMessage()));
        self::assertStringNotContainsString((string) $incidentId, $thrown->getMessage());
        self::assertStringNotContainsString((string) $ownerId, $thrown->getMessage());
        self::assertStringNotContainsString($actorName, $thrown->getMessage());
        self::assertStringNotContainsString($ownerName, $thrown->getMessage());
        self::assertStringNotContainsString('Orange Cow', $thrown->getMessage());
        self::assertSame($incidentId, $thrown->getIncidentId());
        self::assertSame($incidentsBefore + 1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident'),
            'Deleted-owner CSAM content is still flagged: the incident must be created.');

        self::assertSame(1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident WHERE incident_id = ?', $incidentId));
        $row = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$incidentId, 'post', $postId]);
        self::assertNotNull($row, 'The evidence row must be recorded on the incident.');
        self::assertSame($ownerId, (int) $row['user_id'], 'The raw owner id stays on the gated content row.');
        self::assertSame('[deleted #' . $ownerId . ']', $row['username']);
        self::assertSame(0, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
            WHERE incident_id = ? AND user_id = ?', [$incidentId, $ownerId]),
            'A deleted member cannot get a user-level association.');
        $this->assertTombstonedFlagErrorLogWasSafelyRecorded(
            $thrown, $errorLogWatermark, 1, $ownerId, $ownerName, $actorName, 'Orange Cow'
        );
    }

    public function testFlaggingSkipsOpenIncidentInFinalizingCase(): void
    {
        $actorId = $this->subject();
        \XF::setVisitor(\XF::em()->find('XF:User', $actorId));
        $actorName = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $actorId);

        // Halted or mid-upload: the case is finalized but its incidents never are.
        $caseId = $this->insert('xf_usips_ncmec_case', ['title' => 'Finalizing case', 'user_id' => $actorId,
            'username' => $actorName, 'incident_type' => 'Child Pornography (possession, manufacture, and distribution)',
            'report_annotations' => '[]', 'finalized_on' => \XF::$time]);
        $staleIncidentId = $this->insert('xf_usips_ncmec_incident', ['case_id' => $caseId,
            'title' => 'Incident in finalizing case', 'user_id' => $actorId, 'username' => $actorName,
            'last_update_date' => \XF::$time + 60]);

        $ownerId = $this->subject();
        [, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');
        $post = \XF::em()->find('XF:Post', $postId);
        self::assertNotNull($post);

        $incident = (new ModeratorFlagger(\XF::app(), $post))->flag();

        self::assertInstanceOf(Incident::class, $incident, 'Flagging must not fail on a finalizing case.');
        self::assertNotSame($staleIncidentId, (int) $incident->incident_id,
            'An incident whose case is closed to changes must not be reused.');
        self::assertSame(0, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ?', $staleIncidentId));
    }

    public function testIncidentIsClosedToChangesOnceItsCaseIsFinalizingOrSubmitted(): void
    {
        $actorId = $this->subject();
        $actorName = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $actorId);
        $closedStates = [
            'open' => [[], false],
            'finalizing' => [['finalized_on' => \XF::$time], true],
            'submitted-not-finalized' => [['submitted_on' => \XF::$time], true],
        ];

        foreach ($closedStates as $label => [$caseState, $expectedClosed])
        {
            $caseId = $this->insert('xf_usips_ncmec_case', $caseState + ['title' => $label, 'user_id' => $actorId,
                'username' => $actorName, 'incident_type' => 'Child Pornography (possession, manufacture, and distribution)',
                'report_annotations' => '[]']);
            $incidentId = $this->insert('xf_usips_ncmec_incident', ['case_id' => $caseId, 'title' => $label,
                'user_id' => $actorId, 'username' => $actorName]);
            \XF::em()->clearEntityCache();

            $incident = \XF::em()->find('USIPS\\NCMEC:Incident', $incidentId);
            self::assertSame($expectedClosed, $incident->isClosedToChanges(), $label);
        }
    }

    public function testSubmittedCaseRejectsAssociationWithPhrasedErrorAndKeepsCallerTransaction(): void
    {
        $actorId = $this->subject();
        $actorName = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $actorId);
        $caseId = $this->insert('xf_usips_ncmec_case', ['title' => 'Submitted case', 'user_id' => $actorId,
            'username' => $actorName, 'incident_type' => 'Child Pornography (possession, manufacture, and distribution)',
            'report_annotations' => '[]', 'submitted_on' => \XF::$time]);
        $incidentId = $this->insert('xf_usips_ncmec_incident', ['case_id' => $caseId, 'title' => 'Submitted incident',
            'user_id' => $actorId, 'username' => $actorName]);
        $ownerId = $this->subject();
        [, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');

        $db = \XF::db();
        self::assertTrue($db->inTransaction());
        $db->update('xf_user', ['username' => 'OuterCallerMarker'], 'user_id = ?', $ownerId);

        try
        {
            $this->creator($incidentId)->associateContentByIds([
                ['content_type' => 'post', 'content_id' => $postId, 'user_id' => 0, 'username' => 'Orange Cow'],
            ]);
            self::fail('A submitted-but-not-finalized case must reject evidence changes.');
        }
        catch (\USIPS\NCMEC\Exception\CaseClosedToChanges $e)
        {
            self::assertInstanceOf(\XF\PrintableException::class, $e, 'Admins get a phrased error, not a raw RuntimeException.');
        }

        self::assertTrue($db->inTransaction(), 'The rejection must not abort the unrelated caller transaction.');
        self::assertSame('OuterCallerMarker', $db->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $ownerId));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content WHERE incident_id = ?', $incidentId));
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

    public static function associationJobFailureCases(): array
    {
        return [
            'content exception' => ['content', 'exception'],
            'content error with previous' => ['content', 'error-chain'],
            'attachment exception' => ['attachment', 'exception'],
            'attachment error with previous' => ['attachment', 'error-chain'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('associationJobFailureCases')]
    public function testAssociationJobsPersistGenericFailuresAfterPrivateOwnerLookup(string $jobType, string $failureType): void
    {
        $ownerId = $this->subject();
        $ownerName = (string) \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $ownerId);
        $ownerMarker = $ownerName . '|PRIVATE_OWNER_ID=' . $ownerId;
        $incidentId = 0;
        $jobId = 0;
        $jobClass = '';
        $expectedFailureMessage = '';
        $assertOwnerRecorded = null;

        if ($jobType === 'content')
        {
            $actorId = $this->subject();
            \XF::setVisitor(\XF::em()->find('XF:User', $actorId));
            [, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');
            $post = \XF::em()->find('XF:Post', $postId);
            $incident = (new ModeratorFlagger(\XF::app(), $post))->flag();
            self::assertInstanceOf(Incident::class, $incident);
            $incidentId = (int) $incident->incident_id;
            $jobClass = 'USIPS\NCMEC:AssociateContent';
            $jobRows = array_values(array_filter(
                \XF::db()->fetchAll('SELECT * FROM xf_job WHERE execute_class = ? ORDER BY job_id', $jobClass),
                static function (array $row) use ($incidentId, $postId): bool {
                    $data = @unserialize($row['execute_data'], ['allowed_classes' => false]);
                    if (!is_array($data) || (int) ($data['incident_id'] ?? 0) !== $incidentId)
                    {
                        return false;
                    }
                    foreach ($data['content_items'] ?? [] as $item)
                    {
                        if ((int) ($item['content_id'] ?? 0) === $postId)
                        {
                            return true;
                        }
                    }
                    return false;
                }
            ));
            self::assertCount(1, $jobRows, 'Select only the flag-created job for this incident and post.');
            $jobId = (int) $jobRows[0]['job_id'];

            // Force the selected manager job to perform the private owner
            // lookup again from the current pseudonym mapping.
            \XF::db()->delete('xf_usips_ncmec_incident_content',
                'incident_id = ? AND content_type = ? AND content_id = ?', [$incidentId, 'post', $postId]);
            \XF::db()->delete('xf_usips_ncmec_incident_user',
                'incident_id = ? AND user_id = ?', [$incidentId, $ownerId]);
            \XF::em()->clearEntityCache();

            $assertOwnerRecorded = static function () use ($incidentId, $postId, $ownerId, $ownerName): void {
                $content = \XF::db()->fetchRow('SELECT user_id, username FROM xf_usips_ncmec_incident_content
                    WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$incidentId, 'post', $postId]);
                self::assertNotEmpty($content, 'The manager job must resolve the owner from the current pseudonym mapping.');
                self::assertSame($ownerId, (int) $content['user_id']);
                self::assertSame($ownerName, $content['username']);
                self::assertSame(1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
                    WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$incidentId, 'post', $postId]));
                self::assertSame(1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
                    WHERE incident_id = ? AND user_id = ?', [$incidentId, $ownerId]));
            };
            $expectedFailureMessage = 'NCMEC content association failed. Retry after review.';
        }
        elseif ($jobType === 'attachment')
        {
            $fixture = $this->caseFixture();
            $incidentId = (int) $fixture['incident_id'];
            $dataId = $this->evidence($fixture, false);
            \XF::db()->delete('xf_usips_ncmec_incident_attachment_data',
                'incident_id = ? AND data_id = ?', [$incidentId, $dataId]);
            \XF::db()->update('xf_attachment_data', ['user_id' => 0], 'data_id = ?', $dataId);
            $this->insert('xf_hb_pseudonym_attachment_owner', [
                'data_id' => $dataId,
                'real_user_id' => $ownerId,
                'create_date' => \XF::$time,
            ]);
            \XF::db()->delete('xf_usips_ncmec_incident_user',
                'incident_id = ? AND user_id = ?', [$incidentId, $ownerId]);
            \XF::em()->clearEntityCache();

            $jobClass = 'USIPS\NCMEC:AssociateAttachmentData';
            $jobId = (int) \XF::app()->jobManager()->enqueue($jobClass, [
                'incident_id' => $incidentId,
                'attachment_data_ids' => [$dataId],
                'time_limit_seconds' => 0,
            ], true);
            $assertOwnerRecorded = static function () use ($incidentId, $dataId, $ownerId, $ownerName): void {
                $attachment = \XF::db()->fetchRow('SELECT user_id, username FROM xf_usips_ncmec_incident_attachment_data
                    WHERE incident_id = ? AND data_id = ?', [$incidentId, $dataId]);
                self::assertNotEmpty($attachment, 'The manager job must resolve the uploader from its private mapping.');
                self::assertSame($ownerId, (int) $attachment['user_id']);
                self::assertSame($ownerName, $attachment['username']);
                self::assertSame(1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_attachment_data
                    WHERE incident_id = ? AND data_id = ?', [$incidentId, $dataId]));
                self::assertSame(1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
                    WHERE incident_id = ? AND user_id = ?', [$incidentId, $ownerId]));
            };
            $expectedFailureMessage = 'NCMEC attachment association failed. Retry after review.';
        }
        else
        {
            self::fail('Unknown association job fixture: ' . $jobType);
        }

        $failure = $failureType === 'error-chain'
            ? new \Error('Injected owner-bearing error ' . $ownerMarker, 0,
                new \RuntimeException('Injected previous owner-bearing exception ' . $ownerMarker))
            : new \RuntimeException('Injected owner-bearing exception ' . $ownerMarker);
        if ($jobType === 'content')
        {
            FailingIncidentCreator::$failAfterContentOwnerLookup = $failure;
        }
        else
        {
            FailingIncidentCreator::$failAfterAttachmentOwnerLookup = $failure;
        }
        $this->swapIncidentCreator();

        $this->assertManagerAssociationFailureIsPrivateAndRetryable(
            $jobId,
            $jobClass,
            $incidentId,
            $ownerName,
            $ownerMarker,
            $expectedFailureMessage,
            $assertOwnerRecorded
        );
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
        $failureMessage = $result->exception ? $result->exception->getMessage() : '';
        self::assertStringContainsString((string) $firstUser, $failureMessage);
        self::assertStringContainsString((string) $secondUser, $failureMessage);
        self::assertSame(min($firstUser, $secondUser) - 1, (int) ($result->data['start'] ?? 0),
            'The retry data must rewind start so a reattempt revisits the failed ids.');
        self::assertSame([], $result->data['failed_user_ids'] ?? null,
            'The retry data must clear the recorded failures so a clean retry can complete.');

        // A retry with the persisted data reprocesses the failed ids and, once
        // the underlying failure is gone, completes instead of skipping them.
        FailingIncidentCreator::$failUserCascade = false;
        $retryResult = null;
        $retryData = $result->data;
        for ($step = 0; $step < 10; $step++)
        {
            $job = new AssociateUser(\XF::app(), 0, $retryData);
            $retryResult = $job->run(0.1);
            if ($retryResult->result !== JobResult::RESULT_RESUME)
            {
                break;
            }
            $retryData = $retryResult->data;
        }

        self::assertNotNull($retryResult);
        self::assertSame(JobResult::RESULT_COMPLETED, $retryResult->result,
            'The retried job must reprocess the failed ids and complete.');
        foreach ([$firstUser, $secondUser] as $userId)
        {
            self::assertSame(1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
                WHERE incident_id = ? AND user_id = ?', [$fixture['incident_id'], $userId]),
                'The retried job must associate the previously failed user.');
        }
    }

    public function testAssociateContentReturnsOnlyRecordedItems(): void
    {
        $fixture = $this->caseFixture();
        $incidentId = $fixture['incident_id'];

        // Guest content (user_id=0, no mapping) records nothing and must not
        // come back: callers close reports for every returned item.
        [, $guestPostId] = $this->forumThreadPost(0, 'PlainGuest');
        $guestAttachment = \XF::em()->find('XF:Attachment', $this->attachmentFor(0, 'post', $guestPostId));
        self::assertNotNull($guestAttachment);

        $memberId = $this->subject();
        [, $memberPostId] = $this->forumThreadPost($memberId, 'MemberAuthor');
        $memberAttachment = \XF::em()->find('XF:Attachment', $this->attachmentFor($memberId, 'post', $memberPostId));
        self::assertNotNull($memberAttachment);

        $returned = $this->creator($incidentId)->associateContent([$guestAttachment, $memberAttachment]);
        $returnedKeys = [];
        foreach ($returned as $item)
        {
            $returnedKeys[] = $item['content_type'] . '-' . $item['content_id'];
        }

        self::assertContains('post-' . $memberPostId, $returnedKeys,
            'Recorded content must be returned for report closing.');
        self::assertNotContains('post-' . $guestPostId, $returnedKeys,
            'Skipped content must not be returned; nothing was recorded for it.');
        self::assertSame(0, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$incidentId, 'post', $guestPostId]));
    }

    public function testPlaceholderBylineNeverReplacesRecordedUsername(): void
    {
        $fixture = $this->caseFixture();
        $incidentId = $fixture['incident_id'];

        $ownerId = $this->subject();
        $ownerName = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $ownerId);
        [, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');

        // Record the real byline while the account exists.
        $this->creator($incidentId)->associateContentByIds([
            ['content_type' => 'post', 'content_id' => $postId, 'user_id' => 0, 'username' => 'Orange Cow'],
        ]);
        $row = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$incidentId, 'post', $postId]);
        self::assertSame($ownerName, $row['username']);

        // After the account is gone, re-association must not overwrite it.
        $this->tombstone($ownerId);
        $this->creator($incidentId)->associateContentByIds([
            ['content_type' => 'post', 'content_id' => $postId, 'user_id' => 0, 'username' => 'Orange Cow'],
        ]);
        $row = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$incidentId, 'post', $postId]);
        self::assertSame($ownerId, (int) $row['user_id']);
        self::assertSame($ownerName, $row['username'],
            'A placeholder byline must never replace a recorded real username.');

        // Same guarantee through the attachment-driven association path.
        $secondOwnerId = $this->subject();
        $secondOwnerName = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $secondOwnerId);
        [, $secondPostId] = $this->pseudonymPost($secondOwnerId, 'Purple Teapot');
        $attachment = \XF::em()->find('XF:Attachment', $this->attachmentFor($this->subject(), 'post', $secondPostId));
        self::assertNotNull($attachment);

        $this->creator($incidentId)->associateContent([$attachment]);
        $row = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$incidentId, 'post', $secondPostId]);
        self::assertSame($secondOwnerName, $row['username']);

        $this->tombstone($secondOwnerId);
        \XF::em()->clearEntityCache();
        $this->creator($incidentId)->associateContent([$attachment]);
        $row = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$incidentId, 'post', $secondPostId]);
        self::assertSame($secondOwnerName, $row['username'],
            'The attachment-driven path must also keep the recorded real username.');
    }

    public function testCloseReportsForContentResolvesPseudonymousFirstPostOwner(): void
    {
        $actorId = $this->subject();
        \XF::setVisitor(\XF::em()->find('XF:User', $actorId));
        $fixture = $this->caseFixture();
        $incidentId = $fixture['incident_id'];

        $ownerId = $this->subject();
        [$threadId, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');

        $reportId = $this->insert('xf_report', [
            'content_type' => 'post',
            'content_id' => $postId,
            'content_user_id' => 0,
            'content_info' => '',
            'first_report_date' => \XF::$time,
            'report_state' => 'open',
            'assigned_user_id' => 0,
            'last_modified_date' => \XF::$time,
        ]);

        // The thread item carries the privately resolved owner id while the
        // first post publicly stores user_id=0; the owner check must resolve
        // the mapping instead of comparing 0 to the real owner id.
        $this->creator($incidentId)->closeReportsForContent([
            ['content_type' => 'thread', 'content_id' => $threadId, 'user_id' => $ownerId],
        ]);

        self::assertSame('resolved', \XF::db()->fetchOne('SELECT report_state FROM xf_report WHERE report_id = ?', $reportId),
            'The first-post report must close when the pseudonym mapping names the thread owner.');
        self::assertGreaterThan(0, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_report_comment WHERE report_id = ?', $reportId),
            'The closure must leave an incident reference comment.');
    }

    public function testFlagQueuesAssociationJobsWithContentIdsOnly(): void
    {
        $actorId = $this->subject();
        \XF::setVisitor(\XF::em()->find('XF:User', $actorId));
        $ownerId = $this->subject();
        $ownerName = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $ownerId);
        [, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');
        $post = \XF::em()->find('XF:Post', $postId);
        self::assertNotNull($post);

        $incident = (new ModeratorFlagger(\XF::app(), $post))->flag();
        self::assertInstanceOf(Incident::class, $incident);

        $jobs = array_values(array_filter(
            \XF::db()->fetchAll('SELECT * FROM xf_job WHERE execute_class = ?', 'USIPS\NCMEC:AssociateContent'),
            static function (array $job) use ($incident): bool {
                $data = unserialize($job['execute_data']);
                return (int) ($data['incident_id'] ?? 0) === (int) $incident->incident_id;
            }
        ));
        self::assertNotEmpty($jobs, 'Flagging must queue the content association job.');
        foreach ($jobs as $job)
        {
            self::assertStringNotContainsString($ownerName, $job['execute_data'],
                'Job payloads must never serialize the real owner username.');
            $data = unserialize($job['execute_data']);
            self::assertIsArray($data['content_items'] ?? null);
            foreach ($data['content_items'] as $item)
            {
                self::assertArrayNotHasKey('user_id', $item,
                    'Job payloads must never serialize the real owner id.');
                self::assertArrayNotHasKey('username', $item);
                self::assertArrayHasKey('content_type', $item);
                self::assertArrayHasKey('content_id', $item);
            }
        }

        $userJobs = array_values(array_filter(
            \XF::db()->fetchAll('SELECT * FROM xf_job WHERE execute_class = ?', 'USIPS\NCMEC:AssociateUser'),
            static function (array $job) use ($incident): bool {
                $data = unserialize($job['execute_data']);
                return (int) ($data['incident_id'] ?? 0) === (int) $incident->incident_id;
            }
        ));
        self::assertNotEmpty($userJobs, 'Flagging must queue the user-content cascade job.');
        foreach ($userJobs as $job)
        {
            self::assertStringNotContainsString($ownerName, $job['execute_data'],
                'Flag-created user cascade payloads must never serialize the real owner username.');
            $data = unserialize($job['execute_data']);
            self::assertTrue($data['resolve_users_from_content'] ?? false,
                'Flag-created owner cascades must resolve their owner from incident content at run time.');
            self::assertSame($incident->incident_id, (int) $data['incident_id']);
            self::assertArrayNotHasKey('user_ids', $data,
                'The private owner id must not be queued as a user id.');
            self::assertArrayNotHasKey('username', $data);
            self::assertIsArray($data['content_items'] ?? null);
            foreach ($data['content_items'] as $item)
            {
                self::assertSame(['content_type', 'content_id'], array_keys($item));
                self::assertArrayNotHasKey('user_id', $item);
                self::assertArrayNotHasKey('username', $item);
            }
        }

        // Remove the synchronous incident-user row to prove the queued job
        // resolves its owner from the durable incident-content reference.
        \XF::db()->delete('xf_usips_ncmec_incident_user',
            'incident_id = ? AND user_id = ?', [$incident->incident_id, $ownerId]);
        \XF::em()->clearEntityCache();
        $manager = \XF::app()->jobManager();
        $queuedUserJob = $manager->getJob((int) $userJobs[0]['job_id']);
        self::assertNotEmpty($queuedUserJob);
        $result = $manager->runJobEntry($queuedUserJob, 1.0);
        self::assertSame(JobResult::RESULT_COMPLETED, $result->result,
            'The real job manager must complete the queued owner cascade after resolving its target at run time.');
        self::assertFalse($manager->getJob((int) $userJobs[0]['job_id']),
            'A completed owner cascade must be removed from the real job queue.');
        self::assertSame(1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
            WHERE incident_id = ? AND user_id = ?', [$incident->incident_id, $ownerId]));
    }

    public function testFailedFlagOwnerCascadeKeepsRetryDataAndErrorTextPrivate(): void
    {
        $actorId = $this->subject();
        \XF::setVisitor(\XF::em()->find('XF:User', $actorId));
        $ownerId = $this->subject();
        $ownerName = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $ownerId);
        [, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');
        $post = \XF::em()->find('XF:Post', $postId);
        $incident = (new ModeratorFlagger(\XF::app(), $post))->flag();
        self::assertInstanceOf(Incident::class, $incident);

        $jobRows = \XF::db()->fetchAll('SELECT * FROM xf_job WHERE execute_class = ? ORDER BY job_id DESC',
            'USIPS\NCMEC:AssociateUser');
        $jobRow = null;
        foreach ($jobRows as $candidate)
        {
            $candidateData = unserialize($candidate['execute_data']);
            if ((int) ($candidateData['incident_id'] ?? 0) === (int) $incident->incident_id)
            {
                $jobRow = $candidate;
                break;
            }
        }
        self::assertNotEmpty($jobRow);
        $queuedData = unserialize($jobRow['execute_data']);
        self::assertArrayNotHasKey('user_ids', $queuedData);
        // Simulate an older or malformed reference-mode payload to prove that
        // persisted failures are rebuilt from the safe field allowlist.
        $queuedData['user_ids'] = [$ownerId];
        $queuedData['failed_user_ids'] = [$ownerId];
        $queuedData['owner_user_id'] = $ownerId;
        $queuedData['username'] = $ownerName;
        $queuedData['start'] = $ownerId;
        $queuedData['content_owner_cursor'] = ['content_type' => $ownerName, 'content_id' => $ownerId];
        $queuedData['legacy_private_field'] = $ownerName;
        \XF::db()->update('xf_job', ['execute_data' => serialize($queuedData)], 'job_id = ?', $jobRow['job_id']);
        $jobRow = \XF::app()->jobManager()->getJob((int) $jobRow['job_id']);
        \XF::db()->delete('xf_usips_ncmec_incident_user',
            'incident_id = ? AND user_id = ?', [$incident->incident_id, $ownerId]);
        \XF::em()->clearEntityCache();

        FailingIncidentCreator::$failUserCascade = true;
        $this->swapIncidentCreator();
        $manager = \XF::app()->jobManager();
        $failedJobWatermark = (int) \XF::db()->fetchOne('SELECT COALESCE(MAX(failed_job_id), 0) FROM xf_failed_job');
        $failed = $manager->runJobEntry($jobRow, 0.1);

        self::assertSame(JobResult::RESULT_FAILED, $failed->result,
            'The real job manager must keep a failed owner cascade visible.');
        self::assertSame(
            'NCMEC could not complete owner association for one or more incident content references. Retry after review.',
            $failed->exception->getMessage()
        );
        self::assertStringNotContainsString($ownerName, $failed->exception->getMessage());
        self::assertFalse($manager->getJob((int) $jobRow['job_id']),
            'The failed job must be removed from the active queue.');
        $failedRows = array_values(array_filter(
            \XF::db()->fetchAll('SELECT * FROM xf_failed_job
                WHERE failed_job_id > ? AND execute_class = ? ORDER BY failed_job_id',
                [$failedJobWatermark, 'USIPS\NCMEC:AssociateUser']),
            static function (array $row) use ($incident): bool {
                $data = @unserialize($row['execute_data'], ['allowed_classes' => false]);
                return is_array($data) && (int) ($data['incident_id'] ?? 0) === (int) $incident->incident_id;
            }
        ));
        self::assertCount(1, $failedRows,
            'The manager must persist exactly this incident’s failed-job record after the captured watermark.');
        $failedRow = $failedRows[0];
        $failedData = unserialize($failedRow['execute_data']);
        self::assertSame([
            'incident_id', 'user_ids', 'time_limit_seconds', 'failed_user_ids', 'start',
            'resolve_users_from_content', 'content_items', 'content_owner_cursor', 'had_content_owner_failure',
        ], array_keys($failedData), 'Failed data must contain only the explicit safe field allowlist.');
        self::assertSame(0, $failedData['start'], 'Legacy owner offsets must never survive reference-mode sanitization.');
        self::assertSame((int) $incident->incident_id, (int) $failedData['incident_id']);
        self::assertStringNotContainsString($ownerName, $failedRow['execute_data']);
        self::assertStringNotContainsString($ownerName, $failedRow['exception']);
        self::assertSame([], $failedData['user_ids']);
        self::assertSame([], $failedData['failed_user_ids']);
        self::assertNull($failedData['content_owner_cursor'],
            'Failed data must rewind the non-identity reference cursor for retry.');
        foreach ($failedData['content_items'] as $item)
        {
            self::assertSame(['content_type', 'content_id'], array_keys($item));
        }

        // Requeue only the persisted sanitized data through the manager after
        // the injected fault clears; this exercises the real failed/retry path.
        FailingIncidentCreator::$failUserCascade = false;
        $retryJobId = $manager->enqueue('USIPS\NCMEC:AssociateUser', $failedData, true);
        self::assertGreaterThan(0, (int) $retryJobId);
        $retry = $manager->runJobEntry($manager->getJob((int) $retryJobId), 1.0);
        self::assertSame(JobResult::RESULT_COMPLETED, $retry->result,
            'A retried persisted flag-created job must resolve and process the same content references.');
        self::assertSame(1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
            WHERE incident_id = ? AND user_id = ?', [$incident->incident_id, $ownerId]));
    }

    public function testFlagOwnerCascadePersistsSafeReferenceCursorAcrossManagerResume(): void
    {
        $fixture = $this->caseFixture();
        $ownerA = $this->subject();
        $ownerB = $this->subject();
        $ownerC = $this->subject();
        $nameA = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $ownerA);
        $nameB = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $ownerB);
        $nameC = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $ownerC);

        // The interleaved A/B/A/A ownership pattern catches cursors advanced
        // by groups sorted on their final reference. Resume must advance only
        // through the exact public references reached so far.
        [, $postA1] = $this->pseudonymPost($ownerA, 'Amber Lamp');
        [, $postB] = $this->pseudonymPost($ownerB, 'Blue Kettle');
        [, $postA2] = $this->pseudonymPost($ownerA, 'Green Chair');
        [, $postA3] = $this->pseudonymPost($ownerA, 'Silver Spoon');
        self::assertLessThan($ownerB, $ownerA);
        self::assertLessThan($postB, $postA1);
        self::assertLessThan($postA2, $postB);
        self::assertLessThan($postA3, $postA2);
        foreach ([[$postA1, $ownerA, $nameA], [$postB, $ownerB, $nameB],
            [$postA2, $ownerA, $nameA], [$postA3, $ownerA, $nameA]] as [$postId, $ownerId, $ownerName])
        {
            $this->insert('xf_usips_ncmec_incident_content', [
                'incident_id' => $fixture['incident_id'], 'content_type' => 'post', 'content_id' => $postId,
                'user_id' => $ownerId, 'username' => $ownerName,
            ]);
        }

        FailingIncidentCreator::$skipUserCascade = true;
        $this->swapIncidentCreator();
        $manager = \XF::app()->jobManager();
        $jobId = $manager->enqueue('USIPS\NCMEC:AssociateUser', [
            'incident_id' => $fixture['incident_id'],
            'content_items' => [
                ['content_type' => 'post', 'content_id' => $postA1],
                ['content_type' => 'post', 'content_id' => $postB],
                ['content_type' => 'post', 'content_id' => $postA2],
                ['content_type' => 'post', 'content_id' => $postA3],
            ],
            'resolve_users_from_content' => true,
            'time_limit_seconds' => 0,
        ], true);
        $first = $manager->runJobEntry($manager->getJob((int) $jobId), 0.000001);
        self::assertSame(JobResult::RESULT_RESUME, $first->result,
            'The real manager must persist a safe resume after processing the first public reference.');
        self::assertSame([$ownerA], FailingIncidentCreator::$userCascadeCalls,
            'The first reference, not a later group end, determines cursor progress.');

        $resumedRow = $manager->getJob((int) $jobId);
        self::assertNotEmpty($resumedRow);
        $resumedData = unserialize($resumedRow['execute_data']);
        self::assertSame([
            'incident_id', 'user_ids', 'time_limit_seconds', 'failed_user_ids', 'start',
            'resolve_users_from_content', 'content_items', 'content_owner_cursor', 'had_content_owner_failure',
        ], array_keys($resumedData));
        self::assertSame(0, $resumedData['start'], 'The XF rebuild status offset stays fixed; the public cursor tracks progress.');
        self::assertSame(['content_type' => 'post', 'content_id' => $postA1], $resumedData['content_owner_cursor']);
        self::assertSame([], $resumedData['user_ids']);
        self::assertSame([], $resumedData['failed_user_ids']);
        self::assertStringNotContainsString($nameA, $resumedRow['execute_data']);
        self::assertStringNotContainsString($nameB, $resumedRow['execute_data']);
        self::assertStringNotContainsString($nameC, $resumedRow['execute_data']);

        // An owner change on a later interleaved reference is resolved from
        // the current incident row after resume, while the stable content
        // cursor preserves both preceding and following references.
        \XF::db()->update('xf_usips_ncmec_incident_content',
            ['user_id' => $ownerC, 'username' => $nameC],
            'incident_id = ? AND content_type = ? AND content_id = ?', [$fixture['incident_id'], 'post', $postA2]);
        $second = $manager->runJobEntry($resumedRow, 0.000001);
        self::assertSame(JobResult::RESULT_RESUME, $second->result);
        self::assertSame([$ownerA, $ownerB], FailingIncidentCreator::$userCascadeCalls);
        $secondRow = $manager->getJob((int) $jobId);
        $secondData = unserialize($secondRow['execute_data']);
        self::assertSame(['content_type' => 'post', 'content_id' => $postB], $secondData['content_owner_cursor']);

        $third = $manager->runJobEntry($secondRow, 1.0);
        self::assertSame(JobResult::RESULT_COMPLETED, $third->result);
        self::assertSame([$ownerA, $ownerB, $ownerC, $ownerA], FailingIncidentCreator::$userCascadeCalls,
            'The resumed job must keep its cursor contiguous and re-resolve each future reference at run time.');
    }

    public function testPseudonymousThreadApprovalQueueOffersCsamAndRecordsItsFirstPostOwner(): void
    {
        $actorId = $this->subject();
        \XF::setVisitor(\XF::em()->find('XF:User', $actorId));
        $ownerId = $this->subject();
        $ownerName = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $ownerId);
        [$threadId, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');
        $this->insert('xf_approval_queue', [
            'content_type' => 'thread',
            'content_id' => $threadId,
            'content_date' => \XF::$time,
        ]);
        $queueItem = \XF::em()->find('XF:ApprovalQueue', ['content_type' => 'thread', 'content_id' => $threadId]);
        self::assertNotNull($queueItem);
        self::assertArrayHasKey('flag_csam', $queueItem->getDefaultActions(),
            'A moderated pseudonymous thread must offer the CSAM action through its first post mapping.');

        $thread = $queueItem->getContent();
        self::assertInstanceOf(\XF\Entity\Thread::class, $thread);
        $queueItem->getHandler()->actionFlagCsam($thread);

        $recorded = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_content
            WHERE content_type = ? AND content_id = ? ORDER BY incident_id DESC', ['post', $postId]);
        self::assertNotEmpty($recorded,
            'Flagging a moderated pseudonymous thread must record its actual first post as evidence.');
        self::assertSame($ownerId, (int) $recorded['user_id']);
        self::assertSame($ownerName, $recorded['username']);
        self::assertSame(1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
            WHERE incident_id = ? AND user_id = ?', [$recorded['incident_id'], $ownerId]));
    }

    public function testTombstonedPseudonymousThreadRecordsFirstPostThenFailsLoudly(): void
    {
        $actorId = $this->subject();
        \XF::setVisitor(\XF::em()->find('XF:User', $actorId));
        $actorName = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $actorId);
        $ownerId = $this->subject();
        $ownerName = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $ownerId);
        [$threadId, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');
        $this->tombstone($ownerId);
        $this->insert('xf_approval_queue', [
            'content_type' => 'thread',
            'content_id' => $threadId,
            'content_date' => \XF::$time,
        ]);
        $queueItem = \XF::em()->find('XF:ApprovalQueue', ['content_type' => 'thread', 'content_id' => $threadId]);
        self::assertNotNull($queueItem);
        self::assertArrayHasKey('flag_csam', $queueItem->getDefaultActions(),
            'A deleted mapped owner still requires mandatory review of the moderated thread.');

        $thread = $queueItem->getContent();
        self::assertInstanceOf(\XF\Entity\Thread::class, $thread);
        $errorLogWatermark = (int) \XF::db()->fetchOne('SELECT COALESCE(MAX(error_id), 0) FROM xf_error_log');
        $thrown = null;
        try
        {
            $queueItem->getHandler()->actionFlagCsam($thread);
            self::fail('A tombstoned mapped owner must record the first post and then fail loudly.');
        }
        catch (FlaggedTombstonedOwner $e)
        {
            $thrown = $e;
        }

        self::assertNotNull($thrown);
        $incidentId = $thrown->getIncidentId();
        self::assertGreaterThan(0, $incidentId);
        self::assertSame(
            'The pseudonym owner account no longer exists. Evidence was recorded with a placeholder owner'
            . ' and must be reviewed manually.',
            $thrown->getMessage()
        );
        self::assertStringContainsString('placeholder owner', $thrown->getMessage());
        self::assertStringContainsString('must be reviewed manually', $thrown->getMessage());
        self::assertStringNotContainsString('incident', strtolower($thrown->getMessage()));
        self::assertStringNotContainsString((string) $incidentId, $thrown->getMessage());
        self::assertStringNotContainsString((string) $ownerId, $thrown->getMessage());
        self::assertStringNotContainsString($actorName, $thrown->getMessage());
        self::assertStringNotContainsString($ownerName, $thrown->getMessage());
        self::assertStringNotContainsString('Orange Cow', $thrown->getMessage());
        self::assertSame(1, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ? AND user_id = ?', [$incidentId, 'post', $postId, $ownerId]));
        self::assertSame('[deleted #' . $ownerId . ']', \XF::db()->fetchOne('SELECT username FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$incidentId, 'post', $postId]));
        self::assertSame(0, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
            WHERE incident_id = ? AND user_id = ?', [$incidentId, $ownerId]),
            'A deleted owner keeps evidence attribution without inventing a live user association.');
        $this->assertTombstonedFlagErrorLogWasSafelyRecorded(
            // The producer logs once, then the approval action logs the same typed exception in its catch.
            $thrown, $errorLogWatermark, 2, $ownerId, $ownerName, $actorName, 'Orange Cow'
        );
    }

    private function assertTombstonedFlagErrorLogWasSafelyRecorded(
        FlaggedTombstonedOwner $failure,
        int $errorLogWatermark,
        int $expectedRows,
        int $ownerId,
        string $ownerName,
        string $actorName,
        string $pseudonym
    ): void
    {
        self::assertSame('tombstoned_pseudonym_owner', FlaggedTombstonedOwner::REASON);
        $incidentId = $failure->getIncidentId();
        $operatorMessage = 'NCMEC incident #' . $incidentId
            . ' requires manual review; reason=' . FlaggedTombstonedOwner::REASON . '.';
        self::assertTrue(\HappyBoard\GuestPosts\Service\Pseudonym\SpamLogPrivacy::isCurrentRequestPseudonymous(),
            'IdentityAccess must mark the actual flag request before diagnostic rendering.');
        $errorService = \XF::app()->error();
        self::assertInstanceOf(\HappyBoard\GuestPosts\XF\Error::class, $errorService,
            'The identity boundary must have installed the real pseudonymous XF error wrapper.');
        $renderedPublicError = \XF::app()->error()->getExceptionTraceHtml($failure);
        self::assertStringContainsString(FlaggedTombstonedOwner::class, $renderedPublicError);
        self::assertStringContainsString('details withheld', $renderedPublicError);
        self::assertStringNotContainsString($operatorMessage, $renderedPublicError);
        self::assertStringNotContainsString('NCMEC incident #', $renderedPublicError);
        self::assertStringNotContainsString('reason=' . FlaggedTombstonedOwner::REASON, $renderedPublicError);
        self::assertStringNotContainsString($failure->getMessage(), $renderedPublicError);
        foreach ([
            $actorName, $ownerName, $pseudonym,
            '[deleted #' . $ownerId . ']', 'member #' . $ownerId,
            'owner #' . $ownerId, 'user #' . $ownerId,
        ] as $privateMarker)
        {
            self::assertStringNotContainsString($privateMarker, $renderedPublicError,
                'The public trace must not disclose a participant name or private owner marker.');
        }
        self::assertStringNotContainsString('http://', $renderedPublicError);
        self::assertStringNotContainsString('https://', $renderedPublicError);
        self::assertStringNotContainsString(\XF::getRootDirectory(), $renderedPublicError);

        $rows = \XF::db()->fetchAll(
            'SELECT * FROM xf_error_log WHERE error_id > ? AND exception_type = ? ORDER BY error_id',
            [$errorLogWatermark, FlaggedTombstonedOwner::class]
        );
        self::assertCount($expectedRows, $rows,
            'The current flag operation must produce its typed tombstone diagnostic rows after the watermark.');

        foreach ($rows as $row)
        {
            self::assertSame(FlaggedTombstonedOwner::class, $row['exception_type']);
            self::assertSame($operatorMessage, $row['message']);
            self::assertNull($row['user_id']);
            self::assertSame('', $row['ip_address']);
            self::assertSame('[]', $row['request_state']);
            self::assertGreaterThan($errorLogWatermark, (int) $row['error_id']);
            self::assertNotSame('', $row['filename']);
            self::assertGreaterThan(0, (int) $row['line']);
            self::assertNotSame('', $row['trace_string']);

            $tracePayload = implode("\n", [
                $row['exception_type'], $row['filename'], $row['trace_string'], $row['request_state'],
            ]);
            foreach ([
                $actorName, $ownerName, $pseudonym,
                '[deleted #' . $ownerId . ']', 'member #' . $ownerId,
                'owner #' . $ownerId, 'user #' . $ownerId,
            ] as $privateMarker)
            {
                self::assertStringNotContainsString($privateMarker, $tracePayload,
                    'The private operator message may carry the incident id, but the trace must not expose owner details.');
            }
            self::assertStringNotContainsString('http://', $tracePayload);
            self::assertStringNotContainsString('https://', $tracePayload);
            self::assertStringNotContainsString(\XF::getRootDirectory(), $tracePayload);
            self::assertStringNotContainsString('incident #' . $incidentId, strtolower($row['trace_string']),
                'The error-log trace must omit the incident reference even though its private message keeps it.');
            self::assertStringNotContainsString('reason=' . FlaggedTombstonedOwner::REASON, $row['trace_string']);
            self::assertStringNotContainsString($failure->getMessage(), $row['trace_string']);
        }
    }

    public function testGuestThreadApprovalQueueStillHidesCsamAction(): void
    {
        $actorId = $this->subject();
        \XF::setVisitor(\XF::em()->find('XF:User', $actorId));
        [$threadId] = $this->forumThreadPost(0, 'UnmappedGuest');
        $this->insert('xf_approval_queue', [
            'content_type' => 'thread',
            'content_id' => $threadId,
            'content_date' => \XF::$time,
        ]);
        $queueItem = \XF::em()->find('XF:ApprovalQueue', ['content_type' => 'thread', 'content_id' => $threadId]);
        self::assertNotNull($queueItem);
        self::assertArrayNotHasKey('flag_csam', $queueItem->getDefaultActions(),
            'A plain guest thread without an owner mapping must retain the existing hidden action.');
    }

    public function testApprovalQueueOffersFlagCsamForPseudonymousPost(): void
    {
        $actorId = $this->subject();
        \XF::setVisitor(\XF::em()->find('XF:User', $actorId));

        $ownerId = $this->subject();
        [, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');
        $this->insert('xf_approval_queue', ['content_type' => 'post', 'content_id' => $postId, 'content_date' => \XF::$time]);
        $queueItem = \XF::em()->find('XF:ApprovalQueue', ['content_type' => 'post', 'content_id' => $postId]);
        self::assertNotNull($queueItem);

        $actions = $queueItem->getDefaultActions();
        self::assertArrayHasKey('flag_csam', $actions,
            'A pseudonymous post (user_id=0) with a member mapping must offer Flag as CSAM.');

        // A guest post without a member mapping keeps the action hidden.
        [, $guestPostId] = $this->forumThreadPost(0, 'PlainGuest');
        $this->insert('xf_approval_queue', ['content_type' => 'post', 'content_id' => $guestPostId, 'content_date' => \XF::$time]);
        $guestQueueItem = \XF::em()->find('XF:ApprovalQueue', ['content_type' => 'post', 'content_id' => $guestPostId]);
        self::assertNotNull($guestQueueItem);
        self::assertArrayNotHasKey('flag_csam', $guestQueueItem->getDefaultActions(),
            'Plain guest content has no flaggable owner and stays unchanged.');
    }

    public function testSubmissionCleanupHonorsPseudonymPostAuthorHold(): void
    {
        $db = \XF::db();
        $fixture = $this->caseFixture();
        $ownerId = $this->subject();
        [, $postId] = $this->pseudonymPost($ownerId, 'Orange Cow');
        $attachmentId = $this->attachmentFor($this->subject(), 'post', $postId);
        $dataId = (int) $db->fetchOne('SELECT data_id FROM xf_attachment WHERE attachment_id = ?', $attachmentId);

        // An unrelated case holds the pseudonymous author.
        $otherCaseId = $this->insert('xf_usips_ncmec_case', ['title' => 'Unrelated hold case', 'user_id' => 0,
            'username' => 'System', 'incident_type' => 'Child Pornography (possession, manufacture, and distribution)',
            'report_annotations' => '[]']);
        $otherIncidentId = $this->insert('xf_usips_ncmec_incident', ['case_id' => $otherCaseId,
            'title' => 'Unrelated hold incident', 'user_id' => 0, 'username' => 'System']);
        $this->insert('xf_usips_ncmec_incident_user', ['incident_id' => $otherIncidentId,
            'user_id' => $ownerId, 'username' => 'HeldOwner']);

        $reportId = $this->insert('xf_usips_ncmec_report', ['case_id' => $fixture['case_id'],
            'subject_user_id' => $fixture['user_id']]);
        $report = \XF::em()->find('USIPS\NCMEC:Report', $reportId);
        $attachment = \XF::em()->find('XF:Attachment', $attachmentId);
        self::assertNotNull($report);
        self::assertNotNull($attachment);

        // Scope a submission cleanup for this exact attachment entity, as
        // SubmissionCleanup::run() does during real cleanup.
        $cleanup = new SubmissionCleanup(\XF::app(), $report);
        $activeProperty = new \ReflectionProperty(SubmissionCleanup::class, 'active');
        $activeProperty->setAccessible(true);
        $previousActive = $activeProperty->getValue();
        foreach (['caseId' => $fixture['case_id'], 'subjectIds' => [$fixture['user_id']], 'entity' => $attachment] as $field => $value)
        {
            $property = new \ReflectionProperty(SubmissionCleanup::class, $field);
            $property->setAccessible(true);
            $property->setValue($cleanup, $value);
        }
        $active = $previousActive;
        $active[spl_object_id($attachment)] = $cleanup;
        $activeProperty->setValue(null, $active);

        try
        {
            $preservation = new Preservation($db, $attachment);
            self::assertTrue($preservation->isAttachmentPreserved($attachmentId, $dataId, 'post', $postId),
                'Cleanup must retain attachments on a pseudonymous post whose author has another hold.');

            $db->delete('xf_usips_ncmec_incident_user', 'incident_id = ?', $otherIncidentId);
            self::assertFalse($preservation->isAttachmentPreserved($attachmentId, $dataId, 'post', $postId),
                'Without another hold, the attachment is not preserved by the pseudonymous author.');
        }
        finally
        {
            $activeProperty->setValue(null, $previousActive);
        }
    }

    private function assertManagerAssociationFailureIsPrivateAndRetryable(
        int $jobId,
        string $jobClass,
        int $incidentId,
        string $ownerName,
        string $ownerMarker,
        string $expectedFailureMessage,
        callable $assertOwnerRecorded
    ): void
    {
        $manager = \XF::app()->jobManager();
        $job = $manager->getJob($jobId);
        self::assertIsArray($job, 'Run only the job row captured for this fixture.');
        self::assertSame($jobClass, $job['execute_class']);
        $queuedData = @unserialize($job['execute_data'], ['allowed_classes' => false]);
        self::assertIsArray($queuedData);
        self::assertSame($incidentId, (int) ($queuedData['incident_id'] ?? 0));

        $failedJobWatermark = (int) \XF::db()->fetchOne('SELECT COALESCE(MAX(failed_job_id), 0) FROM xf_failed_job');
        $result = $manager->runJobEntry($job, 1.0);
        self::assertSame(JobResult::RESULT_FAILED, $result->result,
            'The real manager run must preserve loud FAILED semantics.');
        self::assertInstanceOf(\RuntimeException::class, $result->exception);
        self::assertSame($expectedFailureMessage, $result->exception->getMessage());
        self::assertNull($result->exception->getPrevious(), 'Raw exception chains must not reach durable job diagnostics.');
        self::assertFalse($manager->getJob($jobId), 'Only the selected failed job must leave the active queue.');

        $failedRows = array_values(array_filter(
            \XF::db()->fetchAll('SELECT * FROM xf_failed_job
                WHERE failed_job_id > ? AND execute_class = ? ORDER BY failed_job_id',
                [$failedJobWatermark, $jobClass]),
            static function (array $row) use ($incidentId): bool {
                $data = @unserialize($row['execute_data'], ['allowed_classes' => false]);
                return is_array($data) && (int) ($data['incident_id'] ?? 0) === $incidentId;
            }
        ));
        self::assertCount(1, $failedRows,
            'The failure must be attributed to exactly one newly persisted row for this incident.');
        $failedRow = $failedRows[0];
        $exceptionText = (string) $failedRow['exception'];
        self::assertStringContainsString($expectedFailureMessage, $exceptionText);
        self::assertStringNotContainsString($ownerName, $exceptionText);
        self::assertStringNotContainsString($ownerMarker, $exceptionText,
            'The durable exception text and trace must not include the injected private owner marker.');

        $failedData = @unserialize($failedRow['execute_data'], ['allowed_classes' => false]);
        self::assertIsArray($failedData);
        self::assertSame($incidentId, (int) ($failedData['incident_id'] ?? 0));
        if (array_key_exists('content_items', $queuedData))
        {
            self::assertSame($queuedData['content_items'], $failedData['content_items'] ?? null,
                'The public content references must remain available for retry.');
        }
        if (array_key_exists('attachment_data_ids', $queuedData))
        {
            self::assertSame($queuedData['attachment_data_ids'], $failedData['attachment_data_ids'] ?? null,
                'The public attachment-data references must remain available for retry.');
        }
        self::assertStringNotContainsString($ownerName, $failedRow['execute_data']);
        self::assertStringNotContainsString($ownerMarker, $failedRow['execute_data']);
        self::assertArrayNotHasKey('username', $failedData);
        self::assertArrayNotHasKey('user_id', $failedData);
        if (isset($failedData['content_items']))
        {
            foreach ($failedData['content_items'] as $item)
            {
                self::assertSame(['content_type', 'content_id'], array_keys($item));
            }
        }

        $assertOwnerRecorded();
        $retryJobId = $manager->enqueue($jobClass, $failedData, true);
        self::assertGreaterThan(0, (int) $retryJobId);
        $retry = $manager->runJobEntry($manager->getJob((int) $retryJobId), 1.0);
        self::assertSame(JobResult::RESULT_COMPLETED, $retry->result,
            'Retrying the exact public-reference payload must complete after the injected failure clears.');
        self::assertFalse($manager->getJob((int) $retryJobId));
        $assertOwnerRecorded();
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
