<?php

namespace USIPS\NCMEC\Tests\Integration;

final class SubmitterRuntimeTest extends RuntimeTestCase
{
    public function testFileinfoRetryReusesPersistedUploadReceiptAndThenCleansOnlyLocalCopy(): void
    {
        $fixture = $this->caseFixture();
        $dataId = $this->evidence($fixture);
        $submitter = $this->submitter($fixture);
        $submitter->ensureReportOpened();
        $this->client->failFileDetails = 1;
        $data = \XF::em()->find('XF:AttachmentData', $dataId);

        $first = $submitter->processAttachmentsBatch([$data, $data], 2);
        self::assertFalse($first[$dataId]['ok']);
        $receipt = $this->receipt($dataId);
        self::assertNotSame('', (string)$receipt['ncmec_file_id']);
        self::assertSame(0, (int)$receipt['file_details_submitted']);
        self::assertSame(1, $submitter->countOutstandingEvidence());
        self::assertNotNull(\XF::em()->find('XF:AttachmentData', $dataId));
        self::assertSame(1, $this->client->uploadCalls, 'A duplicated batch input must upload only once.');

        // A new service/entity cache models a retry in a subsequent job chunk.
        \XF::em()->clearEntityCache();
        $retry = $this->submitter($fixture);
        $second = $retry->processAttachmentsBatch([\XF::em()->find('XF:AttachmentData', $dataId)], 2);
        self::assertTrue($second[$dataId]['ok']);
        self::assertSame('deleted', $second[$dataId]['cleanup']);
        self::assertSame($receipt['ncmec_file_id'], $this->receipt($dataId)['ncmec_file_id']);
        self::assertSame(1, (int)$this->receipt($dataId)['file_details_submitted']);
        self::assertSame(1, $this->client->uploadCalls, 'Retrying fileinfo must not upload the evidence a second time.');
        self::assertSame(2, $this->client->detailCalls);
        self::assertSame(0, $retry->countOutstandingEvidence());
        self::assertSame([$dataId => true], $retry->getMissingAttachmentSendState([$dataId]));
        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_attachment_data WHERE data_id = ?', $dataId));
        $this->assertNoStagedFilesRemain();
    }

    public function testConfirmedSharedEvidenceRemainsSentWhenAnotherIncidentRetainsOriginal(): void
    {
        $fixture = $this->caseFixture();
        $other = $this->caseFixture($fixture['user_id']);
        $dataId = $this->evidence($fixture);
        $this->associateEvidence($other, $dataId);
        \XF::db()->update('xf_attachment_data', ['usips_ncmec_incident_count' => 2], 'data_id = ?', $dataId);
        $submitter = $this->submitter($fixture);
        $submitter->ensureReportOpened();

        $results = $submitter->processAttachmentsBatch([\XF::em()->find('XF:AttachmentData', $dataId)], 1);
        self::assertTrue($results[$dataId]['ok']);
        self::assertSame('retained', $results[$dataId]['cleanup']);
        self::assertSame(0, $submitter->countOutstandingEvidence(), 'A complete receipt is sent even when a hold keeps the bytes.');
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_attachment_data WHERE data_id = ?', $dataId));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_attachment_data
            WHERE incident_id = ? AND data_id = ?', [$other['incident_id'], $dataId]));

        $submitter->processAttachmentsBatch([\XF::em()->find('XF:AttachmentData', $dataId)], 1);
        self::assertSame(1, $this->client->uploadCalls);
        self::assertSame(1, $this->client->detailCalls);
        $this->assertNoStagedFilesRemain();
    }

    public function testAddingASingleReportSubjectCannotExpandItsPersistedCleanupScope(): void
    {
        $fixture = $this->caseFixture();
        $this->singleReport($fixture);
        $dataId = $this->evidence($fixture);
        $report = $this->submitter($fixture)->ensureReportOpened();
        self::assertSame([$fixture['user_id']], $report->subject_user_ids);

        // The new subject is in the same case and shares the exact same data
        // uploaded by the original subject, after the report scope was frozen.
        $newSubjectId = $this->subject();
        $newIncidentId = $this->insert('xf_usips_ncmec_incident', ['case_id' => $fixture['case_id'],
            'title' => 'Later subject hold', 'user_id' => 0, 'username' => 'System']);
        $this->insert('xf_usips_ncmec_incident_user', ['incident_id' => $newIncidentId,
            'user_id' => $newSubjectId, 'username' => 'NcmecFixture']);
        $this->associateEvidence(['case_id' => $fixture['case_id'], 'incident_id' => $newIncidentId,
            'user_id' => $newSubjectId], $dataId);
        \XF::db()->update('xf_attachment_data', ['usips_ncmec_incident_count' => 2], 'data_id = ?', $dataId);
        \XF::em()->clearEntityCache();

        // Reconstructing the service with all current subjects must not turn
        // those newer subjects into an exemption for the older report.
        $expanded = \XF::app()->service('USIPS\\NCMEC:Report\\Submitter',
            \XF::em()->find('USIPS\\NCMEC:CaseFile', $fixture['case_id']),
            \XF::em()->findByIds('XF:User', [$fixture['user_id'], $newSubjectId]));
        self::assertSame((int)$report->report_id, (int)$expanded->ensureReportOpened()->report_id);
        $results = $expanded->processAttachmentsBatch([\XF::em()->find('XF:AttachmentData', $dataId)], 1);
        self::assertTrue($results[$dataId]['ok']);
        self::assertSame('retained', $results[$dataId]['cleanup']);
        self::assertSame(0, $expanded->countOutstandingEvidence());
        $expanded->finishReport();

        $persistedScope = json_decode(\XF::db()->fetchOne('SELECT subject_user_ids FROM xf_usips_ncmec_report
            WHERE report_id = ?', $report->report_id), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([$fixture['user_id']], $persistedScope);
        self::assertSame($fixture['user_id'], (int)\XF::db()->fetchOne('SELECT user_id FROM xf_attachment_data WHERE data_id = ?', $dataId));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_attachment_data
            WHERE incident_id = ? AND data_id = ?', [$newIncidentId, $dataId]));
        self::assertSame(1, (int)$this->receipt($dataId)['file_details_submitted']);
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_report WHERE report_id = ?', $report->report_id));
        $this->assertNoStagedFilesRemain();
    }

    public function testMissingEvidenceWithoutACompleteMatchingReceiptStaysOutstanding(): void
    {
        $fixture = $this->caseFixture();
        $dataId = $this->evidence($fixture, false);
        \XF::db()->delete('xf_attachment_data', 'data_id = ?', $dataId);
        \XF::em()->clearEntityCache();
        $submitter = $this->submitter($fixture);
        $report = $submitter->ensureReportOpened();

        self::assertSame(1, $submitter->countOutstandingEvidence());
        self::assertSame([$dataId => false], $submitter->getMissingAttachmentSendState([$dataId]));
        $fileId = $this->insert('xf_usips_ncmec_report_file', ['report_id' => $report->report_id,
            'case_id' => $fixture['case_id'], 'ncmec_report_id' => $report->ncmec_report_id,
            'data_id' => $dataId, 'ncmec_file_id' => 'persisted-file', 'file_details_submitted' => 0]);
        self::assertSame(1, $submitter->countOutstandingEvidence());
        \XF::db()->update('xf_usips_ncmec_report_file', ['file_details_submitted' => 1], 'file_id = ?', $fileId);
        self::assertSame(0, $submitter->countOutstandingEvidence());
        \XF::db()->update('xf_usips_ncmec_report_file', ['ncmec_report_id' => $report->ncmec_report_id + 1], 'file_id = ?', $fileId);
        self::assertSame(1, $submitter->countOutstandingEvidence(), 'A receipt for a different remote report cannot authorize completion.');
    }

    public function testSuccessfulFinishResponseMustContainEveryPersistedUploadedFile(): void
    {
        $fixture = $this->caseFixture();
        $submitter = $this->submitter($fixture);
        $report = $submitter->ensureReportOpened();
        $submitter->exportUserData();
        $this->client->omitFinishedFiles = true;
        try
        {
            $submitter->finishReport();
            self::fail('A response omitting uploaded files must not mark the report submitted.');
        }
        catch (\RuntimeException $e)
        {
            self::assertNotSame('', $e->getMessage());
        }
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_report WHERE report_id = ?', $report->report_id));
        $this->client->omitFinishedFiles = false;
        $submitter->finishReport();
        self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_report WHERE report_id = ?', $report->report_id));
        $this->assertNoStagedFilesRemain();
    }

    public function testErrorFinishResponseCannotMarkTheReportSubmitted(): void
    {
        $fixture = $this->caseFixture();
        $submitter = $this->submitter($fixture);
        $report = $submitter->ensureReportOpened();
        $this->client->finishCode = '503';
        try
        {
            $submitter->finishReport();
            self::fail('An error response must not mark the report submitted.');
        }
        catch (\RuntimeException $e)
        {
            self::assertNotSame('', $e->getMessage());
        }
        self::assertNull(\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_report WHERE report_id = ?', $report->report_id));
    }

    public function testChangedContentAndNewAssociationAfterExportAreRetained(): void
    {
        $fixture = $this->caseFixture();
        $thread = $this->thread($fixture);
        \XF::db()->update('xf_post', ['user_id' => $fixture['user_id']], 'post_id = ?', $thread['reply_id']);
        $this->associateContent($fixture, 'post', $thread['reply_id']);
        $submitter = $this->submitter($fixture);
        $submitter->ensureReportOpened();
        $submitter->exportContentType('post');

        \XF::db()->update('xf_post', ['message' => 'Content changed after the acknowledged export'], 'post_id = ?', $thread['reply_id']);
        $newPostId = $this->insert('xf_post', ['thread_id' => $thread['thread_id'], 'user_id' => $fixture['user_id'],
            'username' => 'NcmecFixture', 'post_date' => \XF::$time, 'message' => 'New evidence after export', 'message_state' => 'visible', 'position' => 2]);
        $this->associateContent($fixture, 'post', $newPostId);
        $submitter->finishReport();
        $cursor = null;
        self::assertTrue($submitter->deleteContent(1, $cursor));
        self::assertSame('Content changed after the acknowledged export', \XF::db()->fetchOne('SELECT message FROM xf_post WHERE post_id = ?', $thread['reply_id']));
        self::assertSame('New evidence after export', \XF::db()->fetchOne('SELECT message FROM xf_post WHERE post_id = ?', $newPostId));
        self::assertSame(2, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content WHERE incident_id = ?', $fixture['incident_id']));
    }

    public function testRetainedThreadAssociationsAdvanceTheCleanupCursorAcrossResumedChunks(): void
    {
        $fixture = $this->caseFixture();
        $thread = $this->thread($fixture);
        $this->associateContent($fixture, 'post', $thread['post_id']);
        $this->associateContent($fixture, 'thread', $thread['thread_id']);
        $submitter = $this->submitter($fixture);
        $submitter->ensureReportOpened();
        $submitter->exportContentType('post');
        $submitter->exportContentType('thread');
        $submitter->finishReport();

        $cursor = null;
        self::assertFalse($submitter->deleteContent(0.000000001, $cursor));
        $firstCursor = $cursor;
        self::assertNotNull($firstCursor);
        self::assertFalse($submitter->deleteContent(0.000000001, $cursor));
        self::assertGreaterThan($firstCursor, $cursor);
        self::assertTrue($submitter->deleteContent(0.000000001, $cursor));
        self::assertSame(2, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content WHERE incident_id = ?', $fixture['incident_id']));
        self::assertSame('deleted', \XF::db()->fetchOne('SELECT discussion_state FROM xf_thread WHERE thread_id = ?', $thread['thread_id']));
        self::assertSame(2, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_post WHERE thread_id = ?', $thread['thread_id']));
    }

    public function testTextOnlyReplyUnderAnotherCasesThreadHoldKeepsItsMapping(): void
    {
        $fixture = $this->caseFixture();
        $other = $this->caseFixture();
        $thread = $this->thread($fixture);
        \XF::db()->update('xf_post', ['user_id' => $fixture['user_id']], 'post_id = ?', $thread['reply_id']);
        $this->associateContent($fixture, 'post', $thread['reply_id']);
        $this->associateContent($other, 'thread', $thread['thread_id']);
        $submitter = $this->submitter($fixture);
        $submitter->ensureReportOpened();
        $submitter->exportContentType('post');
        $submitter->finishReport();

        $cursor = null;
        self::assertTrue($submitter->deleteContent(1, $cursor));
        self::assertSame('visible', \XF::db()->fetchOne('SELECT message_state FROM xf_post WHERE post_id = ?', $thread['reply_id']));
        self::assertSame('visible', \XF::db()->fetchOne('SELECT discussion_state FROM xf_thread WHERE thread_id = ?', $thread['thread_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$fixture['incident_id'], 'post', $thread['reply_id']]));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$other['incident_id'], 'thread', $thread['thread_id']]));
        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_attachment WHERE content_type = ? AND content_id = ?', ['post', $thread['reply_id']]));
    }

    public function testTextOnlyConversationMessageUnderOtherParentOrRecipientHoldKeepsItsMapping(): void
    {
        foreach (['parent', 'recipient'] as $hold)
        {
            $fixture = $this->caseFixture();
            $other = $this->caseFixture();
            $recipientId = $this->subject();
            $conversation = $this->conversation($fixture, $recipientId);
            $this->associateContent($fixture, 'conversation_message', $conversation['message_id']);
            if ($hold === 'parent')
            {
                $this->associateContent($other, 'conversation', $conversation['conversation_id']);
            }
            else
            {
                $this->insert('xf_usips_ncmec_incident_user', ['incident_id' => $other['incident_id'],
                    'user_id' => $recipientId, 'username' => 'NcmecFixture']);
            }
            $submitter = $this->submitter($fixture);
            $submitter->ensureReportOpened();
            $submitter->exportContentType('conversation_message');
            $submitter->finishReport();

            $cursor = null;
            self::assertTrue($submitter->deleteContent(1, $cursor), $hold);
            self::assertSame('Text-only evidence reply', \XF::db()->fetchOne('SELECT message FROM xf_conversation_message
                WHERE message_id = ?', $conversation['message_id']), $hold);
            self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_conversation_master
                WHERE conversation_id = ?', $conversation['conversation_id']), $hold);
            self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
                WHERE incident_id = ? AND content_type = ? AND content_id = ?',
                [$fixture['incident_id'], 'conversation_message', $conversation['message_id']]), $hold);
            self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_attachment WHERE content_type = ? AND content_id = ?',
                ['conversation_message', $conversation['message_id']]), $hold);
        }
    }

    public function testFreshExportCannotAuthorizeAStaleCachedPostMovedToAnotherThread(): void
    {
        $fixture = $this->caseFixture();
        $oldThread = $this->thread($fixture);
        $freshThread = $this->thread($fixture);
        \XF::db()->update('xf_post', ['user_id' => $fixture['user_id']], 'post_id = ?', $oldThread['reply_id']);
        $this->associateContent($fixture, 'post', $oldThread['reply_id']);
        $stalePost = \XF::db()->fetchRow('SELECT * FROM xf_post WHERE post_id = ?', $oldThread['reply_id']);
        $staleParent = \XF::db()->fetchRow('SELECT * FROM xf_thread WHERE thread_id = ?', $oldThread['thread_id']);
        $cached = \XF::em()->find('XF:Post', $oldThread['reply_id']);
        self::assertSame($oldThread['thread_id'], (int)$cached->Thread->thread_id);
        \XF::db()->update('xf_post', ['thread_id' => $freshThread['thread_id']], 'post_id = ?', $oldThread['reply_id']);
        $submitter = $this->submitter($fixture);
        $report = $submitter->ensureReportOpened();
        $submitter->exportContentType('post');
        $payload = json_decode(\XF::app()->fs()->read('internal-data://ncmec/report_' . $report->report_id . '/posts.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($freshThread['thread_id'], $payload[0]['thread_id'], 'The exported source must be the live moved row.');
        $submitter->finishReport();

        // Export releases the global cache. Restore the actual core entities
        // from the saved request snapshot to test cache-vs-live validation.
        $staleEntity = \XF::em()->instantiateEntity('XF:Post', $stalePost);
        $staleEntity->hydrateRelation('Thread', \XF::em()->instantiateEntity('XF:Thread', $staleParent));
        self::assertSame($oldThread['thread_id'], (int)$staleEntity->thread_id);
        $cursor = null;
        self::assertTrue($submitter->deleteContent(1, $cursor));
        self::assertSame($freshThread['thread_id'], (int)\XF::db()->fetchOne('SELECT thread_id FROM xf_post WHERE post_id = ?', $oldThread['reply_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$fixture['incident_id'], 'post', $oldThread['reply_id']]));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_thread WHERE thread_id = ?', $oldThread['thread_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_thread WHERE thread_id = ?', $freshThread['thread_id']));
    }

    public function testUnchangedPostExportCannotAuthorizeAStaleCachedFirstPostParent(): void
    {
        $fixture = $this->caseFixture();
        $thread = $this->thread($fixture);
        \XF::db()->update('xf_post', ['user_id' => $fixture['user_id']], 'post_id = ?', $thread['reply_id']);
        $this->associateContent($fixture, 'post', $thread['reply_id']);
        $postRow = \XF::db()->fetchRow('SELECT * FROM xf_post WHERE post_id = ?', $thread['reply_id']);
        $staleParent = \XF::db()->fetchRow('SELECT * FROM xf_thread WHERE thread_id = ?', $thread['thread_id']);
        $cached = \XF::em()->find('XF:Post', $thread['reply_id']);
        self::assertFalse($cached->isFirstPost());
        \XF::db()->update('xf_thread', ['first_post_id' => $thread['reply_id']], 'thread_id = ?', $thread['thread_id']);
        $submitter = $this->submitter($fixture);
        $submitter->ensureReportOpened();
        $submitter->exportContentType('post');
        $submitter->finishReport();

        $staleEntity = \XF::em()->instantiateEntity('XF:Post', $postRow);
        $staleEntity->hydrateRelation('Thread', \XF::em()->instantiateEntity('XF:Thread', $staleParent));
        self::assertFalse($staleEntity->isFirstPost(), 'The cached deleter tree thinks the live first post is an ordinary reply.');
        $cursor = null;
        self::assertTrue($submitter->deleteContent(1, $cursor));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_post WHERE post_id = ?', $thread['reply_id']));
        self::assertSame($thread['reply_id'], (int)\XF::db()->fetchOne('SELECT first_post_id FROM xf_thread WHERE thread_id = ?', $thread['thread_id']));
        self::assertSame('visible', \XF::db()->fetchOne('SELECT discussion_state FROM xf_thread WHERE thread_id = ?', $thread['thread_id']));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?', [$fixture['incident_id'], 'post', $thread['reply_id']]));
    }
}
