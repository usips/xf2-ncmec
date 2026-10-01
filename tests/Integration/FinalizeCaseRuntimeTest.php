<?php

namespace USIPS\NCMEC\Tests\Integration;

final class FinalizeCaseRuntimeTest extends RuntimeTestCase
{
    public function testLaterUploadFailureKeepsEveryOriginalAfterTheUnfinishedRemoteReportExpires(): void
    {
        $fixture = $this->caseFixture();
        $firstId = $this->evidence($fixture);
        $laterId = $this->evidence($fixture);
        $firstPath = $this->evidencePath($firstId);
        $laterPath = $this->evidencePath($laterId);
        $this->client->failUploadDataIds[$laterId] = true;

        $this->runJob($fixture['case_id'], [], 80, 2.1);
        $report = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE case_id = ?', $fixture['case_id']);
        self::assertSame(1, (int)$this->receipt($firstId)['file_details_submitted']);
        self::assertSame(0, (int)$this->receipt($laterId)['file_details_submitted']);
        self::assertSame('', (string)$this->receipt($laterId)['ncmec_file_id']);
        self::assertSame(0, $this->client->finishCalls);
        self::assertNull($report['submitted_on']);
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        $this->assertEvidenceRetained($fixture, $firstId, $firstPath);
        $this->assertEvidenceRetained($fixture, $laterId, $laterPath);

        \XF::$time += 86401;
        $this->client->abandonUnfinishedReport((int)$report['ncmec_report_id']);
        \XF::em()->clearEntityCache();
        $this->assertAttachmentCleanupRejected($this->submitter($fixture));
        $this->assertEvidenceRetained($fixture, $firstId, $firstPath);
        $this->assertEvidenceRetained($fixture, $laterId, $laterPath);
        $this->assertNoStagedFilesRemain();
    }

    public function testFinishFailureKeepsEveryAcknowledgedOriginalAfterTheRemoteReportExpires(): void
    {
        $fixture = $this->caseFixture();
        $firstId = $this->evidence($fixture);
        $laterId = $this->evidence($fixture);
        $firstPath = $this->evidencePath($firstId);
        $laterPath = $this->evidencePath($laterId);
        $this->client->finishCode = '503';

        $this->runJob($fixture['case_id']);
        $report = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE case_id = ?', $fixture['case_id']);
        self::assertSame(1, $this->client->finishCalls);
        self::assertSame(1, (int)$this->receipt($firstId)['file_details_submitted']);
        self::assertSame(1, (int)$this->receipt($laterId)['file_details_submitted']);
        self::assertNull($report['submitted_on']);
        self::assertSame(0, (int)$report['files_verified']);

        \XF::$time += 86401;
        $this->client->abandonUnfinishedReport((int)$report['ncmec_report_id']);
        \XF::em()->clearEntityCache();
        $this->assertAttachmentCleanupRejected($this->submitter($fixture));
        $this->assertEvidenceRetained($fixture, $firstId, $firstPath);
        $this->assertEvidenceRetained($fixture, $laterId, $laterPath);
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        $this->assertNoStagedFilesRemain();
    }

    public function testActualJobAndResumeKeepRemoteFinishDurableWhenReturnedFilesDoNotMatch(): void
    {
        $fixture = $this->caseFixture();
        $thread = $this->thread($fixture);
        $this->associateContent($fixture, 'post', $thread['post_id']);
        $dataId = $this->evidence($fixture);
        $path = $this->evidencePath($dataId);
        $this->client->omitFinishedFiles = true;

        $this->runJob($fixture['case_id']);
        $report = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE case_id = ?', $fixture['case_id']);
        self::assertGreaterThan(0, (int)$report['submitted_on']);
        self::assertSame(0, (int)$report['files_verified']);
        self::assertSame(1, $this->client->finishCalls);
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertNotEmpty(\XF::db()->fetchAllColumn('SELECT message FROM xf_error_log WHERE message LIKE ?',
            'NCMEC Report #' . $report['report_id'] . ' finished but NCMEC response is missing file IDs:%'));
        $this->assertEvidenceRetained($fixture, $dataId, $path);
        self::assertSame('visible', \XF::db()->fetchOne('SELECT discussion_state FROM xf_thread WHERE thread_id = ?', $thread['thread_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content WHERE incident_id = ?', $fixture['incident_id']));

        $archive = 'internal-data://ncmec/report_' . $report['report_id'] . '/posts.json';
        $before = \XF::app()->fs()->read($archive);
        \XF::em()->clearEntityCache();
        $this->runJob($fixture['case_id']);
        self::assertSame(1, $this->client->finishCalls, 'A resumed job must not repeat a successful remote finish.');
        self::assertSame($report, \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE report_id = ?', $report['report_id']));
        self::assertSame($before, \XF::app()->fs()->read($archive));
        $this->assertEvidenceRetained($fixture, $dataId, $path);
        self::assertSame('visible', \XF::db()->fetchOne('SELECT discussion_state FROM xf_thread WHERE thread_id = ?', $thread['thread_id']));
        $this->assertNoStagedFilesRemain();
    }

    public function testLegacyDanglingContentIsExportedAsMissingAndTheCaseCanComplete(): void
    {
        $fixture = $this->caseFixture();
        $thread = $this->thread($fixture);
        $this->associateContent($fixture, 'post', $thread['reply_id']);
        \XF::db()->delete('xf_post', 'post_id = ?', $thread['reply_id']);
        \XF::em()->clearEntityCache();

        $this->runJob($fixture['case_id']);
        $report = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE case_id = ?', $fixture['case_id']);
        self::assertSame(1, $this->client->finishCalls);
        self::assertSame(1, (int)$report['files_verified']);
        self::assertGreaterThan(0, (int)$report['submitted_on']);
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_incident WHERE incident_id = ?', $fixture['incident_id']));
        $archive = 'internal-data://ncmec/report_' . $report['report_id'] . '/posts.json';
        $payload = json_decode(\XF::app()->fs()->read($archive), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $payload);
        self::assertSame('missing', $payload[0]['_ncmec_export']['source_status']);
        self::assertFalse($payload[0]['_ncmec_export']['content_exported']);
        self::assertSame($thread['reply_id'], $payload[0]['_ncmec_export']['content_id']);
        self::assertArrayNotHasKey('message', $payload[0]);
        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_post WHERE post_id = ?', $thread['reply_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$fixture['incident_id'], 'post', $thread['reply_id']]));
        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_report_file WHERE report_id = ? AND data_id IS NOT NULL', $report['report_id']),
            'Sending an absence record must not invent an original attachment receipt.');
        $this->assertNoStagedFilesRemain();
    }

    public function testOpenLegacyExportAddsConfirmedMissingSupplementWithoutChangingItsOriginalArchive(): void
    {
        $fixture = $this->caseFixture();
        $thread = $this->thread($fixture);
        $this->associateContent($fixture, 'post', $thread['reply_id']);
        \XF::db()->delete('xf_post', 'post_id = ?', $thread['reply_id']);
        \XF::em()->clearEntityCache();
        $submitter = $this->submitter($fixture);
        $report = $submitter->ensureReportOpened();

        // Earlier exporters omitted the dangling row and already uploaded this
        // empty snapshot. Its receipt makes those original bytes immutable.
        $archive = 'internal-data://ncmec/report_' . $report->report_id . '/posts.json';
        $manifest = 'internal-data://ncmec/report_' . $report->report_id . '/posts.manifest.jsonl';
        \XF::app()->fs()->put($archive, "[\n]\n");
        \XF::app()->fs()->put($manifest, '');
        $legacyFileId = $this->insert('xf_usips_ncmec_report_file', ['report_id' => $report->report_id,
            'case_id' => $fixture['case_id'], 'ncmec_report_id' => $report->ncmec_report_id,
            'supplemental_key' => 'posts.json', 'original_file_name' => 'posts.json',
            'ncmec_file_id' => 'legacy-posts-' . $report->report_id, 'file_details_submitted' => 1]);
        $legacyReceipt = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report_file WHERE file_id = ?', $legacyFileId);
        $submitter->exportUserData();
        $this->client->failSupplementalDetails = 1;

        $this->runJob($fixture['case_id']);
        $companion = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report_file WHERE report_id = ? AND supplemental_key = ?',
            [$report->report_id, 'posts.missing.json']);
        self::assertNotEmpty($companion);
        self::assertNotEmpty($companion['ncmec_file_id']);
        self::assertSame(0, (int)$companion['file_details_submitted']);
        self::assertSame(0, $this->client->finishCalls);
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_report WHERE report_id = ?', $report->report_id));
        $association = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$fixture['incident_id'], 'post', $thread['reply_id']]);
        self::assertFalse(\USIPS\NCMEC\ContentExport::containsAssociation(\XF::app(), (int)$report->report_id, $association),
            'An uploaded missing-source companion without fileinfo success must not acknowledge the association.');
        self::assertSame("[\n]\n", \XF::app()->fs()->read($archive));
        self::assertSame('', \XF::app()->fs()->read($manifest));
        $companionArchive = 'internal-data://ncmec/report_' . $report->report_id . '/posts.missing.json';
        $companionBefore = \XF::app()->fs()->read($companionArchive);
        $payload = json_decode($companionBefore, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $payload);
        self::assertSame('missing', $payload[0]['_ncmec_export']['source_status']);
        self::assertFalse($payload[0]['_ncmec_export']['content_exported']);
        self::assertSame($thread['reply_id'], $payload[0]['_ncmec_export']['content_id']);
        $uploadCalls = $this->client->uploadCalls;

        \XF::em()->clearEntityCache();
        $this->runJob($fixture['case_id']);
        self::assertSame($uploadCalls, $this->client->uploadCalls, 'The resumed companion must reuse its persisted upload receipt.');
        self::assertSame(1, $this->client->finishCalls);
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT file_details_submitted FROM xf_usips_ncmec_report_file WHERE file_id = ?', $companion['file_id']));
        self::assertSame($companion['ncmec_file_id'], \XF::db()->fetchOne('SELECT ncmec_file_id FROM xf_usips_ncmec_report_file WHERE file_id = ?', $companion['file_id']));
        self::assertSame($legacyReceipt, \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report_file WHERE file_id = ?', $legacyFileId));
        self::assertSame("[\n]\n", \XF::app()->fs()->read($archive));
        self::assertSame('', \XF::app()->fs()->read($manifest));
        self::assertSame($companionBefore, \XF::app()->fs()->read($companionArchive));
        self::assertSame(0, $this->submitter($fixture)->countUnacknowledgedContent());
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$fixture['incident_id'], 'post', $thread['reply_id']]));
        $this->assertNoStagedFilesRemain();
    }

    public function testFinishedLegacyExportCannotAppendMissingMetadataOrFalselyAcknowledgeIt(): void
    {
        $fixture = $this->caseFixture();
        $thread = $this->thread($fixture);
        $this->associateContent($fixture, 'post', $thread['reply_id']);
        \XF::db()->delete('xf_post', 'post_id = ?', $thread['reply_id']);
        \XF::em()->clearEntityCache();
        $submitter = $this->submitter($fixture);
        $report = $submitter->ensureReportOpened();
        $archive = 'internal-data://ncmec/report_' . $report->report_id . '/posts.json';
        $manifest = 'internal-data://ncmec/report_' . $report->report_id . '/posts.manifest.jsonl';
        \XF::app()->fs()->put($archive, "[\n]\n");
        \XF::app()->fs()->put($manifest, '');
        $this->insert('xf_usips_ncmec_report_file', ['report_id' => $report->report_id,
            'case_id' => $fixture['case_id'], 'ncmec_report_id' => $report->ncmec_report_id,
            'supplemental_key' => 'posts.json', 'original_file_name' => 'posts.json',
            'ncmec_file_id' => 'legacy-posts-' . $report->report_id, 'file_details_submitted' => 1]);
        $submitter->exportUserData();
        $submitter->finishReport();
        $before = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE report_id = ?', $report->report_id);
        $uploadCalls = $this->client->uploadCalls;
        $detailCalls = $this->client->detailCalls;
        self::assertSame(1, $submitter->countUnacknowledgedContent());

        \XF::em()->clearEntityCache();
        $this->submitter($fixture)->exportContentType('post');
        $this->runJob($fixture['case_id']);
        self::assertSame($uploadCalls, $this->client->uploadCalls, 'A finished report cannot accept a missing-source companion.');
        self::assertSame($detailCalls, $this->client->detailCalls);
        self::assertSame(1, $this->client->finishCalls);
        self::assertSame($before, \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE report_id = ?', $report->report_id));
        self::assertSame("[\n]\n", \XF::app()->fs()->read($archive));
        self::assertSame('', \XF::app()->fs()->read($manifest));
        self::assertFalse(\XF::app()->fs()->has('internal-data://ncmec/report_' . $report->report_id . '/posts.missing.json'));
        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_report_file WHERE report_id = ? AND supplemental_key = ?',
            [$report->report_id, 'posts.missing.json']));
        self::assertSame(1, $this->submitter($fixture)->countUnacknowledgedContent());
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertNotEmpty(\XF::db()->fetchAllColumn('SELECT message FROM xf_error_log WHERE message LIKE ?',
            'NCMEC Case #' . $fixture['case_id'] . '%separate report%'));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$fixture['incident_id'], 'post', $thread['reply_id']]));
        $this->assertNoStagedFilesRemain();
    }

    public static function lateEvidenceTypes(): array
    {
        return [['attachment'], ['post']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lateEvidenceTypes')]
    public function testLateEvidenceForOneSubjectDoesNotPreventAnotherSubjectFromFinishing(string $type): void
    {
        $first = $this->caseFixture();
        $second = $this->additionalSubject($first);
        $oldDataId = $this->evidence($first);
        $oldPath = $this->evidencePath($oldDataId);
        $firstSubmitter = $this->submitter($first);
        $firstReport = $firstSubmitter->ensureReportOpened();
        $firstSubmitter->processAttachmentsBatch([\XF::em()->find('XF:AttachmentData', $oldDataId)], 1);
        $firstSubmitter->exportUserData();
        $firstSubmitter->finishReport();
        $frozenReport = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE report_id = ?', $firstReport->report_id);
        $archive = 'internal-data://ncmec/report_' . $firstReport->report_id . '/users.json';
        $archiveBefore = \XF::app()->fs()->read($archive);

        if ($type === 'attachment')
        {
            $lateId = $this->evidence($first);
            $latePath = $this->evidencePath($lateId);
        }
        else
        {
            $thread = $this->thread($first);
            \XF::db()->update('xf_post', ['user_id' => $first['user_id']], 'post_id = ?', $thread['reply_id']);
            $lateId = $thread['reply_id'];
            $this->associateContent($first, 'post', $lateId);
        }
        $secondDataId = $this->evidence($second);
        $secondPath = $this->evidencePath($secondDataId);
        \XF::em()->clearEntityCache();

        $states = $this->runJob($first['case_id'], ['user_ids' => [$first['user_id'], $second['user_id']]]);
        self::assertNotEmpty($states);
        $secondReport = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE case_id = ? AND subject_user_id = ?',
            [$second['case_id'], $second['user_id']]);
        self::assertNotEmpty($secondReport);
        self::assertGreaterThan(0, (int)$secondReport['submitted_on']);
        self::assertSame(1, (int)$secondReport['files_verified']);
        self::assertSame([$firstReport->ncmec_report_id, (int)$secondReport['ncmec_report_id']], $this->client->finishReportIds);
        self::assertSame($frozenReport, \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE report_id = ?', $firstReport->report_id));
        self::assertSame($archiveBefore, \XF::app()->fs()->read($archive));
        self::assertSame(1, (int)$this->receipt($secondDataId)['file_details_submitted']);
        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_attachment_data WHERE data_id = ?', $secondDataId));
        self::assertFalse(\XF::app()->fs()->has($secondPath));
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $first['case_id']));
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_incident WHERE incident_id = ?', $first['incident_id']));
        $this->assertEvidenceRetained($first, $oldDataId, $oldPath);
        if ($type === 'attachment')
        {
            $this->assertEvidenceRetained($first, $lateId, $latePath);
            self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_report_file WHERE report_id = ? AND data_id = ?', [$firstReport->report_id, $lateId]));
        }
        else
        {
            self::assertSame('Unrelated reply', \XF::db()->fetchOne('SELECT message FROM xf_post WHERE post_id = ?', $lateId));
            self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
                WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$first['incident_id'], 'post', $lateId]));
        }
        $this->assertNoStagedFilesRemain();
    }

    public function testActualJobCompletesThroughResumesWithoutCascadingWholeThreadEvidence(): void
    {
        $fixture = $this->caseFixture();
        $thread = $this->thread($fixture);
        $this->associateContent($fixture, 'post', $thread['post_id']);
        $this->associateContent($fixture, 'thread', $thread['thread_id']);
        $dataId = $this->evidence($fixture);

        $states = $this->runJob($fixture['case_id']);
        self::assertGreaterThan(5, count($states), 'The actual job must traverse serialized submission and cleanup chunks.');
        self::assertContains('files', array_column($states, 'state'));
        self::assertContains('content', array_column($states, 'state'));
        self::assertSame(1, $this->client->submitCalls);
        self::assertSame(1, $this->client->finishCalls);
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_incident WHERE incident_id = ?', $fixture['incident_id']));
        self::assertSame('deleted', \XF::db()->fetchOne('SELECT discussion_state FROM xf_thread WHERE thread_id = ?', $thread['thread_id']));
        self::assertSame(2, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_post WHERE thread_id = ?', $thread['thread_id']), 'First-post cleanup must keep unrelated replies.');
        self::assertSame(2, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content WHERE incident_id = ?', $fixture['incident_id']));
        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_attachment_data WHERE data_id = ?', $dataId));
        $this->assertNoStagedFilesRemain();
    }

    public function testActualJobFinishesSentEvidenceThatAnotherUnsubmittedIncidentMustRetain(): void
    {
        $fixture = $this->caseFixture();
        $other = $this->caseFixture($fixture['user_id']);
        $dataId = $this->evidence($fixture);
        $this->associateEvidence($other, $dataId);
        \XF::db()->update('xf_attachment_data', ['usips_ncmec_incident_count' => 2], 'data_id = ?', $dataId);
        \XF::em()->clearEntityCache();

        $this->runJob($fixture['case_id']);
        self::assertSame(1, $this->client->finishCalls);
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $other['case_id']));
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_incident WHERE incident_id = ?', $other['incident_id']));
        self::assertSame(1, (int)$this->receipt($dataId)['file_details_submitted']);
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_attachment_data WHERE data_id = ?', $dataId));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_attachment_data
            WHERE incident_id = ? AND data_id = ?', [$other['incident_id'], $dataId]));
        $this->assertNoStagedFilesRemain();
    }

    public function testLegacySingleReportWithoutCapturedSubjectsCompletesWhileRetainingEvidence(): void
    {
        $fixture = $this->caseFixture();
        $this->singleReport($fixture);
        $thread = $this->thread($fixture);
        $this->associateContent($fixture, 'post', $thread['post_id']);
        $dataId = $this->evidence($fixture);
        $report = $this->submitter($fixture)->ensureReportOpened();
        \XF::db()->update('xf_usips_ncmec_report', ['subject_user_ids' => null], 'report_id = ?', $report->report_id);
        \XF::em()->clearEntityCache();

        $this->runJob($fixture['case_id']);
        self::assertSame(1, $this->client->submitCalls, 'The legacy opened report must keep its remote identity.');
        self::assertSame(1, $this->client->finishCalls);
        self::assertNull(\XF::db()->fetchOne('SELECT subject_user_ids FROM xf_usips_ncmec_report WHERE report_id = ?', $report->report_id));
        self::assertSame(1, (int)$this->receipt($dataId)['file_details_submitted']);
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_report WHERE report_id = ?', $report->report_id));
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_incident WHERE incident_id = ?', $fixture['incident_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_attachment_data WHERE data_id = ?', $dataId));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_attachment_data
            WHERE incident_id = ? AND data_id = ?', [$fixture['incident_id'], $dataId]));
        self::assertSame('visible', \XF::db()->fetchOne('SELECT discussion_state FROM xf_thread WHERE thread_id = ?', $thread['thread_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content WHERE incident_id = ?', $fixture['incident_id']));
        $this->assertNoStagedFilesRemain();
    }

    public function testActualJobHaltsAtFinishWhenAnUnsentOriginalIsMissing(): void
    {
        $fixture = $this->caseFixture();
        $dataId = $this->evidence($fixture, false);
        \XF::db()->delete('xf_attachment_data', 'data_id = ?', $dataId);
        \XF::em()->clearEntityCache();
        $this->submitter($fixture)->ensureReportOpened();

        $states = $this->runJob($fixture['case_id'], ['state' => 'finish', 'user_ids' => [$fixture['user_id']]]);
        self::assertNotEmpty($states);
        self::assertSame(0, $this->client->finishCalls);
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_report WHERE case_id = ?', $fixture['case_id']));
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT finalized_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
    }

    public function testResumeOfAlreadyFinishedReportSkipsUploadsAndExportsAndCompletesCleanup(): void
    {
        $fixture = $this->caseFixture();
        $thread = $this->thread($fixture);
        $this->associateContent($fixture, 'post', $thread['post_id']);
        $submitter = $this->submitter($fixture);
        $report = $submitter->ensureReportOpened();
        $submitter->exportUserData();
        $submitter->exportContentType('post');
        $submitter->finishReport();
        $path = 'internal-data://ncmec/report_' . $report->report_id . '/posts.json';
        $before = \XF::app()->fs()->read($path);
        $this->client = new FakeNcmecClient();

        $this->runJob($fixture['case_id']);
        self::assertSame(0, $this->client->submitCalls);
        self::assertSame(0, $this->client->uploadCalls);
        self::assertSame(0, $this->client->detailCalls);
        self::assertSame(0, $this->client->finishCalls);
        self::assertSame($before, \XF::app()->fs()->read($path));
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertSame('deleted', \XF::db()->fetchOne('SELECT discussion_state FROM xf_thread WHERE thread_id = ?', $thread['thread_id']));
        self::assertSame(2, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_post WHERE thread_id = ?', $thread['thread_id']));
    }

    public function testResumeOfFinishedReportRetainsNewEvidenceWithoutInventingAReceipt(): void
    {
        $fixture = $this->caseFixture();
        $oldDataId = $this->evidence($fixture);
        $submitter = $this->submitter($fixture);
        $report = $submitter->ensureReportOpened();
        $submitter->processAttachmentsBatch([\XF::em()->find('XF:AttachmentData', $oldDataId)], 1);
        $submitter->exportUserData();
        $submitter->finishReport();
        $finishedReport = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE report_id = ?', $report->report_id);
        $archive = 'internal-data://ncmec/report_' . $report->report_id . '/users.json';
        $before = \XF::app()->fs()->read($archive);

        $newDataId = $this->evidence($fixture);
        \XF::em()->clearEntityCache();
        $this->client = new FakeNcmecClient();
        $states = $this->runJob($fixture['case_id']);

        self::assertNotEmpty($states, 'The finished report must retain unacknowledged evidence.');
        self::assertSame(0, $this->client->submitCalls);
        self::assertSame(0, $this->client->uploadCalls);
        self::assertSame(0, $this->client->detailCalls);
        self::assertSame(0, $this->client->finishCalls);
        self::assertSame($finishedReport, \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE report_id = ?', $report->report_id));
        self::assertSame($before, \XF::app()->fs()->read($archive));
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_incident WHERE incident_id = ?', $fixture['incident_id']));
        self::assertNull(\XF::db()->fetchOne('SELECT finalized_on FROM xf_usips_ncmec_incident WHERE incident_id = ?', $fixture['incident_id']));
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT finalized_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_attachment_data WHERE data_id = ?', $newDataId));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_attachment_data
            WHERE incident_id = ? AND data_id = ?', [$fixture['incident_id'], $newDataId]));
        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_report_file WHERE report_id = ? AND data_id = ?', [$report->report_id, $newDataId]));
        self::assertSame(1, (int)$this->receipt($oldDataId)['file_details_submitted']);
    }

    public function testResumeOfFinishedReportRetainsLateTextOnlyAssociationWithoutManifestMembership(): void
    {
        $fixture = $this->caseFixture();
        $thread = $this->thread($fixture);
        \XF::db()->update('xf_post', ['user_id' => $fixture['user_id']], 'post_id = ?', $thread['reply_id']);
        $this->associateContent($fixture, 'post', $thread['post_id']);
        $submitter = $this->submitter($fixture);
        $report = $submitter->ensureReportOpened();
        $submitter->exportContentType('post');
        $submitter->finishReport();
        $finishedReport = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE report_id = ?', $report->report_id);
        $archive = 'internal-data://ncmec/report_' . $report->report_id . '/posts.json';
        $manifest = 'internal-data://ncmec/report_' . $report->report_id . '/posts.manifest.jsonl';
        $archiveBefore = \XF::app()->fs()->read($archive);
        $manifestBefore = \XF::app()->fs()->read($manifest);

        $this->associateContent($fixture, 'post', $thread['reply_id']);
        \XF::em()->clearEntityCache();
        self::assertSame(0, $this->submitter($fixture)->countOutstandingEvidence(), 'This late evidence has no attachment files.');
        self::assertSame(1, $this->submitter($fixture)->countUnacknowledgedContent());
        $this->client = new FakeNcmecClient();
        $states = $this->runJob($fixture['case_id']);

        self::assertNotEmpty($states);
        self::assertSame(0, $this->client->submitCalls);
        self::assertSame(0, $this->client->uploadCalls);
        self::assertSame(0, $this->client->detailCalls);
        self::assertSame(0, $this->client->finishCalls);
        self::assertSame($finishedReport, \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE report_id = ?', $report->report_id));
        self::assertSame($archiveBefore, \XF::app()->fs()->read($archive));
        self::assertSame($manifestBefore, \XF::app()->fs()->read($manifest));
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_incident WHERE incident_id = ?', $fixture['incident_id']));
        self::assertSame('visible', \XF::db()->fetchOne('SELECT message_state FROM xf_post WHERE post_id = ?', $thread['reply_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$fixture['incident_id'], 'post', $thread['reply_id']]));
    }

    public function testSupplementalFileinfoFailureLeavesReportOpenAndResumeReusesExportReceipt(): void
    {
        $fixture = $this->caseFixture();
        $this->client->failSupplementalDetails = 1;
        $this->runJob($fixture['case_id']);
        self::assertSame(0, $this->client->finishCalls);
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        $report = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE case_id = ?', $fixture['case_id']);
        self::assertGreaterThan(0, (int)$report['ncmec_report_id']);
        self::assertNull($report['submitted_on']);
        $usersReceipt = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report_file WHERE report_id = ? AND supplemental_key = ?', [$report['report_id'], 'users.json']);
        self::assertNotSame('', (string)$usersReceipt['ncmec_file_id']);
        self::assertSame(0, (int)$usersReceipt['file_details_submitted']);
        $archive = 'internal-data://ncmec/report_' . $report['report_id'] . '/users.json';
        $before = \XF::app()->fs()->read($archive);

        $this->runJob($fixture['case_id']);
        self::assertSame(1, $this->client->submitCalls, 'A resumed open report must reuse the original remote report ID.');
        self::assertSame(1, $this->client->finishCalls);
        self::assertSame($before, \XF::app()->fs()->read($archive), 'A retry must preserve the bytes already uploaded.');
        self::assertSame($usersReceipt['ncmec_file_id'], \XF::db()->fetchOne('SELECT ncmec_file_id FROM xf_usips_ncmec_report_file WHERE file_id = ?', $usersReceipt['file_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT file_details_submitted FROM xf_usips_ncmec_report_file WHERE file_id = ?', $usersReceipt['file_id']));
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
        $this->assertNoStagedFilesRemain();
    }
}
