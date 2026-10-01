<?php

namespace USIPS\NCMEC\Tests\Integration;

use Symfony\Component\Console\Tester\CommandTester;
use USIPS\NCMEC\Cli\Command\RecoverReport;
use USIPS\NCMEC\Cli\Command\ResumeCase;

/** Exercise operator recovery through its real CLI and the resumed production job. */
final class RecoveryRuntimeTest extends RuntimeTestCase
{
    private ?int $operatorId = null;

    protected function caseFixture(?int $subjectId = null): array
    {
        $fixture = parent::caseFixture($subjectId);
        \XF::db()->update('xf_usips_ncmec_case', ['finalized_on' => \XF::$time], 'case_id = ?', $fixture['case_id']);
        \XF::em()->clearEntityCache();
        return $fixture;
    }

    public function testMissingLegacyReviewIsDryByDefaultAuditedAndLetsTheActualJobComplete(): void
    {
        [$fixture, $report, $source, $archive] = $this->finishedLegacyContent();
        $reportBefore = $this->reportRow($report['report_id']);
        $archiveBefore = \XF::app()->fs()->read($archive);
        self::assertSame(1, $this->submitter($fixture)->countUnacknowledgedContent());
        $this->runJob($fixture['case_id']);
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));

        [$status] = $this->recover($fixture, $report, 'missing-review');
        self::assertSame(0, $status);
        self::assertSame($reportBefore, $this->reportRow($report['report_id']));
        self::assertSame([], $this->audits($report['report_id']));
        self::assertSame(1, $this->submitter($fixture)->countUnacknowledgedContent());

        [$status] = $this->recover($fixture, $report, 'missing-review', true);
        self::assertSame(0, $status);
        $audits = $this->audits($report['report_id']);
        self::assertCount(1, $audits);
        self::assertSame($this->operatorId, (int)$audits[0]['operator_user_id']);
        self::assertSame('Runtime operator reviewed recovery evidence', $audits[0]['reason']);
        self::assertSame(0, $this->submitter($fixture)->countUnacknowledgedContent());
        self::assertSame($archiveBefore, \XF::app()->fs()->read($archive));
        self::assertFalse(\XF::app()->fs()->has(dirname($archive) . '/posts.missing.json'),
            'A local absence disposition must not invent a remote missing-source export.');
        self::assertFalse(\USIPS\NCMEC\ContentExport::containsAssociation(\XF::app(), (int)$report['report_id'],
            $this->contentAssociation($fixture, $source['post_id'])),
            'An operator decision is distinct from confirmation that source content was exported.');

        \XF::em()->clearEntityCache();
        $this->runJob($fixture['case_id']);
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_incident WHERE incident_id = ?', $fixture['incident_id']));
        self::assertSame(1, $this->client->finishCalls);
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content WHERE incident_id = ?', $fixture['incident_id']));
        self::assertSame($archiveBefore, \XF::app()->fs()->read($archive));

        [$status] = $this->recover($fixture, $report, 'missing-review', true);
        self::assertSame(0, $status);
        self::assertSame($audits, $this->audits($report['report_id']), 'Replaying the same disposition must not manufacture another decision.');
    }

    public function testMissingReviewRefusesAResurrectedSourceBeforeRecordingAnyDecision(): void
    {
        [$fixture, $report, $source] = $this->finishedLegacyContent();
        $this->insert('xf_post', $source);
        \XF::em()->clearEntityCache();
        $before = $this->reportRow($report['report_id']);

        [$status] = $this->recover($fixture, $report, 'missing-review', true);
        self::assertNotSame(0, $status);
        self::assertSame([], $this->audits($report['report_id']));
        self::assertSame($before, $this->reportRow($report['report_id']));
        self::assertSame(1, $this->submitter($fixture)->countUnacknowledgedContent());
        $this->runJob($fixture['case_id']);
        self::assertSame($source, \XF::db()->fetchRow('SELECT * FROM xf_post WHERE post_id = ?', $source['post_id']));
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
    }

    public function testAnAcceptedMissingDispositionStopsApplyingWhenTheSourceReturns(): void
    {
        [$fixture, $report, $source] = $this->finishedLegacyContent();
        [$status] = $this->recover($fixture, $report, 'missing-review', true);
        self::assertSame(0, $status);
        self::assertSame(0, $this->submitter($fixture)->countUnacknowledgedContent());

        $this->insert('xf_post', $source);
        \XF::em()->clearEntityCache();
        self::assertSame(1, $this->submitter($fixture)->countUnacknowledgedContent());
        $this->runJob($fixture['case_id']);
        self::assertSame($source, \XF::db()->fetchRow('SELECT * FROM xf_post WHERE post_id = ?', $source['post_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content WHERE incident_id = ?', $fixture['incident_id']));
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
    }

    public function testAnAcceptedMissingDispositionStopsApplyingWhenItsAssociationChanges(): void
    {
        [$fixture, $report, $source] = $this->finishedLegacyContent();
        [$status] = $this->recover($fixture, $report, 'missing-review', true);
        self::assertSame(0, $status);
        \XF::db()->update('xf_usips_ncmec_incident_content', ['username' => 'Changed after review'],
            'incident_id = ? AND content_type = ? AND content_id = ?', [$fixture['incident_id'], 'post', $source['post_id']]);
        \XF::em()->clearEntityCache();
        self::assertSame(1, $this->submitter($fixture)->countUnacknowledgedContent());
        $this->runJob($fixture['case_id']);
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
    }

    public function testMissingAttachmentReviewRetainsItsAuditLinkWithoutInventingAnUploadReceipt(): void
    {
        $fixture = $this->caseFixture();
        $submitter = $this->submitter($fixture);
        $entity = $submitter->ensureReportOpened();
        $submitter->exportUserData();
        $submitter->finishReport();
        $dataId = $this->evidence($fixture);
        $path = $this->evidencePath($dataId);
        \XF::app()->fs()->delete($path);
        \XF::db()->delete('xf_attachment_data', 'data_id = ?', $dataId);
        \XF::em()->clearEntityCache();
        $report = $this->reportRow($entity->report_id);
        self::assertSame(1, $this->submitter($fixture)->countOutstandingEvidence());

        [$status] = $this->recover($fixture, $report, 'missing-review', true);
        self::assertSame(0, $status);
        self::assertSame(0, $this->submitter($fixture)->countOutstandingEvidence());
        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_report_file WHERE report_id = ? AND data_id = ?', [$entity->report_id, $dataId]));
        $this->runJob($fixture['case_id']);
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_attachment_data WHERE incident_id = ? AND data_id = ?', [$fixture['incident_id'], $dataId]));
        self::assertSame(1, $this->client->finishCalls);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('archivedSuccessfulCodes')]
    public function testMissingLegacyReviewRestoresAProvenRemoteFinishWithoutClaimingFileVerification(string $code): void
    {
        [$fixture, $report, $source, $archive] = $this->finishedLegacyContent();
        $archiveBefore = \XF::app()->fs()->read($archive);
        \XF::db()->update('xf_usips_ncmec_report', ['submitted_on' => null, 'files_verified' => 0], 'report_id = ?', $report['report_id']);
        \XF::em()->clearEntityCache();
        $report = $this->reportRow($report['report_id']);
        $logId = $this->apiLog($report, $code, array_column($this->reportFiles($report['report_id']), 'ncmec_file_id'));
        [$status, $display] = $this->recover($fixture, $report, 'missing-review', true, null, ['--api-log-id' => $logId]);
        self::assertSame(0, $status, $display);
        self::assertGreaterThan(0, (int)$this->reportRow($report['report_id'])['submitted_on']);
        self::assertSame(0, (int)$this->reportRow($report['report_id'])['files_verified']);
        self::assertSame(0, $this->submitter($fixture)->countUnacknowledgedContent());
        self::assertFalse(\USIPS\NCMEC\ContentExport::containsAssociation(\XF::app(), (int)$report['report_id'], $this->contentAssociation($fixture, $source['post_id'])));
        self::assertSame($archiveBefore, \XF::app()->fs()->read($archive));
        $this->runJob($fixture['case_id']);
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertSame(1, $this->client->finishCalls);
    }

    public static function legacyCombinedReceiptVariants(): array
    {
        return [['original-only'], ['duplicate'], ['late-subject']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('legacyCombinedReceiptVariants')]
    public function testCombinedLegacySubjectScopeUsesOneOriginalNamedReceiptAndRemainsFrozen(string $variant): void
    {
        [$fixture, $report] = $this->finishedLegacyContent();
        $this->singleReport($fixture);
        \XF::db()->update('xf_usips_ncmec_report', ['subject_user_ids' => null], 'report_id = ?', $report['report_id']);
        \XF::db()->update('xf_usips_ncmec_report_file', ['supplemental_key' => null],
            'report_id = ? AND supplemental_key = ?', [$report['report_id'], 'users.json']);
        $receipt = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report_file WHERE report_id = ? AND original_file_name = ?', [$report['report_id'], 'users.json']);
        self::assertNull($receipt['supplemental_key']);
        self::assertNull($receipt['data_id']);
        self::assertSame(1, (int)$receipt['file_details_submitted']);
        if ($variant === 'duplicate')
        {
            unset($receipt['file_id']);
            $this->insert('xf_usips_ncmec_report_file', $receipt);
        }
        \XF::em()->clearEntityCache();
        $report = $this->reportRow($report['report_id']);
        [$status, $display] = $this->recover($fixture, $report, 'missing-review', true);
        if ($variant === 'duplicate')
        {
            self::assertNotSame(0, $status);
            self::assertSame([], $this->audits($report['report_id']));
            self::assertSame($report, $this->reportRow($report['report_id']));
            return;
        }
        self::assertSame(0, $status, $display);
        self::assertSame(0, $this->submitter($fixture)->countUnacknowledgedContent());
        if ($variant === 'late-subject')
        {
            $this->additionalSubject($fixture);
            \XF::em()->clearEntityCache();
            self::assertGreaterThan(0, $this->submitter($fixture)->countUnacknowledgedContent());
            $this->runJob($fixture['case_id']);
            self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        }
        else
        {
            $this->runJob($fixture['case_id']);
            self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        }
        self::assertSame(1, $this->client->finishCalls);
    }

    public static function cleanupHoldVariants(): array
    {
        return [[false], [true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cleanupHoldVariants')]
    public function testACompletedCaseCanResumeVerifiedCleanupThroughTheActualCliWithoutResubmitting(bool $otherHold): void
    {
        [$fixture, $report, $dataId, $path] = $this->finishedMismatch();
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        if ($otherHold)
        {
            $other = $this->caseFixture($fixture['user_id']);
            $this->associateEvidence($other, $dataId);
        }
        [$status, $display] = $this->recover($fixture, $report, 'verify-files', true, $this->finishedReview($fixture, $report));
        self::assertSame(0, $status, $display);
        $caseBefore = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']);
        $calls = [$this->client->submitCalls, $this->client->uploadCalls, $this->client->detailCalls, $this->client->finishCalls];
        $command = new CommandTester(new ResumeCase());
        self::assertSame(0, $command->execute(['case-id' => $fixture['case_id'], '--cleanup-only' => true], ['interactive' => false]), $command->getDisplay());
        $this->assertEvidenceRetained($fixture, $dataId, $path);
        self::assertSame(0, $command->execute(['case-id' => $fixture['case_id'], '--cleanup-only' => true, '--execute' => true], ['interactive' => false]), $command->getDisplay());
        self::assertSame($calls, [$this->client->submitCalls, $this->client->uploadCalls, $this->client->detailCalls, $this->client->finishCalls]);
        self::assertSame($caseBefore, \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        if ($otherHold)
        {
            $this->assertEvidenceRetained($fixture, $dataId, $path);
            $this->assertEvidenceRetained($other, $dataId, $path);
        }
        else
        {
            self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_attachment_data WHERE data_id = ?', $dataId));
            self::assertFalse(\XF::app()->fs()->has($path));
        }
    }

    public function testVerifyFilesAuditsAnExtraOrphanAndPreservesIndependentHoldsDuringTheActualResume(): void
    {
        [$fixture, $report, $dataId, $path] = $this->finishedMismatch();
        $other = $this->caseFixture($fixture['user_id']);
        $this->associateEvidence($other, $dataId);
        $review = $this->finishedReview($fixture, $report);
        $review['file_ids'][] = 'orphan-left-by-a-lost-upload-response';
        $before = $this->reportRow($report['report_id']);
        $receipts = $this->reportFiles($report['report_id']);

        [$status] = $this->recover($fixture, $report, 'verify-files', false, $review);
        self::assertSame(0, $status);
        self::assertSame($before, $this->reportRow($report['report_id']));
        self::assertSame([], $this->audits($report['report_id']));
        $this->assertEvidenceRetained($fixture, $dataId, $path);

        [$status] = $this->recover($fixture, $report, 'verify-files', true, $review);
        self::assertSame(0, $status);
        self::assertSame(1, (int)$this->reportRow($report['report_id'])['files_verified']);
        self::assertSame($receipts, $this->reportFiles($report['report_id']), 'Orphan reconciliation must not fabricate a local receipt.');
        $audits = $this->audits($report['report_id']);
        self::assertCount(1, $audits);
        self::assertStringContainsString('orphan-left-by-a-lost-upload-response', $audits[0]['review_data']);

        \XF::em()->clearEntityCache();
        $this->runJob($fixture['case_id']);
        self::assertSame(1, $this->client->finishCalls);
        $this->assertEvidenceRetained($fixture, $dataId, $path);
        $this->assertEvidenceRetained($other, $dataId, $path);
        self::assertSame($before['submitted_on'], $this->reportRow($report['report_id'])['submitted_on']);

        [$status] = $this->recover($fixture, $report, 'verify-files', true, $review);
        self::assertSame(0, $status);
        self::assertSame($audits, $this->audits($report['report_id']));
    }

    public static function incompleteFileReviews(): array
    {
        return [['remote-missing'], ['fileinfo-incomplete'], ['wrong-remote-receipt']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('incompleteFileReviews')]
    public function testVerifyFilesCannotAcknowledgeMissingOrIncompleteRequiredReceipts(string $defect): void
    {
        [$fixture, $report, $dataId, $path] = $this->finishedMismatch();
        $review = $this->finishedReview($fixture, $report);
        if ($defect === 'remote-missing')
        {
            $review['file_ids'] = array_values(array_diff($review['file_ids'], [$this->receipt($dataId)['ncmec_file_id']]));
        }
        elseif ($defect === 'fileinfo-incomplete')
        {
            \XF::db()->update('xf_usips_ncmec_report_file', ['file_details_submitted' => 0], 'report_id = ? AND data_id = ?', [$report['report_id'], $dataId]);
        }
        else
        {
            \XF::db()->update('xf_usips_ncmec_report_file', ['ncmec_report_id' => $report['ncmec_report_id'] + 1], 'report_id = ? AND data_id = ?', [$report['report_id'], $dataId]);
        }
        \XF::em()->clearEntityCache();
        $before = $this->reportRow($report['report_id']);
        $receipts = $this->reportFiles($report['report_id']);

        [$status] = $this->recover($fixture, $report, 'verify-files', true, $review);
        self::assertNotSame(0, $status);
        self::assertSame($before, $this->reportRow($report['report_id']));
        self::assertSame($receipts, $this->reportFiles($report['report_id']));
        self::assertSame([], $this->audits($report['report_id']));
        $this->assertEvidenceRetained($fixture, $dataId, $path);
        $this->assertAttachmentCleanupRejected($this->submitter($fixture));
    }

    public static function expiredJobPhases(): array
    {
        return [['files'], ['cleanup'], ['same-second']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('expiredJobPhases')]
    public function testExpiredReplacementArchivesTheOldAttemptAndUploadsAllEvidenceWithFreshReceipts(string $phase): void
    {
        $fixture = $this->caseFixture();
        $thread = $this->thread($fixture);
        $this->associateContent($fixture, 'post', $thread['post_id']);
        $firstId = $this->evidence($fixture);
        $laterId = $this->evidence($fixture);
        $firstPath = $this->evidencePath($firstId);
        $laterPath = $this->evidencePath($laterId);
        $submitter = $this->submitter($fixture);
        $entity = $submitter->ensureReportOpened();
        $submitter->processAttachmentsBatch([\XF::em()->find('XF:AttachmentData', $firstId)], 1);
        $submitter->exportUserData();
        $submitter->exportContentType('post');
        $this->client->abandonUnfinishedReport((int)$entity->ncmec_report_id);
        $report = $this->reportRow($entity->report_id);
        $oldReceipts = $this->reportFiles($entity->report_id);
        $archive = 'internal-data://ncmec/report_' . $entity->report_id . '/users.json';
        $archiveBefore = \XF::app()->fs()->read($archive);
        $postsArchive = 'internal-data://ncmec/report_' . $entity->report_id . '/posts.json';
        $postsBefore = \XF::app()->fs()->read($postsArchive);
        $review = $this->expiredReview($fixture, $report);
        \XF::db()->update('xf_usips_ncmec_case', ['finalized_on' => \XF::$time], 'case_id = ?', $fixture['case_id']);
        $uniqueId = 'usipsNcmecFinalize' . $fixture['case_id'];
        $savedState = ['case_id' => $fixture['case_id'], 'user_ids' => [$fixture['user_id']],
            'current_user_index' => 0, 'state' => $phase === 'cleanup' ? 'attachments' : 'files',
            'phase' => $phase === 'cleanup' ? 'cleanup' : 'submit', 'last_data_id' => $laterId,
            'attachment_cleanup_cursor' => $laterId, 'processed_files' => 2, 'total_files' => 2,
            'content_types' => ['post'], 'content_type_index' => 1];
        \XF::app()->jobManager()->enqueueUnique($uniqueId, 'USIPS\NCMEC:FinalizeCase', $savedState);
        \XF::db()->update('xf_job', ['trigger_date' => $phase === 'same-second' ? time() : 0, 'last_run_date' => 0], 'unique_key = ?', $uniqueId);
        $prefetchedJob = \XF::app()->jobManager()->getUniqueJob($uniqueId);
        \XF::em()->clearEntityCache();

        [$status] = $this->recover($fixture, $report, 'replace-expired', false, $review);
        self::assertSame(0, $status);
        self::assertSame($report, $this->reportRow($entity->report_id));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_report WHERE case_id = ?', $fixture['case_id']));
        self::assertSame([], $this->audits($entity->report_id));
        $this->assertEvidenceRetained($fixture, $firstId, $firstPath);
        $this->assertEvidenceRetained($fixture, $laterId, $laterPath);

        [$status] = $this->recover($fixture, $report, 'replace-expired', true, $review);
        self::assertSame(0, $status);
        $old = $this->reportRow($entity->report_id);
        $replacementId = (int)$old['superseded_by_report_id'];
        self::assertGreaterThan(0, $replacementId);
        self::assertNotSame((int)$entity->report_id, $replacementId);
        $old['superseded_by_report_id'] = $report['superseded_by_report_id'];
        self::assertSame($report, $old, 'Replacing an expired attempt retains all of its historical state.');
        self::assertSame($oldReceipts, $this->reportFiles($entity->report_id));
        self::assertSame([], $this->reportFiles($replacementId));
        self::assertSame($archiveBefore, \XF::app()->fs()->read($archive));
        self::assertSame($postsBefore, \XF::app()->fs()->read($postsArchive));
        self::assertNull($this->reportRow($replacementId)['ncmec_report_id']);
        $this->assertEvidenceRetained($fixture, $firstId, $firstPath);
        $newJob = \XF::app()->jobManager()->getUniqueJob($uniqueId);
        $calls = [$this->client->submitCalls, $this->client->uploadCalls, $this->client->detailCalls, $this->client->finishCalls];
        \XF::app()->jobManager()->runJobEntry($prefetchedJob, 2);
        self::assertSame($newJob, \XF::app()->jobManager()->getUniqueJob($uniqueId),
            'A runner with a prefetched old job must neither claim nor overwrite the reset replacement job.');
        self::assertSame($calls, [$this->client->submitCalls, $this->client->uploadCalls, $this->client->detailCalls, $this->client->finishCalls]);

        $audits = $this->audits($entity->report_id);
        [$status] = $this->recover($fixture, $report, 'replace-expired', true, $review);
        self::assertSame(0, $status);
        self::assertSame($audits, $this->audits($entity->report_id));
        self::assertSame(2, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_report WHERE case_id = ?', $fixture['case_id']));

        // Independent holds force the production cleanup phase to keep the
        // originals even after the replacement remote report finishes.
        $other = $this->caseFixture($fixture['user_id']);
        $this->associateEvidence($other, $firstId);
        $this->associateEvidence($other, $laterId);
        \XF::em()->clearEntityCache();
        $resume = new CommandTester(new ResumeCase());
        self::assertSame(0, $resume->execute(['case-id' => $fixture['case_id'], '--execute' => true], ['interactive' => false]), $resume->getDisplay());
        $replacement = $this->reportRow($replacementId);
        self::assertGreaterThan(0, (int)$replacement['submitted_on']);
        self::assertSame(1, (int)$replacement['files_verified']);
        self::assertNotSame((int)$report['ncmec_report_id'], (int)$replacement['ncmec_report_id']);
        self::assertSame(2, $this->client->submitCalls);
        self::assertSame([(int)$replacement['ncmec_report_id']], $this->client->finishReportIds);
        self::assertSame($oldReceipts, $this->reportFiles($entity->report_id));
        self::assertSame($archiveBefore, \XF::app()->fs()->read($archive));
        self::assertSame($postsBefore, \XF::app()->fs()->read($postsArchive));
        $newReceipts = $this->reportFiles($replacementId);
        self::assertContains($firstId, array_map('intval', array_column($newReceipts, 'data_id')));
        self::assertContains($laterId, array_map('intval', array_column($newReceipts, 'data_id')));
        self::assertContains('users.json', array_column($newReceipts, 'supplemental_key'));
        self::assertContains('posts.json', array_column($newReceipts, 'supplemental_key'));
        $oldFileIds = array_column($oldReceipts, 'ncmec_file_id');
        foreach ($newReceipts as $receipt)
        {
            self::assertSame((int)$replacement['ncmec_report_id'], (int)$receipt['ncmec_report_id']);
            self::assertNotContains($receipt['ncmec_file_id'], $oldFileIds, 'The replacement must never reuse expired remote file IDs.');
        }
        self::assertContains((int)$replacement['ncmec_report_id'], $this->client->uploadReportIds);
        $this->assertEvidenceRetained($fixture, $firstId, $firstPath);
        $this->assertEvidenceRetained($fixture, $laterId, $laterPath);
    }

    public function testVerificationAndItsDecisionRollBackWithTheirCallerTransaction(): void
    {
        [$fixture, $report] = $this->finishedMismatch();
        $review = $this->finishedReview($fixture, $report);
        $this->operator();
        $before = $this->reportRow($report['report_id']);
        $db = \XF::db();
        $db->beginTransaction();
        [$status] = $this->recover($fixture, $report, 'verify-files', true, $review);
        self::assertSame(0, $status);
        self::assertSame(1, (int)$this->reportRow($report['report_id'])['files_verified']);
        self::assertCount(1, $this->audits($report['report_id']));
        $db->rollback();
        \XF::em()->clearEntityCache();
        self::assertSame($before, $this->reportRow($report['report_id']));
        self::assertSame([], $this->audits($report['report_id']));
    }

    public function testCleanupResetInvalidatesAJobPrefetchedWithinTheSameSecond(): void
    {
        [$fixture, $report, $dataId, $path] = $this->finishedMismatch();
        [$status, $display] = $this->recover($fixture, $report, 'verify-files', true, $this->finishedReview($fixture, $report));
        self::assertSame(0, $status, $display);
        $uniqueId = 'usipsNcmecFinalize' . $fixture['case_id'];
        \XF::app()->jobManager()->enqueueUnique($uniqueId, 'USIPS\NCMEC:FinalizeCase', [
            'case_id' => $fixture['case_id'], 'user_ids' => [$fixture['user_id']],
            'phase' => 'cleanup', 'state' => 'attachments', 'attachment_cleanup_cursor' => $dataId,
        ]);
        \XF::db()->update('xf_job', ['trigger_date' => time(), 'last_run_date' => 0], 'unique_key = ?', $uniqueId);
        $prefetched = \XF::app()->jobManager()->getUniqueJob($uniqueId);
        $command = new ResumeCase();
        $prepare = new \ReflectionMethod($command, 'prepareCleanupJob');
        $prepare->setAccessible(true);
        $output = new \Symfony\Component\Console\Output\BufferedOutput();
        self::assertTrue($prepare->invoke($command, \XF::app(), $fixture['case_id'], $output), $output->fetch());
        $reset = \XF::app()->jobManager()->getUniqueJob($uniqueId);
        self::assertNotSame((int)$prefetched['trigger_date'], (int)$reset['trigger_date']);
        $calls = [$this->client->submitCalls, $this->client->uploadCalls, $this->client->detailCalls, $this->client->finishCalls];
        \XF::app()->jobManager()->runJobEntry($prefetched, 2);
        self::assertSame($reset, \XF::app()->jobManager()->getUniqueJob($uniqueId));
        self::assertSame($calls, [$this->client->submitCalls, $this->client->uploadCalls, $this->client->detailCalls, $this->client->finishCalls]);
        $this->assertEvidenceRetained($fixture, $dataId, $path);

        $resume = new CommandTester(new ResumeCase());
        self::assertSame(0, $resume->execute(['case-id' => $fixture['case_id'], '--cleanup-only' => true, '--execute' => true], ['interactive' => false]), $resume->getDisplay());
        self::assertSame($calls, [$this->client->submitCalls, $this->client->uploadCalls, $this->client->detailCalls, $this->client->finishCalls]);
        self::assertFalse(\XF::app()->jobManager()->getUniqueJob($uniqueId));
        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_attachment_data WHERE data_id = ?', $dataId));
    }

    public function testArchivedSuccessfulFinishCanVerifyItsExactRemoteFiles(): void
    {
        [$fixture, $report] = $this->finishedMismatch();
        $fileIds = array_column($this->reportFiles($report['report_id']), 'ncmec_file_id');
        $logId = $this->apiLog($report, '0', $fileIds);
        [$status, $display] = $this->recover($fixture, $report, 'verify-files', true, null, ['--api-log-id' => $logId]);
        self::assertSame(0, $status, $display);
        self::assertSame(1, (int)$this->reportRow($report['report_id'])['files_verified']);
        self::assertCount(1, $this->audits($report['report_id']));
        self::assertSame(1, $this->client->finishCalls);
    }

    public function testAnArchivedFinishFromAnotherRemoteReportCannotVerifyThisReport(): void
    {
        [$fixture, $report] = $this->finishedMismatch();
        $fileIds = array_column($this->reportFiles($report['report_id']), 'ncmec_file_id');
        $other = $report;
        $other['ncmec_report_id']++;
        $logId = $this->apiLog($other, '0', $fileIds);
        $before = $this->reportRow($report['report_id']);
        [$status] = $this->recover($fixture, $report, 'verify-files', true, null, ['--api-log-id' => $logId]);
        self::assertNotSame(0, $status);
        self::assertSame($before, $this->reportRow($report['report_id']));
        self::assertSame([], $this->audits($report['report_id']));
    }

    public static function archivedSuccessfulCodes(): array
    {
        return [['0'], ['5102']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('archivedSuccessfulCodes')]
    public function testAnArchivedRemoteCompletionPreventsReplacingAReportWhoseLocalTimestampWasLost(string $code): void
    {
        $fixture = $this->caseFixture();
        $entity = $this->submitter($fixture)->ensureReportOpened();
        $report = $this->reportRow($entity->report_id);
        $this->apiLog($report, $code);
        [$status] = $this->recover($fixture, $report, 'replace-expired', true, $this->expiredReview($fixture, $report));
        self::assertNotSame(0, $status);
        self::assertSame($report, $this->reportRow($entity->report_id));
        self::assertSame([], $this->audits($entity->report_id));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_report WHERE case_id = ?', $fixture['case_id']));
    }

    public function testArchived5001AuthorizesOnlyItsExactExpiredAttempt(): void
    {
        $fixture = $this->caseFixture();
        $entity = $this->submitter($fixture)->ensureReportOpened();
        $report = $this->reportRow($entity->report_id);
        $other = $report;
        $other['ncmec_report_id']++;
        $wrongLogId = $this->apiLog($other, '5001');
        [$status] = $this->recover($fixture, $report, 'replace-expired', true, null, ['--api-log-id' => $wrongLogId]);
        self::assertNotSame(0, $status);
        self::assertSame($report, $this->reportRow($entity->report_id));
        self::assertSame([], $this->audits($entity->report_id));

        $logId = $this->apiLog($report, '5001');
        [$status] = $this->recover($fixture, $report, 'replace-expired', true, null, ['--api-log-id' => $logId]);
        self::assertSame(0, $status);
        self::assertGreaterThan(0, (int)$this->reportRow($entity->report_id)['superseded_by_report_id']);
        self::assertCount(1, $this->audits($entity->report_id));
    }

    public function testAnAlreadySuccessfulReportCannotBeReplacedEvenWithAnExpiredReview(): void
    {
        [$fixture, $report, $dataId, $path] = $this->finishedMismatch();
        $before = $this->reportRow($report['report_id']);
        [$status] = $this->recover($fixture, $report, 'replace-expired', true, $this->expiredReview($fixture, $report));
        self::assertNotSame(0, $status);
        self::assertSame($before, $this->reportRow($report['report_id']));
        self::assertSame([], $this->audits($report['report_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_report WHERE case_id = ?', $fixture['case_id']));
        $this->assertEvidenceRetained($fixture, $dataId, $path);
    }

    public function testRecoveryRequiresExactCaseReportAndRemoteIdentityAndAnAuthorizedOperator(): void
    {
        [$fixture, $report] = $this->finishedMismatch();
        $review = $this->finishedReview($fixture, $report);
        $before = $this->reportRow($report['report_id']);
        foreach (['case_id', 'report_id', 'ncmec_report_id'] as $field)
        {
            $badReview = $review;
            $badReview[$field]++;
            [$status] = $this->recover($fixture, $report, 'verify-files', true, $badReview);
            self::assertNotSame(0, $status, $field);
        }
        [$status] = $this->recover($fixture, $report, 'verify-files', true, $review, ['--remote-id' => (int)$report['ncmec_report_id'] + 1]);
        self::assertNotSame(0, $status);
        [$status] = $this->recover($fixture, $report, 'verify-files', true, $review, ['--operator' => $fixture['user_id']]);
        self::assertNotSame(0, $status);
        [$status] = $this->recover($fixture, $report, 'verify-files', true, $review, ['--reason' => '']);
        self::assertNotSame(0, $status);
        self::assertSame($before, $this->reportRow($report['report_id']));
        self::assertSame([], $this->audits($report['report_id']));
    }

    private function recover(array $fixture, array $report, string $action, bool $execute = false, ?array $review = null, array $overrides = []): array
    {
        $input = [
            'case-id' => $fixture['case_id'], 'report-id' => $report['report_id'], '--action' => $action,
            '--remote-id' => $report['ncmec_report_id'], '--operator' => $this->operator(),
            '--reason' => 'Runtime operator reviewed recovery evidence',
        ];
        if ($execute)
        {
            $input['--execute'] = true;
        }
        $path = null;
        if ($review !== null)
        {
            $path = \XF\Util\File::getTempFile(false);
            self::assertFalse(str_starts_with($path, '/tmp/'));
            file_put_contents($path, json_encode($review, JSON_THROW_ON_ERROR));
            $input['--review-file'] = $path;
        }
        try
        {
            $tester = new CommandTester(new RecoverReport());
            $status = $tester->execute(array_replace($input, $overrides), ['interactive' => false]);
            \XF::em()->clearEntityCache();
            return [$status, $tester->getDisplay()];
        }
        finally
        {
            if ($path !== null && is_file($path))
            {
                unlink($path);
            }
        }
    }

    private function operator(): int
    {
        if ($this->operatorId === null)
        {
            $this->operatorId = $this->subject();
            \XF::db()->update('xf_user', ['is_admin' => 1, 'is_banned' => 0], 'user_id = ?', $this->operatorId);
            $this->insert('xf_admin', ['user_id' => $this->operatorId,
                'permission_cache' => json_encode(['usips_ncmec' => true]), 'is_super_admin' => 0]);
            \XF::em()->clearEntityCache();
            self::assertTrue(\XF::em()->find('XF:User', $this->operatorId, 'Admin')->hasAdminPermission('usips_ncmec'));
        }
        return $this->operatorId;
    }

    /** A historical exporter uploaded an empty snapshot, then finished before discovering a missing source. */
    private function finishedLegacyContent(): array
    {
        $fixture = $this->caseFixture();
        $thread = $this->thread($fixture);
        $source = \XF::db()->fetchRow('SELECT * FROM xf_post WHERE post_id = ?', $thread['reply_id']);
        $this->associateContent($fixture, 'post', $thread['reply_id']);
        \XF::db()->delete('xf_post', 'post_id = ?', $thread['reply_id']);
        \XF::em()->clearEntityCache();
        $submitter = $this->submitter($fixture);
        $entity = $submitter->ensureReportOpened();
        $archive = 'internal-data://ncmec/report_' . $entity->report_id . '/posts.json';
        \XF::app()->fs()->put($archive, "[\n]\n");
        \XF::app()->fs()->put(dirname($archive) . '/posts.manifest.jsonl', '');
        $this->insert('xf_usips_ncmec_report_file', ['report_id' => $entity->report_id,
            'case_id' => $fixture['case_id'], 'ncmec_report_id' => $entity->ncmec_report_id,
            'supplemental_key' => 'posts.json', 'original_file_name' => 'posts.json',
            'ncmec_file_id' => 'legacy-posts-' . $entity->report_id, 'file_details_submitted' => 1]);
        $submitter->exportUserData();
        $submitter->finishReport();
        return [$fixture, $this->reportRow($entity->report_id), $source, $archive];
    }

    private function finishedMismatch(): array
    {
        $fixture = $this->caseFixture();
        $dataId = $this->evidence($fixture);
        $path = $this->evidencePath($dataId);
        $this->client->omitFinishedFiles = true;
        $this->runJob($fixture['case_id']);
        $report = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE case_id = ?', $fixture['case_id']);
        self::assertGreaterThan(0, (int)$report['submitted_on']);
        self::assertSame(0, (int)$report['files_verified']);
        $this->assertEvidenceRetained($fixture, $dataId, $path);
        return [$fixture, $report, $dataId, $path];
    }

    private function finishedReview(array $fixture, array $report): array
    {
        return ['case_id' => $fixture['case_id'], 'report_id' => (int)$report['report_id'],
            'ncmec_report_id' => (int)$report['ncmec_report_id'], 'status' => 'finished',
            'file_ids' => array_values(array_column($this->reportFiles($report['report_id']), 'ncmec_file_id')),
            'reference' => 'Fixture external receipt confirms completed remote report'];
    }

    private function expiredReview(array $fixture, array $report): array
    {
        return ['case_id' => $fixture['case_id'], 'report_id' => (int)$report['report_id'],
            'ncmec_report_id' => (int)$report['ncmec_report_id'], 'status' => 'expired',
            'confirmed_absent' => true, 'reference' => 'Fixture external confirmation: old unfinished remote report expired'];
    }

    private function reportRow(int $reportId): array
    {
        return \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE report_id = ?', $reportId);
    }

    private function reportFiles(int $reportId): array
    {
        return \XF::db()->fetchAll('SELECT * FROM xf_usips_ncmec_report_file WHERE report_id = ? ORDER BY file_id', $reportId);
    }

    private function audits(int $reportId): array
    {
        return \XF::db()->fetchAll('SELECT * FROM xf_usips_ncmec_recovery_log WHERE report_id = ? ORDER BY recovery_id', $reportId);
    }

    private function contentAssociation(array $fixture, int $postId): array
    {
        return \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_content WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$fixture['incident_id'], 'post', $postId]);
    }

    private function apiLog(array $report, string $code, array $fileIds = []): int
    {
        $xml = new \SimpleXMLElement('<response><responseCode>' . $code . '</responseCode><reportId>'
            . (int)$report['ncmec_report_id'] . '</reportId><files/></response>');
        foreach ($fileIds as $fileId)
        {
            $xml->files->addChild('fileId', $fileId);
        }
        return $this->insert('xf_usips_ncmec_api_log', ['report_id' => $report['report_id'],
            'request_method' => 'POST', 'request_endpoint' => '/finish',
            'request_url' => 'https://exttest.cybertip.org/ispws/finish',
            'request_data' => json_encode(['id' => (int)$report['ncmec_report_id']], JSON_THROW_ON_ERROR),
            'response_code' => 200, 'response_data' => $xml->asXML(), 'environment' => 'test',
            'success' => $code === '0' ? 1 : 0]);
    }
}
