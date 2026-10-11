<?php

namespace USIPS\NCMEC\Service\Report;

use USIPS\NCMEC\Entity\CaseFile;
use USIPS\NCMEC\Entity\Report;
use USIPS\NCMEC\Entity\ReportFile;
use USIPS\NCMEC\Service\Api\Client;
use USIPS\NCMEC\SubmissionCleanup;
use USIPS\NCMEC\ContentExport;
use USIPS\NCMEC\RecoveryDisposition;
use XF\Entity\User;
use XF\Service\AbstractService;

class Submitter extends AbstractService
{
    /** @var CaseFile */
    protected $case;

    /** @var User */
    protected $subject;

    /** @var \XF\Mvc\Entity\AbstractCollection|array */
    protected $subjects;

    /** @var Client */
    protected $apiClient;

    /** @var Report|null */
    protected $report;

    public function __construct(\XF\App $app, CaseFile $case, $subjects)
    {
        parent::__construct($app);
        $this->case = $case;

        if ($subjects instanceof User)
        {
            $subjects = [$subjects];
        }
        elseif ($subjects instanceof \XF\Mvc\Entity\AbstractCollection)
        {
            $subjects = $subjects->toArray();
        }
        
        $this->subjects = $subjects;
        $this->subject = reset($subjects) ?: null;

        if (!$this->subject)
        {
            throw new \InvalidArgumentException("Submitter requires at least one subject user.");
        }
        
        // Ensure required relations are loaded
        $this->case->hydrateRelation('Reporter', $this->case->Reporter);
        $this->case->hydrateRelation('ReportedPerson', $this->case->ReportedPerson);

        foreach ($this->subjects as $subject)
        {
            $subject->hydrateRelation('Profile', $subject->Profile);
            $subject->hydrateRelation('ConnectedAccounts', $subject->ConnectedAccounts);
        }
        
        $options = $this->app->options()->usipsNcmecApi;
        $this->apiClient = $this->service('USIPS\NCMEC:Api\Client', 
            $options['username'] ?? '', 
            $options['password'] ?? '',
            !empty($options['environment']) ? $options['environment'] : 'test'
        );
    }

    public function banUser()
    {
        /** @var \XF\Repository\Banning $banRepo */
        $banRepo = $this->app->repository('XF:Banning');

        foreach ($this->subjects as $subject)
        {
            if (!$subject->is_banned)
            {
                $error = null;
                $banRepo->banUser($subject, 0, 'NCMEC Report', $error);
            }
        }
    }

    public function ensureReportOpened()
    {
        // 1. Ensure Report Entity Exists
        $this->report = $this->getOrCreateReport();
        $this->apiClient->setReportId($this->report->report_id);

        // 2. Open Report with NCMEC if not already opened
        if (!$this->report->ncmec_report_id)
        {
            $this->report->subject_user_ids = array_values(array_unique(array_map(
                static fn($subject) => (int)$subject->user_id, $this->subjects)));
            $this->report->save();
            $xml = $this->buildReportXml();
            $response = $this->apiClient->submitReport($xml);
            
            if ($response && (string)$response->responseCode === '0')
            {
                $this->report->ncmec_report_id = (int)$response->reportId;
                $this->report->save();
            }
            else
            {
                $error = $response ? (string)$response->responseDescription : 'Unknown error';
                throw new \Exception("Failed to submit report: " . $error);
            }
        }
        
        return $this->report;
    }

    /**
     * Upload a batch of attachments to NCMEC with the network I/O parallelized
     * across $lanes concurrent requests (uploads, then fileinfos). All DB /
     * entity work — ReportFile creation, dedup, fileId persistence, and the
     * receipt persistence — stays on this single process thread, so
     * there are no cross-request races.
     *
     * Upload and fileinfo receipts never authorize deleting our copy. NCMEC
     * expires unfinished reports, so evidence stays local until /finish succeeds
     * and its returned file list has been verified and persisted. The caller
     * must not finish the report while upload or fileinfo failures remain.
     *
     * @param \XF\Entity\AttachmentData[] $attachmentDataList
     * @param int $lanes
     * @return array map of data_id => ['ok' => bool, 'error' => string]
     */
    public function processAttachmentsBatch(array $attachmentDataList, int $lanes = 5): array
    {
        $this->report = $this->getOrCreateReport();
        $this->apiClient->setReportId($this->report->report_id);

        if (!$this->report->ncmec_report_id)
        {
            throw new \Exception("Report must be opened before processing attachments.");
        }

        $results = [];
        $toUpload = []; // data_id => ['ad'=>AttachmentData,'rf'=>ReportFile,'temp'=>path]
        $toDetail = []; // data_id => ['ad'=>AttachmentData,'rf'=>ReportFile] (uploaded, /fileinfo outstanding)
        $stagedPaths = [];

        try
        {
            // Phase A (serial DB): ensure a ReportFile row per attachment and work
            // out what each one still needs.
            foreach ($attachmentDataList as $attachmentData)
            {
                $dataId = $attachmentData->data_id;
                if (isset($results[$dataId]) || isset($toUpload[$dataId]) || isset($toDetail[$dataId]))
                {
                    continue; // same attachment listed twice
                }

                $reportFile = $this->prepareReportFileForAttachment($attachmentData);

                if ($reportFile->ncmec_file_id)
                {
                    if ($reportFile->file_details_submitted)
                    {
                        $results[$dataId] = ['ok' => true, 'error' => '', 'cleanup' => 'retained'];
                    }
                    else
                    {
                        // Uploaded earlier but /fileinfo never succeeded: resend it
                        // and keep our copy until the whole report is finished.
                        $toDetail[$dataId] = ['ad' => $attachmentData, 'rf' => $reportFile];
                    }
                    continue;
                }

                $sourceRow = ContentExport::readEntity($attachmentData);
                if (!$sourceRow)
                {
                    $results[$dataId] = ['ok' => false, 'error' => 'attachment source disappeared before staging'];
                    continue;
                }
                // Association listeners update preservation counters with direct
                // SQL, so a cached entity can lag the stored source before upload.
                // Stage from a fresh entity built from this current row, while the
                // second read below still detects changes during staging.
                $this->em()->detachEntity($attachmentData);
                $attachmentData = $this->em()->instantiateEntity('XF:AttachmentData', $sourceRow);
                $reportFile->original_file_name = $attachmentData->filename;
                $snapshot = ContentExport::fingerprint($sourceRow);
                $tempFile = $this->stageAttachmentToTemp($attachmentData);
                if ($tempFile === null)
                {
                    // Keep the original when storage or a partial/corrupt read
                    // prevents staging bytes matching the attachment metadata.
                    $error = 'file could not be staged with its recorded size and MD5 (' . $attachmentData->getAbstractedDataPath() . ')';
                    \XF::logError("NCMEC: evidence data_id {$dataId} for report #{$this->report->report_id}: {$error}");
                    $results[$dataId] = ['ok' => false, 'error' => $error];
                    continue;
                }
                // Track every complete stage before source re-reads or entity saves
                // can throw; $toUpload is populated only after those operations.
                $stagedPaths[] = $tempFile;

                $stagedRow = ContentExport::readEntity($attachmentData);
                if (!$stagedRow || !hash_equals($snapshot, ContentExport::fingerprint($stagedRow)))
                {
                    @unlink($tempFile);
                    $results[$dataId] = ['ok' => false, 'error' => 'attachment source changed while staging'];
                    continue;
                }
                $reportFile->attachment_snapshot = $snapshot;
                $reportFile->save();

                $toUpload[$dataId] = [
                    'ad' => $attachmentData,
                    'rf' => $reportFile,
                    'temp' => $tempFile,
                ];
            }

            // Phase B (parallel): upload the staged files.
            if ($toUpload)
            {
                $paths = [];
                $logContext = [];
                foreach ($toUpload as $dataId => $p)
                {
                    $paths[$dataId] = $p['temp'];
                    $logContext[$dataId] = $this->getReportFileLogContext($p['rf']);
                }
                $uploads = $this->apiClient->uploadFilesParallel($this->report->ncmec_report_id, $paths, $lanes, $logContext);

                // Phase C (serial DB): persist fileIds right away, so a crash
                // before /fileinfo never causes a duplicate upload.
                foreach ($toUpload as $dataId => $p)
                {
                    $u = $uploads[$dataId] ?? null;
                    if ($u && $u['ok'])
                    {
                        $p['rf']->ncmec_file_id = $u['fileId'];
                        $p['rf']->file_details_submitted = false;
                        $p['rf']->save();
                        $toDetail[$dataId] = ['ad' => $p['ad'], 'rf' => $p['rf']];
                    }
                    else
                    {
                        $err = $u ? ($u['description'] ?: ('HTTP ' . $u['code'] . ' ' . $u['error'])) : 'no response';
                        \XF::logError("NCMEC parallel upload failed for data_id {$dataId} (report #{$this->report->report_id}): {$err}");
                        $results[$dataId] = ['ok' => false, 'error' => 'upload: ' . $err];
                    }
                }
            }

            // Phase D (parallel): submit /fileinfo for everything uploaded,
            // whether in this batch or on an earlier run.
            if ($toDetail)
            {
                $fileInfoXml = [];
                $logContext = [];
                foreach ($toDetail as $dataId => $p)
                {
                    $fileInfoXml[$dataId] = $this->buildFileDetailsXml($p['rf'], 'Reported');
                    $logContext[$dataId] = $this->getReportFileLogContext($p['rf']);
                }
                $fileInfoResults = $this->apiClient->submitFileDetailsParallel($fileInfoXml, $lanes, $logContext);

                // Phase E (serial DB): persist the receipt and retain all local
                // evidence until the whole report is finished and verified.
                foreach ($toDetail as $dataId => $p)
                {
                    $i = $fileInfoResults[$dataId] ?? null;
                    if ($i && $i['ok'])
                    {
                        $p['rf']->file_details_submitted = true;
                        $p['rf']->save();
                        $results[$dataId] = ['ok' => true, 'error' => '', 'cleanup' => 'retained'];
                    }
                    else
                    {
                        $err = $i ? ($i['description'] ?: ('HTTP ' . $i['code'] . ' ' . $i['error'])) : 'no response';
                        \XF::logError("NCMEC parallel fileinfo failed for data_id {$dataId} (report #{$this->report->report_id}, fileId {$p['rf']->ncmec_file_id}): {$err}");
                        $results[$dataId] = ['ok' => false, 'error' => 'fileinfo: ' . $err];
                    }
                }
            }
        }
        finally
        {
            foreach ($stagedPaths as $path)
            {
                if (is_string($path) && file_exists($path))
                {
                    @unlink($path);
                }
            }
        }

        return $results;
    }

    protected function cleanupSentAttachment(\XF\Entity\AttachmentData $data): array
    {
        try
        {
            $cleanup = (new SubmissionCleanup($this->app, $this->report))->deleteAttachmentData($data);
        }
        catch (\Throwable $e)
        {
            // A successful remote receipt stays successful even when another
            // hold or a local cleanup error requires us to keep the original.
            \XF::logException($e, false, "NCMEC retained confirmed evidence data_id {$data->data_id}: ");
            $cleanup = 'retained';
        }
        return ['ok' => true, 'error' => '', 'cleanup' => $cleanup];
    }

    /**
     * Report data_ids that are linked to this subject's evidence but no longer
     * exist as attachment data. Returns them with whether they were confirmed
     * sent (a ReportFile for that data_id with /fileinfo done).
     *
     * @param int[] $dataIds
     * @return array data_id => bool (true = confirmed sent)
     */
    public function getMissingAttachmentSendState(array $dataIds): array
    {
        if (!$dataIds)
        {
            return [];
        }

        $report = $this->getExistingReport();
        $sent = [];
        if ($report)
        {
            $sent = $this->db()->fetchPairs("
                SELECT data_id, (file_details_submitted = 1 AND ncmec_file_id IS NOT NULL AND ncmec_file_id <> '')
                FROM xf_usips_ncmec_report_file
                WHERE report_id = ? AND data_id IN (" . $this->db()->quote($dataIds) . ")
                LOCK IN SHARE MODE
            ", $report->report_id);
        }

        $out = [];
        foreach ($dataIds as $dataId)
        {
            $out[$dataId] = !empty($sent[$dataId]);
        }
        return $out;
    }

    /**
     * Count absent or incomplete persisted send receipts. Shared evidence kept
     * locally for another hold is sent; missing originals without a receipt
     * remain unsent and must prevent completion.
     */
    public function countOutstandingEvidence(): int
    {
        $db = $this->db();
        $report = $this->getExistingReport();
        $sql = "
            SELECT iad.*
            FROM xf_usips_ncmec_incident_attachment_data AS iad
            INNER JOIN xf_usips_ncmec_incident AS i ON (iad.incident_id = i.incident_id)
            WHERE i.case_id = ?
                AND NOT EXISTS (
                    SELECT 1 FROM xf_usips_ncmec_report_file AS receipt
                    WHERE receipt.report_id = ? AND receipt.case_id = i.case_id
                        AND receipt.data_id = iad.data_id
                        AND receipt.ncmec_report_id = ?
                        AND receipt.ncmec_file_id IS NOT NULL AND receipt.ncmec_file_id <> ''
                        AND receipt.file_details_submitted = 1
                )
        ";
        $params = [$this->case->case_id, $report ? $report->report_id : 0, $report ? $report->ncmec_report_id : 0];

        // Mirrors FinalizeCase's file query: in single-report mode every file in
        // the case belongs to the one report; otherwise only this subject's files.
        if (!$this->case->reported_person_id)
        {
            $sql .= " AND iad.user_id = ?";
            $params[] = $this->subject->user_id;
        }

        $outstanding = $db->fetchAll($sql . ' LOCK IN SHARE MODE', $params);
        $dispositions = $report && $report->submitted_on
            ? RecoveryDisposition::records($this->app, (int)$report->report_id) : [];
        $unacknowledged = [];
        foreach ($outstanding as $association)
        {
            if (!RecoveryDisposition::attachmentMissing($this->app, $association, $dispositions))
            {
                $unacknowledged[(int)$association['data_id']] = true;
            }
        }
        return count($unacknowledged);
    }

    protected function getReportFileLogContext(ReportFile $reportFile): array
    {
        return [
            'file_id' => $reportFile->file_id,
            'data_id' => $reportFile->data_id,
            'original_file_name' => $reportFile->original_file_name,
        ];
    }

    public function countUnacknowledgedContent(): int
    {
        $report = $this->getExistingReport();
        if (!$report || !$report->submitted_on)
        {
            return 1;
        }
        $db = $this->db();
        $userIds = array_map(static fn($subject) => (int)$subject->user_id, $this->subjects);
        $scope = $db->fetchOne('SELECT subject_user_ids FROM xf_usips_ncmec_report WHERE report_id = ? LOCK IN SHARE MODE',
            $report->report_id);
        $scope = $scope === null ? null : json_decode($scope, true, 512, JSON_THROW_ON_ERROR);
        if ($scope !== null && (!is_array($scope) || !$scope))
        {
            return 1;
        }
        $unacknowledged = 0;
        $dispositions = RecoveryDisposition::records($this->app, (int)$report->report_id);
        if ($scope === null && $this->case->reported_person_id && $dispositions)
        {
            // Legacy reports keep their unknown scope for deletion guards. A
            // reviewed archived subject list still binds case bookkeeping.
            $scope = $dispositions[0]['subject_user_ids'];
        }
        if ($this->case->reported_person_id && $scope !== null)
        {
            $currentSubjects = $db->fetchAllColumn('SELECT DISTINCT held.user_id FROM xf_usips_ncmec_incident_user AS held
                INNER JOIN xf_usips_ncmec_incident AS incident ON incident.incident_id = held.incident_id
                WHERE incident.case_id = ? AND held.user_id > 0 LOCK IN SHARE MODE', $this->case->case_id);
            $unacknowledged += count(array_diff(array_map('intval', $currentSubjects), $scope));
        }
        $associations = $db->fetchAll('SELECT content.* FROM xf_usips_ncmec_incident_content AS content
            INNER JOIN xf_usips_ncmec_incident AS incident ON incident.incident_id = content.incident_id
            WHERE incident.case_id = ? AND content.user_id IN (' . $db->quote($userIds) . ') LOCK IN SHARE MODE',
            $this->case->case_id);
        foreach ($associations as $association)
        {
            if (($scope === null || in_array((int)$association['user_id'], $scope, true))
                && RecoveryDisposition::contentMissing($this->app, $association, $dispositions))
            {
                continue;
            }
            $filename = $association['content_type'] . 's.json';
            $receipt = $db->fetchOne('SELECT 1 FROM xf_usips_ncmec_report_file
                WHERE report_id = ? AND case_id = ? AND ncmec_report_id = ? AND supplemental_key = ?
                    AND ncmec_file_id IS NOT NULL AND ncmec_file_id <> \'\' AND file_details_submitted = 1
                LIMIT 1 LOCK IN SHARE MODE', [$report->report_id, $this->case->case_id, $report->ncmec_report_id, $filename]);
            if (($scope !== null && !in_array((int)$association['user_id'], $scope, true)) || !$receipt
                || !$this->app->fs()->has('internal-data://ncmec/report_' . $report->report_id . '/' . $filename)
                || !ContentExport::containsAssociation($this->app, (int)$report->report_id, $association))
            {
                $unacknowledged++;
            }
        }
        return $unacknowledged;
    }

    /**
     * Ensure a ReportFile row exists for this attachment on the current report,
     * populating IP + source URL. Returns the (possibly pre-existing)
     * ReportFile.
     *
     * Rows are keyed by (report_id, data_id), never by filename: two evidence
     * files can share a name (e.g. "image.png"). Rows from before 1.3.1 have a
     * NULL data_id and never match here.
     */
    protected function prepareReportFileForAttachment(\XF\Entity\AttachmentData $attachmentData): ReportFile
    {
        /** @var ReportFile|null $reportFile */
        $reportFile = $this->finder('USIPS\NCMEC:ReportFile')
            ->where('report_id', $this->report->report_id)
            ->where('data_id', $attachmentData->data_id)
            ->fetchOne();

        if ($reportFile)
        {
            return $reportFile;
        }

        $reportFile = $this->em()->create('USIPS\NCMEC:ReportFile');
        $reportFile->report_id = $this->report->report_id;
        $reportFile->case_id = $this->case->case_id;
        $reportFile->ncmec_report_id = $this->report->ncmec_report_id;
        $reportFile->data_id = $attachmentData->data_id;
        $reportFile->original_file_name = $attachmentData->filename;

        $attachment = $this->finder('XF:Attachment')
            ->where('data_id', $attachmentData->data_id)
            ->fetchOne();

        if ($attachment)
        {
            $ip = $this->findIpForContent($attachment->content_type, $attachment->content_id);
            if ($ip)
            {
                $reportFile->ip_capture_event = $ip;
            }

            if ($attachment->Container && method_exists($attachment->Container, 'getContentUrl'))
            {
                $reportFile->location_of_file = $attachment->Container->getContentUrl(true);
            }
        }

        $reportFile->save();
        return $reportFile;
    }

    /**
     * Stage only a complete copy matching XF's recorded byte count and MD5.
     * No receipt may acknowledge a truncated or corrupt storage read.
     */
    protected function stageAttachmentToTemp(\XF\Entity\AttachmentData $attachmentData): ?string
    {
        $filePath = $attachmentData->getAbstractedDataPath();
        $expectedSize = (int)$attachmentData->file_size;
        $expectedHash = strtolower((string)$attachmentData->file_hash);
        if ($expectedSize < 0 || !preg_match('/^[a-f0-9]{32}$/D', $expectedHash))
        {
            return null;
        }

        $tempFile = null;
        $source = null;
        $destination = null;
        $verified = false;
        try
        {
            $tempFile = \XF\Util\File::getTempFile();
            if (!is_string($tempFile) || $tempFile === '')
            {
                return null;
            }

            try
            {
                $source = $this->app->fs()->readStream($filePath);
            }
            catch (\Throwable $e)
            {
                // A legacy plain path can still be read directly below.
            }
            if (!is_resource($source) && strpos($filePath, '://') === false)
            {
                $source = @fopen($filePath, 'rb');
            }
            if (!is_resource($source))
            {
                return null;
            }

            $destination = @fopen($tempFile, 'wb');
            if (!is_resource($destination))
            {
                return null;
            }
            $copied = 0;
            while (!feof($source))
            {
                $chunk = @fread($source, 1048576);
                if ($chunk === false || ($chunk === '' && !feof($source)))
                {
                    return null;
                }
                $length = strlen($chunk);
                $copied += $length;
                if ($copied > $expectedSize)
                {
                    return null;
                }
                $offset = 0;
                while ($offset < $length)
                {
                    $written = $this->writeAttachmentStageChunk($destination, substr($chunk, $offset));
                    if ($written === false || $written <= 0 || $written > $length - $offset)
                    {
                        return null;
                    }
                    $offset += $written;
                }
            }

            // Closing flushes buffered writes before inspecting the actual file.
            $closed = @fclose($destination);
            $destination = null;
            if (!$closed || $copied !== $expectedSize)
            {
                return null;
            }
            clearstatcache(true, $tempFile);
            $stagedHash = @md5_file($tempFile);
            if (@filesize($tempFile) !== $expectedSize || !is_string($stagedHash)
                || !hash_equals($expectedHash, $stagedHash))
            {
                return null;
            }
            $verified = true;
            return $tempFile;
        }
        catch (\Throwable $e)
        {
            return null;
        }
        finally
        {
            if (is_resource($source))
            {
                @fclose($source);
            }
            if (is_resource($destination))
            {
                @fclose($destination);
            }
            if (!$verified && is_string($tempFile) && $tempFile !== '')
            {
                @unlink($tempFile);
            }
        }
    }

    /** @return int|false */
    protected function writeAttachmentStageChunk($destination, string $chunk)
    {
        return @fwrite($destination, $chunk);
    }

    /**
     * Single-attachment version of processAttachmentsBatch(). Throws if the file
     * was not fully sent.
     */
    public function processAttachment(\XF\Entity\AttachmentData $attachmentData)
    {
        $results = $this->processAttachmentsBatch([$attachmentData], 1);
        $result = $results[$attachmentData->data_id] ?? null;

        if (!$result || !$result['ok'])
        {
            throw new \Exception("NCMEC upload failed for data_id {$attachmentData->data_id}: " . ($result['error'] ?? 'no result'));
        }
    }

    public function exportData()
    {
        $this->ensureReportOpened();
        $reportId = $this->report->report_id;

        // 1. Export User Data (Users, IPs, Changelogs)
        $this->exportUserData($reportId);

        // 2. Export Content (Posts, Threads, etc)
        $this->exportAllContent($reportId);
    }

    public function exportUserData(?int $reportId = null)
    {
        if ($reportId === null)
        {
            $this->ensureReportOpened();
            $reportId = $this->report->report_id;
        }

        $users = [];
        foreach ($this->subjects as $subject)
        {
            // User Data
            $userData = $subject->toArray();
            if ($subject->Profile)
            {
                $userData['Profile'] = $subject->Profile->toArray();
            }
            if ($subject->Option)
            {
                $userData['Option'] = $subject->Option->toArray();
            }
            if ($subject->Privacy)
            {
                $userData['Privacy'] = $subject->Privacy->toArray();
            }
            $users[] = $userData;
        }
        $this->saveAndUploadJson($reportId, 'users.json', $users);

        // Export IPs and Changelogs via streaming
        $userIds = [];
        foreach ($this->subjects as $subject)
        {
            $userIds[] = $subject->user_id;
        }

        $this->exportStreamedData($reportId, 'ips.json', 'XF:Ip', [
            'user_id' => $userIds
        ], 'log_date');

        // Changelogs need slightly different handling because content_id is the user_id
        // and content_type is fixed.
        // We can pass array for content_id
        $this->exportStreamedData($reportId, 'changelogs.json', 'XF:ChangeLog', [
            'content_type' => 'user',
            'content_id' => $userIds
        ], 'edit_date');
    }

    protected function exportStreamedData(int $reportId, string $filename, string $finderName, array $conditions, string $orderField)
    {
        $tempFile = \XF\Util\File::getTempFile();
        $handle = fopen($tempFile, 'w');
        fwrite($handle, "[\n");
        
        $first = true;
        $page = 1;
        $perPage = 1000;

        while (true)
        {
            $finder = $this->finder($finderName);
            foreach ($conditions as $field => $value)
            {
                $finder->where($field, $value);
            }
            $finder->order($orderField, 'DESC')
                   ->limitByPage($page, $perPage);
            
            $results = $finder->fetch();

            if (!$results->count())
            {
                break;
            }

            foreach ($results as $result)
            {
                if (!$first)
                {
                    fwrite($handle, ",\n");
                }
                
                $data = $result->toArray();
                
                // Special handling for IPs to make them readable
                if ($result instanceof \XF\Entity\Ip)
                {
                    $data['ip_address'] = \XF\Util\Ip::binaryToString($result->ip);
                }

                fwrite($handle, json_encode($data, JSON_PRETTY_PRINT));
                $first = false;
            }
            
            $this->app->em()->clearEntityCache();
            $page++;
        }
        
        fwrite($handle, "\n]");
        fclose($handle);

        // Save to internal storage
        $fs = \XF::app()->fs();
        $abstractPath = "internal-data://ncmec/report_{$reportId}/{$filename}";
        
        $readHandle = fopen($tempFile, 'r');
        $fs->putStream($abstractPath, $readHandle);
        if (is_resource($readHandle)) fclose($readHandle);

        // Upload to NCMEC
        try
        {
            $this->uploadSupplementalFile($tempFile, $filename);
        }
        finally
        {
            @unlink($tempFile);
        }
    }

    public function getContentTypesToExport()
    {
        $userIds = [];
        foreach ($this->subjects as $subject)
        {
            $userIds[] = $subject->user_id;
        }

        $db = $this->app->db();
        return $db->fetchAllColumn("
            SELECT DISTINCT content_type 
            FROM xf_usips_ncmec_incident_content AS ic
            INNER JOIN xf_usips_ncmec_incident AS i ON (ic.incident_id = i.incident_id)
            WHERE i.case_id = ? AND ic.user_id IN (" . $db->quote($userIds) . ")
        ", [$this->case->case_id]);
    }

    public function exportContentType(string $type, ?int $reportId = null, bool $missingOnly = false)
    {
        if (!preg_match('/^[a-z0-9_]+$/D', $type))
        {
            throw new \RuntimeException('Unsupported NCMEC content export type.');
        }
        if ($reportId === null)
        {
            $this->ensureReportOpened();
            $reportId = $this->report->report_id;
        }
        else
        {
            $this->report = $this->getExistingReport();
            if (!$this->report || (int)$this->report->report_id !== $reportId)
            {
                throw new \RuntimeException('NCMEC content export requires the current report.');
            }
        }
        $userIds = array_map(static fn($subject) => (int)$subject->user_id, $this->subjects);
        $exportName = $type . 's' . ($missingOnly ? '.missing' : '');
        $filename = $exportName . '.json';
        $abstractPath = "internal-data://ncmec/report_{$reportId}/{$filename}";
        $fs = $this->app->fs();
        $receipt = $this->db()->fetchRow('SELECT ncmec_file_id, file_details_submitted
            FROM xf_usips_ncmec_report_file WHERE report_id = ? AND supplemental_key = ?
            LIMIT 1 LOCK IN SHARE MODE', [$reportId, $filename]);
        $tempFile = \XF\Util\File::getTempFile();
        $manifestFile = null;
        $handle = null;
        $manifest = null;
        try
        {
            if ($receipt && $receipt['ncmec_file_id'])
            {
                // Upload receipt and archive refer to one immutable snapshot.
                // A retry may resend fileinfo, but must never replace its local
                // snapshot with later evidence that was never remotely uploaded.
                if (!$fs->has($abstractPath))
                {
                    throw new \RuntimeException('The original NCMEC content export is unavailable; retaining its evidence.');
                }
                if ($receipt['file_details_submitted'])
                {
                    if (!$missingOnly && !$this->report->submitted_on)
                    {
                        $this->exportContentType($type, $reportId, true);
                    }
                    return;
                }
                $source = $fs->readStream($abstractPath);
                $target = fopen($tempFile, 'w');
                try
                {
                    if (!is_resource($source) || !is_resource($target) || stream_copy_to_stream($source, $target) === false)
                    {
                        throw new \RuntimeException('Could not stage the original NCMEC content export.');
                    }
                }
                finally
                {
                    if (is_resource($source)) fclose($source);
                    if (is_resource($target)) fclose($target);
                }
                $this->uploadSupplementalFile($tempFile, $filename);
                if (!$missingOnly && !$this->report->submitted_on)
                {
                    $this->exportContentType($type, $reportId, true);
                }
                return;
            }
            if ($this->report->submitted_on)
            {
                throw new \RuntimeException('The NCMEC report is already finished; omitted source metadata requires a separate report.');
            }

            $manifestFile = \XF\Util\File::getTempFile();
            $handle = fopen($tempFile, 'w');
            $manifest = fopen($manifestFile, 'w');
            fwrite($handle, "[\n");
            $first = true;
            $page = 1;
            while (true)
            {
                $incidentContents = $this->finder('USIPS\\NCMEC:IncidentContent')
                    ->where('user_id', $userIds)->where('content_type', $type)
                    ->with('Incident', true)->where('Incident.case_id', $this->case->case_id)
                    ->limitByPage($page, 1000)->fetch();
                if (!$incidentContents->count())
                {
                    break;
                }
                foreach ($incidentContents as $content)
                {
                    $association = $this->db()->fetchRow('SELECT content.*
                        FROM xf_usips_ncmec_incident_content AS content
                        INNER JOIN xf_usips_ncmec_incident AS incident ON incident.incident_id = content.incident_id
                        WHERE content.incident_id = ? AND content.content_type = ? AND content.content_id = ?
                            AND content.user_id IN (' . $this->db()->quote($userIds) . ') AND incident.case_id = ?
                        LOCK IN SHARE MODE', [$content->incident_id, $type, $content->content_id, $this->case->case_id]);
                    if (!$association)
                    {
                        continue;
                    }
                    $entity = $content->getContent();
                    $row = $entity ? ContentExport::readEntity($entity) : null;
                    if ($missingOnly && ($row || ContentExport::containsAssociation($this->app, $reportId, $association)))
                    {
                        continue;
                    }
                    if (!$row && !ContentExport::sourceMissing($this->app, $association))
                    {
                        throw new \RuntimeException('NCMEC source could not be exported, but its absence was not confirmed.');
                    }
                    if (!$first) fwrite($handle, ",\n");
                    $payload = $row ? ContentExport::payload($entity, $row) : [
                        '_ncmec_export' => [
                            'source_status' => 'missing',
                            'content_exported' => false,
                            'incident_id' => (int)$association['incident_id'],
                            'content_type' => $type,
                            'content_id' => (int)$association['content_id'],
                            'user_id' => (int)$association['user_id'],
                            'username' => $association['username'],
                            'recorded_at' => \XF::$time,
                        ],
                    ];
                    fwrite($handle, json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
                    $first = false;
                    fwrite($manifest, json_encode([
                        'incident_id' => (int)$association['incident_id'], 'content_type' => $type,
                        'content_id' => (int)$association['content_id'], 'user_id' => (int)$association['user_id'],
                        'source_status' => $row ? 'exported' : 'missing',
                        'snapshot' => $row ? ContentExport::fingerprint($row) : null,
                        'association_snapshot' => ContentExport::fingerprint($association),
                    ], JSON_THROW_ON_ERROR) . "\n");
                }
                $this->app->em()->clearEntityCache();
                $page++;
            }
            fwrite($handle, "\n]");
            fclose($handle);
            $handle = null;
            fclose($manifest);
            $manifest = null;
            if ($missingOnly && $first)
            {
                return;
            }
            foreach ([$abstractPath => $tempFile, "internal-data://ncmec/report_{$reportId}/{$exportName}.manifest.jsonl" => $manifestFile] as $path => $localFile)
            {
                $stream = fopen($localFile, 'r');
                try
                {
                    if ($fs->putStream($path, $stream) === false)
                    {
                        throw new \RuntimeException('Could not preserve the NCMEC content export.');
                    }
                }
                finally
                {
                    if (is_resource($stream)) fclose($stream);
                }
            }
            $this->uploadSupplementalFile($tempFile, $filename);
        }
        finally
        {
            if (is_resource($handle)) fclose($handle);
            if (is_resource($manifest)) fclose($manifest);
            @unlink($tempFile);
            if ($manifestFile) @unlink($manifestFile);
        }
    }

    protected function exportAllContent(int $reportId)
    {
        $contentTypes = $this->getContentTypesToExport();
        foreach ($contentTypes as $type)
        {
            $this->exportContentType($type, $reportId);
        }
    }

    protected function saveAndUploadJson(int $reportId, string $filename, array $data)
    {
        if (empty($data))
        {
            return;
        }

        $json = json_encode($data, JSON_PRETTY_PRINT);
        
        // Save to internal storage
        $fs = \XF::app()->fs();
        $abstractPath = "internal-data://ncmec/report_{$reportId}/{$filename}";
        $fs->put($abstractPath, $json);

        // Create temp file for NCMEC upload
        $tempFile = \XF\Util\File::getTempFile();
        file_put_contents($tempFile, $json);

        try
        {
            $this->uploadSupplementalFile($tempFile, $filename);
        }
        finally
        {
            @unlink($tempFile);
        }
    }

    public function deleteAttachments($maxRunTime = null, ?int &$cursor = null): bool
    {
        $startTime = microtime(true);
        $this->report = $this->getExistingReport();
        if (!$this->report || !$this->report->submitted_on || !$this->report->files_verified)
        {
            throw new \RuntimeException('NCMEC attachment cleanup requires a finished report with a verified file list.');
        }
        $cursor = $cursor ?? 0;
        $userIds = array_map(static fn($subject) => (int)$subject->user_id, $this->subjects);
        $db = $this->db();
        while (true)
        {
            $dataIds = $db->fetchAllColumn('SELECT DISTINCT data.data_id
                FROM xf_usips_ncmec_incident_attachment_data AS data
                INNER JOIN xf_usips_ncmec_incident AS incident ON incident.incident_id = data.incident_id
                WHERE incident.case_id = ? AND data.user_id IN (' . $db->quote($userIds) . ')
                    AND data.data_id > ? ORDER BY data.data_id LIMIT 100 LOCK IN SHARE MODE',
                [$this->case->case_id, $cursor]);
            if (!$dataIds)
            {
                return true;
            }
            foreach ($dataIds as $dataId)
            {
                $cursor = (int)$dataId;
                $data = $this->em()->find('XF:AttachmentData', $cursor);
                if ($data)
                {
                    $this->cleanupSentAttachment($data);
                }
                if ($maxRunTime && microtime(true) - $startTime >= $maxRunTime)
                {
                    return false;
                }
            }
            $this->app->em()->clearEntityCache();
        }
    }

    public function deleteContent($maxRunTime = null, ?array &$cursor = null)
    {
        $startTime = microtime(true);
        $this->report = $this->getExistingReport();
        if (!$this->report || !$this->report->ncmec_report_id || !$this->report->submitted_on || !$this->report->files_verified)
        {
            throw new \RuntimeException('NCMEC content cleanup requires a finished report with a verified file list.');
        }
        $cursor = $cursor ?: [0, '', 0];
        $userIds = array_map(static fn($subject) => (int)$subject->user_id, $this->subjects);
        $db = $this->db();
        $cleanup = new SubmissionCleanup($this->app, $this->report);

        while (true)
        {
            // Retained associations remain useful audit links. A keyset cursor
            // makes each one a completed cleanup decision, rather than fetching
            // the first held batch forever or destroying those links to advance.
            $rows = $db->fetchAll('SELECT content.incident_id, content.content_type, content.content_id
                FROM xf_usips_ncmec_incident_content AS content
                INNER JOIN xf_usips_ncmec_incident AS incident ON incident.incident_id = content.incident_id
                WHERE incident.case_id = ? AND content.user_id IN (' . $db->quote($userIds) . ')
                    AND (content.incident_id, content.content_type, content.content_id) > (?, ?, ?)
                ORDER BY content.incident_id, content.content_type, content.content_id
                LIMIT 100 LOCK IN SHARE MODE', [$this->case->case_id, ...$cursor]);
            if (!$rows)
            {
                return true;
            }
            foreach ($rows as $row)
            {
                $cursor = [(int)$row['incident_id'], $row['content_type'], (int)$row['content_id']];
                try
                {
                    $content = $this->em()->find('USIPS\\NCMEC:IncidentContent', $cursor);
                    if ($content)
                    {
                        $cleanup->deleteContent($content);
                    }
                }
                catch (\Throwable $e)
                {
                    \XF::logException($e, false, "NCMEC retained incident {$row['incident_id']} {$row['content_type']} #{$row['content_id']}: ");
                }
                if ($maxRunTime && microtime(true) - $startTime >= $maxRunTime)
                {
                    return false;
                }
            }
            $this->app->em()->clearEntityCache();
        }
    }

    protected function uploadSupplementalFile(string $filePath, string $filename)
    {
        // Supplemental exports are keyed by name in their own column, so they
        // can never collide with an attachment that has the same filename.
        $reportFile = $this->finder('USIPS\NCMEC:ReportFile')
            ->where('report_id', $this->report->report_id)
            ->where('supplemental_key', $filename)
            ->fetchOne();

        if (!$reportFile)
        {
            $reportFile = $this->em()->create('USIPS\NCMEC:ReportFile');
            $reportFile->report_id = $this->report->report_id;
            $reportFile->case_id = $this->case->case_id;
            $reportFile->ncmec_report_id = $this->report->ncmec_report_id;
            $reportFile->supplemental_key = $filename;
            $reportFile->original_file_name = $filename;
            $reportFile->save();
        }

        if (!$reportFile->ncmec_file_id)
        {
            $response = $this->apiClient->uploadFile($this->report->ncmec_report_id, $filePath);

            if ($response && (string)$response->responseCode === '0')
            {
                $reportFile->ncmec_file_id = (string)$response->fileId;
                $reportFile->file_details_submitted = false;
                $reportFile->save();
            }
            else
            {
                $error = $response ? (string)$response->responseDescription : 'Unknown upload error';
                \XF::logError("NCMEC Supplemental Upload Failed for {$filename}: $error");
                throw new \RuntimeException("NCMEC supplemental upload failed for {$filename}: {$error}");
            }
        }

        if (!$reportFile->file_details_submitted)
        {
            $detailsXml = $this->buildFileDetailsXml($reportFile, 'Supplemental Reported');
            try
            {
                $response = $this->apiClient->submitFileDetails($detailsXml);
            }
            catch (\Exception $e)
            {
                // Transport errors are already in the API log; treat them like
                // an error response (logged, not fatal, retried on re-run).
                $response = null;
            }

            if ($response && (string)$response->responseCode === '0')
            {
                $reportFile->file_details_submitted = true;
                $reportFile->save();
            }
            else
            {
                $error = $response ? (string)$response->responseDescription : 'Unknown fileinfo error';
                \XF::logError("NCMEC Supplemental fileinfo Failed for {$filename} (fileId {$reportFile->ncmec_file_id}): $error");
                throw new \RuntimeException("NCMEC supplemental fileinfo failed for {$filename}: {$error}");
            }
        }
    }

    public function finishReport()
    {
        $this->report = $this->getOrCreateReport();
        $this->apiClient->setReportId($this->report->report_id);

        // 4. Finish Report
        if (!$this->report->submitted_on && $this->report->ncmec_report_id)
        {
            if ($this->countOutstandingEvidence() || $this->db()->fetchOne('SELECT 1 FROM xf_usips_ncmec_report_file
                WHERE report_id = ? AND (ncmec_file_id IS NULL OR ncmec_file_id = \'\' OR file_details_submitted <> 1)
                LIMIT 1 LOCK IN SHARE MODE', $this->report->report_id))
            {
                throw new \RuntimeException('NCMEC report cannot finish while file receipts remain unconfirmed.');
            }
            $response = $this->apiClient->finishReport($this->report->ncmec_report_id);
            
            if ($response && (string)$response->responseCode === '0')
            {
                // A successful /finish is irreversible remote state. Persist it
                // before auditing the returned file list, so an audit exception
                // never causes a later run to try to finish the report again.
                $this->report->submitted_on = \XF::$time;
                $this->report->files_verified = false;
                $this->report->save();
                try
                {
                    $this->verifySubmittedFiles($response);
                    $this->report->files_verified = true;
                    $this->report->save();
                }
                catch (\Throwable $e)
                {
                    \XF::logException($e, false, "NCMEC Report #{$this->report->report_id} finished remotely; local evidence retained because its file list could not be verified. Review the successful finish response in the API log before resolving the case: ");
                }
            }
            else
            {
                throw new \RuntimeException('Failed to finish report: ' . ($response ? (string)$response->responseDescription : 'No response from NCMEC'));
            }
        }
    }

    protected function verifySubmittedFiles(\SimpleXMLElement $xml)
    {
        $submittedFileIds = [];
        if (isset($xml->files) && isset($xml->files->fileId))
        {
            foreach ($xml->files->fileId as $fileId)
            {
                $submittedFileIds[] = (string)$fileId;
            }
        }
        
        // Get local files
        $reportFiles = $this->finder('USIPS\NCMEC:ReportFile')
            ->where('report_id', $this->report->report_id)
            ->where('ncmec_file_id', '!=', '')
            ->fetch();
            
        $localFileIds = [];
        foreach ($reportFiles as $rf)
        {
            $localFileIds[] = (string)$rf->ncmec_file_id;
        }
        
        // Check for missing files
        $missing = array_diff($localFileIds, $submittedFileIds);
        if (!empty($missing))
        {
            \XF::logError("NCMEC Report #{$this->report->report_id} finished but NCMEC response is missing file IDs: " . implode(', ', $missing));
            throw new \RuntimeException('NCMEC finish response did not confirm every uploaded file.');
        }
        
        // Check for extra files (unexpected)
        $extra = array_diff($submittedFileIds, $localFileIds);
        if (!empty($extra))
        {
             \XF::logError("NCMEC Report #{$this->report->report_id} finished but NCMEC response contains unexpected file IDs: " . implode(', ', $extra));
             throw new \RuntimeException('NCMEC finish response contained files absent from the local receipts.');
        }
    }

    /**
     * The Report row for this submitter's subject(s), without creating one.
     */
    public function getExistingReport(): ?Report
    {
        $finder = $this->finder('USIPS\NCMEC:Report')
            ->where('case_id', $this->case->case_id)
            ->where('superseded_by_report_id', null);

        // If we have a reported person ID, we are doing a single report for the case
        // Otherwise, we are doing a report for the specific subject
        if (!$this->case->reported_person_id)
        {
            $finder->where('subject_user_id', $this->subject->user_id);
        }

        return $finder->fetchOne();
    }

    protected function getOrCreateReport(): Report
    {
        $report = $this->getExistingReport();

        if (!$report)
        {
            $report = $this->em()->create('USIPS\NCMEC:Report');
            $report->case_id = $this->case->case_id;
            $report->user_id = \XF::visitor()->user_id;
            // Guest visitor when run from the CLI (resume-case): username is required.
            $report->username = \XF::visitor()->username ?: 'System';
            $report->subject_user_id = $this->subject->user_id;
            $report->subject_username = $this->subject->username;
            $report->subject_user_ids = array_values(array_unique(array_map(
                static fn($subject) => (int)$subject->user_id, $this->subjects)));
            $report->save();
        }

        return $report;
    }

    protected function findIpForContent($contentType, $contentId)
    {
        $ipLog = $this->finder('XF:Ip')
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->order('log_date', 'DESC')
            ->fetchOne();
        
        return $ipLog ? $ipLog->ip : null;
    }

    /**
     * Generate the XML for preview purposes
     * 
     * @return string
     */
    public function getPreviewXml(): string
    {
        return $this->buildReportXml();
    }

    protected function buildReportXml(): string
    {
        $incidentType = Client::INCIDENT_TYPE_VALUES[$this->case->incident_type] ?? $this->case->incident_type;
        
        // Validate incident type is not empty
        if (empty($incidentType))
        {
            throw new \Exception("Case incident_type is required but was empty. Case ID: {$this->case->case_id}");
        }
        
        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><report xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="https://report.cybertip.org/ispws/xsd"></report>');
        
        // ===== INCIDENT SUMMARY (required, first) =====
        $this->buildIncidentSummary($xml);

        // ===== INTERNET DETAILS (optional, after incidentSummary, before reporter per XSD) =====
        $this->buildInternetDetails($xml);

        // ===== REPORTER (required) =====
        $this->buildReporter($xml);

        // ===== PERSON OR USER REPORTED (optional, after reporter) =====
        $this->buildPersonOrUserReported($xml);

        // ===== ADDITIONAL INFO (optional, last) =====
        if (!empty($this->case->additional_info))
        {
            $xml->addChild('additionalInfo', htmlspecialchars($this->case->additional_info));
        }

        $xmlString = $xml->asXML();
        
        // Validate XML against XSD if available
        $this->validateXml($xmlString);
        
        return $xmlString;
    }
    
    /**
     * Build incidentSummary section
     */
    protected function buildIncidentSummary(\SimpleXMLElement $xml): void
    {
        $incidentType = Client::INCIDENT_TYPE_VALUES[$this->case->incident_type] ?? $this->case->incident_type;
        
        $summary = $xml->addChild('incidentSummary');
        $summary->addChild('incidentType', htmlspecialchars($incidentType));
        
        // Optional: platform
        $options = $this->app->options();
        if (!empty($options->boardTitle))
        {
            $summary->addChild('platform', htmlspecialchars($options->boardTitle));
        }

        // Report annotations (optional)
        if ($this->case->report_annotations && !empty($this->case->report_annotations))
        {
            $annotations = $summary->addChild('reportAnnotations');
            foreach ($this->case->report_annotations as $annotation)
            {
                $apiValue = Client::REPORT_ANNOTATION_VALUES[$annotation] ?? $annotation;
                $annotations->addChild($apiValue);
            }
        }

        // Incident date/time (required)
        $summary->addChild('incidentDateTime', gmdate('c', $this->case->created_date));
        
        // Optional description
        if (!empty($this->case->incident_date_time_desc))
        {
            $summary->addChild('incidentDateTimeDescription', htmlspecialchars($this->case->incident_date_time_desc));
        }
    }
    
    /**
     * Build internetDetails section with all incident-related URLs
     */
    protected function buildInternetDetails(\SimpleXMLElement $xml): void
    {
        // Collect all web page incidents from case incidents
        $incidents = $this->finder('USIPS\NCMEC:Incident')
            ->where('case_id', $this->case->case_id)
            ->fetch();

        if (!$incidents->count())
        {
            return;
        }

        $incidentIds = $incidents->keys();
        $processedUrls = [];

        // --- Content Items ---
        $contentItems = $this->finder('USIPS\NCMEC:IncidentContent')
            ->where('incident_id', $incidentIds)
            ->fetch();

        // Optimization: Pre-load content entities to avoid N+1
        $idsByType = [];
        foreach ($contentItems as $item)
        {
            $idsByType[$item->content_type][] = $item->content_id;
        }

        $loadedContent = [];

        // Handle Posts specifically with Thread eager loading
        if (isset($idsByType['post']))
        {
            $posts = $this->finder('XF:Post')
                ->where('post_id', $idsByType['post'])
                ->with('Thread')
                ->fetch();
            foreach ($posts as $post)
            {
                $loadedContent['post'][$post->post_id] = $post;
            }
            unset($idsByType['post']);
        }

        // Handle other types generically
        foreach ($idsByType as $type => $ids)
        {
            $entityName = $this->app->getContentTypeField($type, 'entity');
            if ($entityName)
            {
                $entities = $this->finder($entityName)
                    ->where($this->em()->getEntityStructure($entityName)->primaryKey, $ids)
                    ->fetch();
                foreach ($entities as $id => $entity)
                {
                    $loadedContent[$type][$id] = $entity;
                }
            }
        }

        foreach ($contentItems as $contentItem)
        {
            $entity = $loadedContent[$contentItem->content_type][$contentItem->content_id] ?? null;

            // Fallback if not bulk loaded
            if (!$entity)
            {
                $entity = $contentItem->getContent();
            }

            if ($entity && method_exists($entity, 'getContentUrl'))
            {
                $url = null;
                if ($entity instanceof \XF\Entity\Post && $entity->Thread)
                {
                    $url = $this->app->router('public')->buildLink('canonical:threads/post', $entity->Thread, ['post_id' => $entity->post_id]);
                }
                else
                {
                    $url = $entity->getContentUrl(true);
                }

                if ($url && !isset($processedUrls[$url]))
                {
                    $internetDetails = $xml->addChild('internetDetails');
                    $webPage = $internetDetails->addChild('webPageIncident');
                    $webPage->addChild('url', htmlspecialchars($url));
                    $processedUrls[$url] = true;

                    // Note: uploadDateTime is not allowed in webPageIncident per XSD
                }
            }
        }

        // --- User Items ---
        $userItems = $this->finder('USIPS\NCMEC:IncidentUser')
            ->where('incident_id', $incidentIds)
            ->with('User', true)
            ->fetch();

        foreach ($userItems as $userItem)
        {
            if ($userItem->User)
            {
                $router = $this->app->router('public');
                $profileUrl = $router->buildLink('canonical:members', $userItem->User);

                if ($profileUrl && !isset($processedUrls[$profileUrl]))
                {
                    $internetDetails = $xml->addChild('internetDetails');
                    $webPage = $internetDetails->addChild('webPageIncident');
                    $webPage->addChild('url', htmlspecialchars($profileUrl));
                    $processedUrls[$profileUrl] = true;
                }
            }
        }
    }
    
    /**
     * Build reporter section
     */
    protected function buildReporter(\SimpleXMLElement $xml): void
    {
        $reporter = $xml->addChild('reporter');
        
        // Reporting person (required)
        $reportingPerson = $reporter->addChild('reportingPerson');
        
        $options = $this->app->options();
        $reporterPersonId = $options->usipsNcmecReporterContactPerson ?? 0;
        $reporterPerson = $reporterPersonId ? $this->em()->find('USIPS\NCMEC:Person', $reporterPersonId) : null;
        
        if (!$reporterPerson)
        {
            $reporterPerson = $this->case->Reporter;
        }
        
        if ($reporterPerson)
        {
            $this->addPersonData($reportingPerson, $reporterPerson, 'person');
        }
        else
        {
            // Fallback: use contact email
            $email = $reportingPerson->addChild('email');
            $email[0] = htmlspecialchars($options->contactEmailAddress ?? 'noreply@example.com');
        }
        
        // Contact person (optional, different from reporting person)
        $contactPersonId = $options->usipsNcmecReporterContactPerson ?? 0;
        if ($contactPersonId && (!$reporterPerson || $reporterPerson->person_id != $contactPersonId))
        {
            $contactPersonEntity = $this->em()->find('USIPS\NCMEC:Person', $contactPersonId);
            if ($contactPersonEntity)
            {
                $contactPerson = $reporter->addChild('contactPerson');
                $this->addPersonData($contactPerson, $contactPersonEntity, 'contactPerson');
            }
        }
        
        // Company template (optional)
        if (!empty($options->usipsNcmecReporterCompanyTemplate))
        {
            $reporter->addChild('companyTemplate', htmlspecialchars($options->usipsNcmecReporterCompanyTemplate));
        }
        
        // Terms of Service URL (optional)
        $router = $this->app->router('public');
        $tosUrl = $router->buildLink('canonical:help/terms');
        if ($tosUrl)
        {
            $reporter->addChild('termsOfService', htmlspecialchars($tosUrl));
        }
    }
    
    /**
     * Build personOrUserReported section
     */
    protected function buildPersonOrUserReported(\SimpleXMLElement $xml): void
    {
        $personReported = $xml->addChild('personOrUserReported');
        
        // Person info if available from case
        if ($this->case->reported_person_id && $this->case->ReportedPerson)
        {
            $personElement = $personReported->addChild('personOrUserReportedPerson');
            
            $extraEmails = [];
            // If we are collapsing multiple users, add their emails to the person data
            if (count($this->subjects) > 1)
            {
                // Pre-fill with existing emails from person record to avoid dupes
                $existingEmails = [];
                if (!empty($this->case->ReportedPerson->emails))
                {
                    $existing = is_array($this->case->ReportedPerson->emails) 
                        ? $this->case->ReportedPerson->emails 
                        : explode(',', $this->case->ReportedPerson->emails);
                    foreach ($existing as $e) $existingEmails[trim($e)] = true;
                }

                foreach ($this->subjects as $subject)
                {
                    if ($subject->email && !isset($existingEmails[$subject->email]))
                    {
                        $extraEmails[] = $subject->email;
                        $existingEmails[$subject->email] = true;
                    }
                }
            }

            $this->addPersonData($personElement, $this->case->ReportedPerson, 'person', $extraEmails);
        }
        
        // ESP Identifier (user ID)
        $personReported->addChild('espIdentifier', (string)$this->subject->user_id);
        
        // ESP Service
        $options = $this->app->options();
        if (!empty($options->boardTitle))
        {
            $personReported->addChild('espService', htmlspecialchars($options->boardTitle));
        }
        
        // Screen name (username)
        $screenName = $personReported->addChild('screenName');
        $screenName[0] = htmlspecialchars($this->subject->username);
        
        // Display name (if different from username)
        if ($this->subject->Profile && !empty($this->subject->Profile->custom_title))
        {
            $personReported->addChild('displayName', htmlspecialchars($this->subject->Profile->custom_title));
        }

        // If collapsing multiple users, add their usernames as display names
        if (count($this->subjects) > 1)
        {
            foreach ($this->subjects as $subject)
            {
                if ($subject->user_id !== $this->subject->user_id)
                {
                    $personReported->addChild('displayName', htmlspecialchars($subject->username));
                }
            }
        }
        
        // Profile URL
        $router = $this->app->router('public');
        $profileUrl = $router->buildLink('canonical:members', $this->subject);
        $personReported->addChild('profileUrl', htmlspecialchars($profileUrl));

        // If collapsing multiple users, add their profile URLs
        if (count($this->subjects) > 1)
        {
            foreach ($this->subjects as $subject)
            {
                if ($subject->user_id !== $this->subject->user_id)
                {
                    $url = $router->buildLink('canonical:members', $subject);
                    $personReported->addChild('profileUrl', htmlspecialchars($url));
                }
            }
        }
        
        // Profile Bio (about/signature)
        // Find the first user with bio info if the main subject doesn't have it, or just use main subject
        $bioSubject = $this->subject;
        if (empty($bioSubject->Profile->about) && empty($bioSubject->Profile->signature))
        {
            foreach ($this->subjects as $subject)
            {
                if (!empty($subject->Profile->about) || !empty($subject->Profile->signature))
                {
                    $bioSubject = $subject;
                    break;
                }
            }
        }

        if ($bioSubject->Profile)
        {
            $bio = '';
            if (!empty($bioSubject->Profile->about))
            {
                $bio .= "About:\n" . $bioSubject->Profile->about;
            }
            if (!empty($bioSubject->Profile->signature))
            {
                if ($bio) $bio .= "\n\n";
                $bio .= "Signature:\n" . $bioSubject->Profile->signature;
            }
            if ($bio)
            {
                $personReported->addChild('profileBio', htmlspecialchars($bio));
            }
        }
        
        // IP Capture Events - all IPs associated with ALL users if collapsing
        if ($this->case->reported_person_id)
        {
            foreach ($this->subjects as $subject)
            {
                $this->addIpCaptureEvents($personReported, $subject->user_id);
            }
        }
        else
        {
            $this->addIpCaptureEvents($personReported, $this->subject->user_id);
        }
        
        // Account disabled status
        $this->addBanStatus($personReported);
        
        // Associated accounts (connected accounts)
        foreach ($this->subjects as $subject)
        {
            if ($subject->ConnectedAccounts && $subject->ConnectedAccounts->count() > 0)
            {
                foreach ($subject->ConnectedAccounts as $connectedAccount)
                {
                    $associatedAccount = $personReported->addChild('associatedAccount');
                    $associatedAccount->addChild('accountType', 'Other');
                    $associatedAccount->addChild('accountDisplayName', htmlspecialchars($connectedAccount->provider));
                    if (!empty($connectedAccount->provider_key))
                    {
                        $associatedAccount->addChild('accountIdentifier', htmlspecialchars($connectedAccount->provider_key));
                    }
                }
            }
        }
        
        // Additional info
        if (!empty($this->case->reported_additional_info))
        {
            $personReported->addChild('additionalInfo', htmlspecialchars($this->case->reported_additional_info));
        }
    }
    
    /**
     * Add ban status to personOrUserReported
     * 
     * @param \SimpleXMLElement $element Parent XML element
     */
    protected function addBanStatus(\SimpleXMLElement $element): void
    {
        if (!$this->subject->is_banned)
        {
            return;
        }

        $ban = $this->em()->find('XF:UserBan', $this->subject->user_id);
        if (!$ban)
        {
            return;
        }

        $tagName = ($ban->end_date == 0) ? 'accountPermanentlyDisabled' : 'accountTemporarilyDisabled';
        $banElement = $element->addChild($tagName, 'true');
        
        $banDate = gmdate('c', $ban->ban_date);
        
        $banElement->addAttribute('disabledDate', $banDate);
        $banElement->addAttribute('userNotified', 'true');
        $banElement->addAttribute('userNotifiedDate', $banDate);
    }
    
    /**
     * Add person data to XML element
     * 
     * @param \SimpleXMLElement $element Parent XML element
     * @param \USIPS\NCMEC\Entity\Person $person Person entity
     * @param string $type 'person' or 'contactPerson' (contactPerson excludes age/DOB)
     * @param array $extraEmails Additional emails to include
     */
    protected function addPersonData(\SimpleXMLElement $element, $person, string $type = 'person', array $extraEmails = []): void
    {
        if (!empty($person->first_name))
        {
            $element->addChild('firstName', htmlspecialchars($person->first_name));
        }
        
        if (!empty($person->last_name))
        {
            $element->addChild('lastName', htmlspecialchars($person->last_name));
        }
        
        // Phones (can be multiple, comma-separated or JSON)
        if (!empty($person->phones))
        {
            $phones = is_array($person->phones) ? $person->phones : explode(',', $person->phones);
            foreach ($phones as $phoneStr)
            {
                $phoneStr = trim($phoneStr);
                if ($phoneStr)
                {
                    $phone = $element->addChild('phone');
                    $phone->addChild('number', htmlspecialchars($phoneStr));
                }
            }
        }
        
        // Emails (can be multiple, comma-separated or JSON)
        $emailList = [];
        if (!empty($person->emails))
        {
            $emails = is_array($person->emails) ? $person->emails : explode(',', $person->emails);
            foreach ($emails as $emailStr)
            {
                $emailList[] = trim($emailStr);
            }
        }

        foreach ($extraEmails as $email)
        {
            $emailList[] = trim($email);
        }

        $emailList = array_unique($emailList);

        foreach ($emailList as $emailStr)
        {
            if ($emailStr)
            {
                $email = $element->addChild('email');
                $email[0] = htmlspecialchars($emailStr);
            }
        }
        
        // Addresses (if available)
        if (!empty($person->addresses))
        {
            // Parse address data if it's JSON or structured
            $addresses = is_array($person->addresses) ? $person->addresses : [$person->addresses];
            foreach ($addresses as $addressData)
            {
                if (is_string($addressData))
                {
                    $address = $element->addChild('address');
                    $address->addChild('address', htmlspecialchars($addressData));
                }
            }
        }
        
        // Age and DOB only for 'person' type, not 'contactPerson'
        if ($type === 'person')
        {
            if ($person->age !== null)
            {
                $element->addChild('age', (string)$person->age);
            }
            
            if (!empty($person->date_of_birth))
            {
                $element->addChild('dateOfBirth', htmlspecialchars($person->date_of_birth));
            }
        }
    }
    
    /**
     * Add IP capture events for a user
     * 
     * @param \SimpleXMLElement $element Parent XML element
     * @param int $userId User ID
     */
    protected function addIpCaptureEvents(\SimpleXMLElement $element, int $userId): void
    {
        $page = 1;
        $perPage = 500;
        $addedIps = []; // Track IPs we've already added to avoid duplicates

        while (true)
        {
            // Get IPs for this user, grouped by action/context
            $ipLogs = $this->finder('XF:Ip')
                ->where('user_id', $userId)
                ->order('log_date', 'DESC')
                ->limitByPage($page, $perPage)
                ->fetch();

            if (!$ipLogs->count())
            {
                break;
            }
            
            foreach ($ipLogs as $ipLog)
            {
                $ipString = \XF\Util\Ip::binaryToString($ipLog->ip);
                $key = $ipString . '_' . $ipLog->action;
                
                // Avoid duplicate IP/action combinations
                if (isset($addedIps[$key]))
                {
                    continue;
                }
                $addedIps[$key] = true;
                
                $ipEvent = $element->addChild('ipCaptureEvent');
                $ipEvent->addChild('ipAddress', $ipString);
                
                // Map XenForo actions to descriptive event names
                $eventName = $this->getIpEventName($ipLog->action, $ipLog->content_type);
                $ipEvent->addChild('eventName', htmlspecialchars($eventName));
                $ipEvent->addChild('dateTime', gmdate('c', $ipLog->log_date));
            }

            $page++;
        }
    }
    
    /**
     * Get human-readable event name for IP log
     * Must return one of: 'Login', 'Registration', 'Purchase', 'Upload', 'Other', 'Unknown'
     * 
     * @param string $action XenForo action
     * @param string|null $contentType Content type if applicable
     * @return string Event name from allowed enumeration
     */
    protected function getIpEventName(string $action, ?string $contentType): string
    {
        $map = [
            'register' => 'Registration',
            'login' => 'Login',
            'cookie_login' => 'Login',
            'post' => 'Upload',
            'thread' => 'Upload',
            'profile_post' => 'Upload',
            'conversation_message' => 'Upload',
            'insert' => 'Upload',
        ];
        
        // Check action directly
        $lowerAction = strtolower($action);
        if (isset($map[$lowerAction]))
        {
            return $map[$lowerAction];
        }
        
        // Default to 'Other' for unmapped actions
        return 'Other';
    }
    
    /**
     * Validate XML against NCMEC XSD schema
     * 
     * @param string $xmlString XML to validate
     * @throws \Exception if validation fails
     */
    protected function validateXml(string $xmlString): void
    {
        // Get cached XSD or download if needed
        $xsdContent = $this->getCachedXsd();
        
        if (!$xsdContent)
        {
            // XSD not available, skip validation (will rely on API validation)
            \XF::logError("NCMEC: XSD not available for validation, skipping local validation for Case #{$this->case->case_id}");
            return;
        }
        
        // Create DOMDocument for validation
        $dom = new \DOMDocument();
        $dom->loadXML($xmlString);
        
        // Create temporary file for XSD
        $xsdFile = \XF\Util\File::getTempFile();
        file_put_contents($xsdFile, $xsdContent);
        
        try
        {
            // Enable user error handling for detailed validation messages
            libxml_use_internal_errors(true);
            libxml_clear_errors();
            
            if (!$dom->schemaValidate($xsdFile))
            {
                $errors = libxml_get_errors();
                $errorMessages = [];
                
                foreach ($errors as $error)
                {
                    $errorMessages[] = sprintf(
                        "Line %d: %s",
                        $error->line,
                        trim($error->message)
                    );
                }
                
                libxml_clear_errors();
                
                // Log the XML that failed validation
                \XF::logError(sprintf(
                    "NCMEC XML Validation Failed for Case #%d, User #%d:\n\nErrors:\n%s\n\nXML:\n%s",
                    $this->case->case_id,
                    $this->subject->user_id,
                    implode("\n", $errorMessages),
                    $xmlString
                ));
                
                throw new \Exception(
                    "XML validation failed:\n" . implode("\n", $errorMessages)
                );
            }
            
            libxml_clear_errors();
        }
        finally
        {
            @unlink($xsdFile);
        }
    }
    
    /**
     * Get cached XSD or download if needed
     * Uses both temp file storage (persistent) and cache (if available)
     * 
     * @return string|null XSD content or null if unavailable
     */
    protected function getCachedXsd(): ?string
    {
        $environment = $this->apiClient->getEnvironment();
        $cacheKey = 'usipsNcmecXsd_' . $environment;
        
        // Try temp file first (persistent across requests)
        $tempDir = \XF\Util\File::getTempDir();
        $xsdTempFile = $tempDir . '/ncmec_xsd_' . $environment . '.xsd';
        
        // Check if temp file exists and is fresh (less than 24 hours old)
        if (file_exists($xsdTempFile) && (time() - filemtime($xsdTempFile)) < 86400)
        {
            return file_get_contents($xsdTempFile);
        }
        
        // Try cache next
        $cache = $this->app->cache();
        if ($cache)
        {
            $xsdContent = $cache->fetch($cacheKey);
            if ($xsdContent !== false)
            {
                // Store in temp file for persistence
                file_put_contents($xsdTempFile, $xsdContent);
                return $xsdContent;
            }
        }
        
        // Download XSD as last resort
        $xsdContent = $this->apiClient->downloadXsd();
        
        if ($xsdContent)
        {
            // Store in both temp file and cache
            file_put_contents($xsdTempFile, $xsdContent);
            if ($cache)
            {
                $cache->save($cacheKey, $xsdContent, 86400);
            }
        }
        
        return $xsdContent ?: null;
    }

    protected function buildFileDetailsXml(ReportFile $reportFile, string $fileRelevance = 'Reported'): string
    {
        $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><fileDetails xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="https://report.cybertip.org/ispws/xsd"></fileDetails>');
        
        $xml->addChild('reportId', $reportFile->ncmec_report_id);
        $xml->addChild('fileId', $reportFile->ncmec_file_id);
        $xml->addChild('originalFileName', htmlspecialchars($reportFile->original_file_name));
        $xml->addChild('fileRelevance', htmlspecialchars($fileRelevance));
        
        if ($reportFile->ip_capture_event)
        {
            $ipStr = \XF\Util\Ip::binaryToString($reportFile->ip_capture_event);
            if ($ipStr)
            {
                $ipEvent = $xml->addChild('ipCaptureEvent');
                $ipEvent->addChild('ipAddress', $ipStr);
                $ipEvent->addChild('eventName', 'Upload');
            }
        }

        $xmlString = $xml->asXML();
        
        // Validate XML against XSD if available
        $this->validateXml($xmlString);
        
        return $xmlString;
    }
}
