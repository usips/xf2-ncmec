<?php

namespace USIPS\NCMEC\Tests\Integration;

use PHPUnit\Framework\TestCase;
use USIPS\NCMEC\Entity\ReportFile;
use USIPS\NCMEC\Job\FinalizeCase;
use USIPS\NCMEC\Service\Report\Submitter;
use XF\Job\JobResult;

/** Only fake XML serialization; the service's receipt and cleanup paths run. */
class RuntimeSubmitter extends Submitter
{
    protected function buildReportXml(): string
    {
        return '<report/>';
    }

    protected function buildFileDetailsXml(ReportFile $reportFile, string $fileRelevance = 'Reported'): string
    {
        return '<fileDetails><fileId>' . htmlspecialchars((string)$reportFile->ncmec_file_id, ENT_XML1)
            . '</fileId></fileDetails>';
    }
}

/** No production transport object is constructed; unsupported calls fail closed. */
final class FakeNcmecClient
{
    public int $submitCalls = 0;
    public int $uploadCalls = 0;
    public int $detailCalls = 0;
    public int $finishCalls = 0;
    public int $failFileDetails = 0;
    public int $failSupplementalDetails = 0;
    public string $finishCode = '0';
    public bool $omitFinishedFiles = false;
    public array $stagedPaths = [];
    public array $failUploadDataIds = [];
    public array $uploadReportIds = [];
    public array $finishReportIds = [];
    private array $finishedReports = [];
    private array $abandonedReports = [];
    private array $files = [];
    private int $currentReportId = 0;

    public function setReportId(?int $reportId): void
    {
        $this->currentReportId = (int)$reportId;
    }

    public function submitReport(string $xml): \SimpleXMLElement
    {
        $this->submitCalls++;
        return new \SimpleXMLElement('<response><responseCode>0</responseCode><reportId>'
            . (700000 + $this->currentReportId) . '</reportId></response>');
    }

    public function uploadFilesParallel(int $reportId, array $paths, int $lanes, array $context = []): array
    {
        $result = [];
        foreach ($paths as $dataId => $path)
        {
            if (!is_file($path) || filesize($path) === 0)
            {
                throw new \RuntimeException('The real Submitter must stage the fixture bytes.');
            }
            $this->stagedPaths[] = $path;
            $this->uploadCalls++;
            $this->uploadReportIds[] = $reportId;
            if (isset($this->failUploadDataIds[$dataId]) || isset($this->abandonedReports[$reportId]))
            {
                $result[$dataId] = ['ok' => false, 'description' => 'fixture upload failure', 'code' => 503, 'error' => ''];
                continue;
            }
            $fileId = 'evidence-' . $this->currentReportId . '-' . $dataId;
            $this->files[$reportId][$fileId] = true;
            $result[$dataId] = ['ok' => true, 'fileId' => $fileId];
        }
        return $result;
    }

    public function submitFileDetailsParallel(array $xml, int $lanes, array $context = []): array
    {
        $result = [];
        foreach ($xml as $dataId => $payload)
        {
            $this->detailCalls++;
            if ($this->failFileDetails > 0)
            {
                $this->failFileDetails--;
                $result[$dataId] = ['ok' => false, 'description' => 'fixture fileinfo failure', 'code' => 503, 'error' => ''];
            }
            else
            {
                $result[$dataId] = ['ok' => true];
            }
        }
        return $result;
    }

    public function uploadFile(int $reportId, string $path): \SimpleXMLElement
    {
        if (!is_file($path))
        {
            throw new \RuntimeException('Missing real supplemental export.');
        }
        $this->stagedPaths[] = $path;
        $this->uploadCalls++;
        $this->uploadReportIds[] = $reportId;
        if (isset($this->abandonedReports[$reportId]))
        {
            return new \SimpleXMLElement('<response><responseCode>404</responseCode><responseDescription>fixture abandoned report</responseDescription></response>');
        }
        $fileId = 'supplemental-' . $this->currentReportId . '-' . $this->uploadCalls;
        $this->files[$reportId][$fileId] = true;
        return new \SimpleXMLElement('<response><responseCode>0</responseCode><fileId>' . $fileId . '</fileId></response>');
    }

    public function submitFileDetails(string $xml): \SimpleXMLElement
    {
        $this->detailCalls++;
        if ($this->failSupplementalDetails > 0)
        {
            $this->failSupplementalDetails--;
            return new \SimpleXMLElement('<response><responseCode>503</responseCode><responseDescription>fixture supplemental failure</responseDescription></response>');
        }
        return new \SimpleXMLElement('<response><responseCode>0</responseCode></response>');
    }

    public function finishReport(int $reportId): \SimpleXMLElement
    {
        $this->finishCalls++;
        $this->finishReportIds[] = $reportId;
        if (isset($this->finishedReports[$reportId]) || isset($this->abandonedReports[$reportId]))
        {
            return new \SimpleXMLElement('<response><responseCode>409</responseCode><responseDescription>fixture report is already closed or expired</responseDescription></response>');
        }
        if ($this->finishCode === '0')
        {
            $this->finishedReports[$reportId] = true;
        }
        $xml = new \SimpleXMLElement('<response><responseCode>' . $this->finishCode
            . '</responseCode><responseDescription>fixture finish</responseDescription><files/></response>');
        if (!$this->omitFinishedFiles)
        {
            foreach (array_keys($this->files[$reportId] ?? []) as $fileId)
            {
                $xml->files->addChild('fileId', $fileId);
            }
            // Resumed jobs may start with persisted receipts from a previous
            // fake transport instance; model the server's durable file list.
            foreach (\XF::db()->fetchAllColumn('SELECT ncmec_file_id FROM xf_usips_ncmec_report_file
                WHERE report_id = ? AND ncmec_file_id IS NOT NULL AND ncmec_file_id <> ?',
                [$this->currentReportId, '']) as $fileId)
            {
                if (!isset($this->files[$reportId][$fileId]))
                {
                    $xml->files->addChild('fileId', $fileId);
                }
            }
        }
        return $xml;
    }

    public function abandonUnfinishedReport(int $reportId): void
    {
        if (isset($this->finishedReports[$reportId]))
        {
            throw new \LogicException('The fixture must only expire an unfinished remote report.');
        }
        unset($this->files[$reportId]);
        $this->abandonedReports[$reportId] = true;
    }

    public function __call(string $method, array $arguments)
    {
        throw new \LogicException('Unexpected NCMEC transport call: ' . $method);
    }
}

abstract class RuntimeTestCase extends TestCase
{
    protected FakeNcmecClient $client;
    private array $columnDefinitions = [];
    private array $files = [];
    private array $reportIds = [];
    private $originalServiceFactory;
    private $previousVisitor;
    private int $previousTime;
    private bool $pseudonymLogStateSaved = false;
    private $previousMarkedRequests;
    private $previousBoundApps;
    private bool $createdInstallLock = false;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('1', getenv('HB_AUTO_PRUNE_INTEGRATION'));
        self::assertSame(getenv('HB_AUTO_PRUNE_TEST_DB'), \XF::db()->fetchOne('SELECT DATABASE()'));
        foreach (['xf_usips_ncmec_case', 'xf_usips_ncmec_incident', 'xf_usips_ncmec_report_file'] as $table)
        {
            self::assertTrue(\XF::db()->getSchemaManager()->tableExists($table), 'Install NCMEC migrations: ' . $table);
        }
        if (class_exists(\HappyBoard\GuestPosts\Service\Pseudonym\SpamLogPrivacy::class))
        {
            // IdentityAccess marks the shared CLI request pseudonymous, and the
            // error wrapper redacts later log output while the mark stands. Save
            // the process-global marker so a test cannot redact a later test's
            // expected error-log rows in the same PHPUnit process.
            $markedRequests = new \ReflectionProperty(\HappyBoard\GuestPosts\Service\Pseudonym\SpamLogPrivacy::class, 'markedRequests');
            $markedRequests->setAccessible(true);
            $this->previousMarkedRequests = $markedRequests->getValue();
            $boundApps = new \ReflectionProperty(\HappyBoard\GuestPosts\Listener\PseudonymLogs::class, 'boundApps');
            $boundApps->setAccessible(true);
            $this->previousBoundApps = $boundApps->getValue();
            $this->pseudonymLogStateSaved = true;
        }
        if (!\XF::fs()->has('internal-data://install-lock.php'))
        {
            // Core error logging is inert without an installed lock, and tests
            // here assert xf_error_log rows; the isolated store needs the marker.
            \XF\Util\File::writeInstallLock();
            $this->createdInstallLock = true;
        }
        $this->previousTime = \XF::$time;
        $this->previousVisitor = \XF::visitor();
        \XF::setVisitor(\XF::repository('XF:User')->getGuestUser());
        \XF::$time = max(\XF::$time, 1790856000);
        \XF::em()->clearEntityCache();
        \XF::db()->beginTransaction();
        $this->client = new FakeNcmecClient();

        $container = \XF::app()->container();
        $factories = (new \ReflectionProperty($container, 'factory'))->getValue($container);
        $this->originalServiceFactory = $factories['service'][0];
        $original = $this->originalServiceFactory;
        $container->factory('service', function ($class, array $params, $container) use ($original)
        {
            $resolved = ltrim(\XF::stringToClass($class, '\\%s\\Service\\%s'), '\\');
            if ($resolved === 'USIPS\\NCMEC\\Service\\Api\\Client')
            {
                return $this->client;
            }
            if ($resolved === 'USIPS\\NCMEC\\Service\\Report\\Submitter')
            {
                return new RuntimeSubmitter(\XF::app(), ...$params);
            }
            if (str_starts_with($resolved, 'USIPS\\NCMEC\\Service\\Api\\'))
            {
                throw new \LogicException('Integration tests prohibit production NCMEC API services: ' . $resolved);
            }
            return $original($class, $params, $container);
        }, false);
        self::assertSame($this->client, \XF::app()->service('USIPS\\NCMEC:Api\\Client', '', '', 'test'));
    }

    protected function tearDown(): void
    {
        if (isset($this->client))
        {
            // Keep track of service-created report archives before rollback.
            foreach ($this->reportIds as $caseId)
            {
                foreach (\XF::db()->fetchAllColumn('SELECT report_id FROM xf_usips_ncmec_report WHERE case_id = ?', $caseId) as $reportId)
                {
                    $path = 'internal-data://ncmec/report_' . $reportId;
                    \XF::app()->fs()->deleteDir($path);
                }
            }
            if (isset($this->originalServiceFactory))
            {
                \XF::app()->container()->factory('service', $this->originalServiceFactory, false);
            }
            if ($this->pseudonymLogStateSaved)
            {
                $markedRequests = new \ReflectionProperty(\HappyBoard\GuestPosts\Service\Pseudonym\SpamLogPrivacy::class, 'markedRequests');
                $markedRequests->setAccessible(true);
                $markedRequests->setValue(null, $this->previousMarkedRequests);
                $boundApps = new \ReflectionProperty(\HappyBoard\GuestPosts\Listener\PseudonymLogs::class, 'boundApps');
                $boundApps->setAccessible(true);
                $boundApps->setValue(null, $this->previousBoundApps);
            }
            \XF::db()->rollbackAll();
            if ($this->createdInstallLock)
            {
                \XF::fs()->delete('internal-data://install-lock.php');
                $this->createdInstallLock = false;
            }
            foreach ($this->files as $path)
            {
                \XF\Util\File::deleteFromAbstractedPath($path);
            }
            \XF::$time = $this->previousTime;
            \XF::setVisitor($this->previousVisitor);
            \XF::em()->clearEntityCache();
        }
        parent::tearDown();
    }

    /** Use real table definitions so required addon columns also get fixtures. */
    protected function insert(string $table, array $values): int
    {
        $db = \XF::db();
        $columns = $this->columnDefinitions[$table] ??= $db->getSchemaManager()->getTableColumnDefinitions($table);
        foreach ($columns as $column)
        {
            $field = $column['Field'];
            if (array_key_exists($field, $values) || $column['Default'] !== null || $column['Null'] === 'YES'
                || strpos($column['Extra'], 'auto_increment') !== false)
            {
                continue;
            }
            if (preg_match("/^enum\\('([^']+)'/", $column['Type'], $match))
            {
                $values[$field] = $match[1];
            }
            elseif (preg_match('/int|decimal|float|double|bit/', $column['Type']))
            {
                $values[$field] = 0;
            }
            else
            {
                $values[$field] = in_array($field, ['type_data', 'recipients', 'reaction_users', 'report_annotations'], true) ? '[]' : '';
            }
        }
        $db->insert($table, $values);
        return (int)$db->lastInsertId();
    }

    protected function subject(): int
    {
        $name = 'NcmecFixture' . bin2hex(random_bytes(6));
        $id = $this->insert('xf_user', ['username' => $name, 'email' => $name . '@example.invalid',
            'user_state' => 'valid', 'user_group_id' => 2, 'permission_combination_id' => 1, 'is_banned' => 1]);
        $this->insert('xf_user_profile', ['user_id' => $id]);
        $this->insert('xf_user_option', ['user_id' => $id]);
        return $id;
    }

    /** @return array{case_id:int,incident_id:int,user_id:int} */
    protected function caseFixture(?int $subjectId = null): array
    {
        $userId = $subjectId ?: $this->subject();
        $name = \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $userId);
        $caseId = $this->insert('xf_usips_ncmec_case', ['title' => 'NCMEC runtime fixture', 'user_id' => 0,
            'username' => 'System', 'incident_type' => 'Child Pornography (possession, manufacture, and distribution)',
            'report_annotations' => '[]']);
        $this->reportIds[] = $caseId;
        $incidentId = $this->insert('xf_usips_ncmec_incident', ['case_id' => $caseId, 'title' => 'Runtime evidence',
            'user_id' => 0, 'username' => 'System']);
        $this->insert('xf_usips_ncmec_incident_user', ['incident_id' => $incidentId, 'user_id' => $userId, 'username' => $name]);
        return ['case_id' => $caseId, 'incident_id' => $incidentId, 'user_id' => $userId];
    }

    protected function submitter(array $fixture): RuntimeSubmitter
    {
        return \XF::app()->service('USIPS\\NCMEC:Report\\Submitter',
            \XF::em()->find('USIPS\\NCMEC:CaseFile', $fixture['case_id']),
            \XF::em()->find('XF:User', $fixture['user_id']));
    }

    protected function additionalSubject(array $fixture): array
    {
        $userId = $this->subject();
        $incidentId = $this->insert('xf_usips_ncmec_incident', ['case_id' => $fixture['case_id'],
            'title' => 'Independent runtime subject', 'user_id' => 0, 'username' => 'System']);
        $this->insert('xf_usips_ncmec_incident_user', ['incident_id' => $incidentId,
            'user_id' => $userId, 'username' => 'NcmecFixture']);
        return ['case_id' => $fixture['case_id'], 'incident_id' => $incidentId, 'user_id' => $userId];
    }

    protected function singleReport(array $fixture): void
    {
        $personId = $this->insert('xf_usips_ncmec_person', ['first_name' => 'Runtime reported person']);
        \XF::db()->update('xf_usips_ncmec_case', ['reported_person_id' => $personId], 'case_id = ?', $fixture['case_id']);
        \XF::em()->clearEntityCache();
    }

    protected function evidence(array $fixture, bool $writeBytes = true): int
    {
        $bytes = 'NCMEC runtime fixture bytes';
        $fileKey = bin2hex(random_bytes(16));
        $dataId = $this->insert('xf_attachment_data', ['user_id' => $fixture['user_id'], 'filename' => 'evidence.txt',
            'file_hash' => md5($bytes), 'file_key' => $fileKey, 'file_size' => strlen($bytes), 'attach_count' => 0,
            'usips_ncmec_incident_count' => 1]);
        $this->associateEvidence($fixture, $dataId);
        $data = \XF::em()->find('XF:AttachmentData', $dataId);
        $this->files[] = $path = $data->getAbstractedDataPath();
        $this->files[] = $data->getAbstractedThumbnailPath();
        if ($writeBytes)
        {
            \XF::app()->fs()->put($path, $bytes);
        }
        return $dataId;
    }

    protected function associateEvidence(array $fixture, int $dataId): void
    {
        $this->insert('xf_usips_ncmec_incident_attachment_data', ['incident_id' => $fixture['incident_id'],
            'data_id' => $dataId, 'user_id' => $fixture['user_id'], 'username' => 'NcmecFixture']);
    }

    protected function evidencePath(int $dataId): string
    {
        $data = \XF::em()->find('XF:AttachmentData', $dataId);
        self::assertNotNull($data);
        return $data->getAbstractedDataPath();
    }

    protected function assertEvidenceRetained(array $fixture, int $dataId, string $path): void
    {
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_attachment_data WHERE data_id = ?', $dataId));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_attachment_data
            WHERE incident_id = ? AND data_id = ?', [$fixture['incident_id'], $dataId]));
        self::assertTrue(\XF::app()->fs()->has($path), 'The original evidence file must remain in local storage.');
        self::assertSame('NCMEC runtime fixture bytes', \XF::app()->fs()->read($path));
    }

    protected function assertAttachmentCleanupRejected(RuntimeSubmitter $submitter): void
    {
        $cursor = null;
        try
        {
            $submitter->deleteAttachments(1, $cursor);
            self::fail('Cleanup must reject a report without both a finished state and a verified file list.');
        }
        catch (\RuntimeException $e)
        {
            self::assertStringContainsString('requires a finished report', $e->getMessage());
        }
    }

    protected function associateContent(array $fixture, string $type, int $id): void
    {
        $this->insert('xf_usips_ncmec_incident_content', ['incident_id' => $fixture['incident_id'],
            'content_type' => $type, 'content_id' => $id, 'user_id' => $fixture['user_id'], 'username' => 'NcmecFixture']);
    }

    /** @return array{thread_id:int,post_id:int,reply_id:int} */
    protected function thread(array $fixture): array
    {
        $nodeId = $this->insert('xf_node', ['title' => 'NCMEC fixture forum', 'description' => '', 'node_type_id' => 'Forum']);
        $this->insert('xf_forum', ['node_id' => $nodeId, 'forum_type_id' => 'discussion', 'type_config' => '[]']);
        $threadId = $this->insert('xf_thread', ['node_id' => $nodeId, 'title' => 'NCMEC fixture thread',
            'user_id' => $fixture['user_id'], 'username' => 'NcmecFixture', 'post_date' => \XF::$time,
            'last_post_date' => \XF::$time, 'discussion_state' => 'visible', 'discussion_type' => 'discussion', 'reply_count' => 1]);
        $postId = $this->insert('xf_post', ['thread_id' => $threadId, 'user_id' => $fixture['user_id'],
            'username' => 'NcmecFixture', 'post_date' => \XF::$time, 'message' => 'Held first post', 'message_state' => 'visible', 'position' => 0]);
        $replyId = $this->insert('xf_post', ['thread_id' => $threadId, 'user_id' => 0, 'username' => 'UnrelatedGuest',
            'post_date' => \XF::$time, 'message' => 'Unrelated reply', 'message_state' => 'visible', 'position' => 1]);
        \XF::db()->update('xf_thread', ['first_post_id' => $postId, 'last_post_id' => $replyId], 'thread_id = ?', $threadId);
        return ['thread_id' => $threadId, 'post_id' => $postId, 'reply_id' => $replyId];
    }

    /** A text-only reply exercises parent preservation without attachment holds. */
    protected function conversation(array $fixture, int $recipientId): array
    {
        $conversationId = $this->insert('xf_conversation_master', ['title' => 'NCMEC text-only conversation',
            'user_id' => $fixture['user_id'], 'username' => 'NcmecFixture', 'start_date' => \XF::$time,
            'last_message_date' => \XF::$time, 'last_message_user_id' => $fixture['user_id'],
            'last_message_username' => 'NcmecFixture', 'recipient_count' => 2, 'reply_count' => 1]);
        $firstId = $this->insert('xf_conversation_message', ['conversation_id' => $conversationId,
            'message_date' => \XF::$time, 'user_id' => $fixture['user_id'], 'username' => 'NcmecFixture', 'message' => 'First text message']);
        $messageId = $this->insert('xf_conversation_message', ['conversation_id' => $conversationId,
            'message_date' => \XF::$time, 'user_id' => $fixture['user_id'], 'username' => 'NcmecFixture', 'message' => 'Text-only evidence reply']);
        \XF::db()->update('xf_conversation_master', ['first_message_id' => $firstId, 'last_message_id' => $messageId],
            'conversation_id = ?', $conversationId);
        foreach ([$fixture['user_id'], $recipientId] as $userId)
        {
            $this->insert('xf_conversation_recipient', ['conversation_id' => $conversationId,
                'user_id' => $userId, 'recipient_state' => 'active']);
            $this->insert('xf_conversation_user', ['conversation_id' => $conversationId,
                'owner_user_id' => $userId, 'last_message_id' => $messageId, 'last_message_date' => \XF::$time,
                'last_message_user_id' => $fixture['user_id'], 'last_message_username' => 'NcmecFixture']);
        }
        return ['conversation_id' => $conversationId, 'message_id' => $messageId];
    }

    protected function runJob(int $caseId, array $data = [], int $limit = 80, float $maxRunTime = 0.1): array
    {
        $states = [];
        $data['case_id'] = $caseId;
        for ($step = 0; $step < $limit; $step++)
        {
            // Reconstruct from persisted JobResult data each time, as the real
            // job runner does when a chunk resumes in a later request.
            $job = new FinalizeCase(\XF::app(), 0, $data);
            $result = $job->run($maxRunTime);
            $states[] = $job->getData();
            if ($result->result === JobResult::RESULT_COMPLETED)
            {
                return $states;
            }
            self::assertSame(JobResult::RESULT_RESUME, $result->result);
            $data = $result->data;
        }
        $errors = \XF::db()->fetchAllColumn('SELECT message FROM xf_error_log WHERE message LIKE ? ORDER BY error_id DESC LIMIT 5',
            '%Case%' . $caseId . '%');
        self::fail('FinalizeCase did not finish within a bounded number of real job chunks. Last job data: '
            . json_encode($data, JSON_THROW_ON_ERROR) . '; recent case errors: ' . json_encode($errors, JSON_THROW_ON_ERROR));
    }

    protected function receipt(int $dataId): array
    {
        return \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_report_file WHERE data_id = ?', $dataId);
    }

    protected function assertNoStagedFilesRemain(): void
    {
        self::assertNotEmpty($this->client->stagedPaths);
        foreach ($this->client->stagedPaths as $path)
        {
            self::assertFileDoesNotExist($path);
            self::assertFalse(str_starts_with($path, '/tmp/'), 'Temporary evidence must use the disk-backed test directory.');
        }
    }
}
