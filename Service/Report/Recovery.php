<?php

namespace USIPS\NCMEC\Service\Report;

use USIPS\NCMEC\ContentExport;
use USIPS\NCMEC\RecoveryDisposition;
use XF\Service\AbstractService;

/** Local operator recovery. This service never calls the remote API. */
class Recovery extends AbstractService
{
    public function review(int $caseId, int $reportId, int $remoteId, string $action,
        int $operatorId, string $reason, ?int $apiLogId = null, ?array $review = null, bool $execute = false): array
    {
        if (!$caseId || !$reportId || !$remoteId || !$operatorId || trim($reason) === '' || strlen($reason) > 4000)
        {
            throw new \InvalidArgumentException('Exact case, local report, remote report, admin operator and a reason are required.');
        }
        if (!in_array($action, ['missing-review', 'verify-files', 'replace-expired'], true))
        {
            throw new \InvalidArgumentException('Unknown recovery action.');
        }
        if ($apiLogId && $review !== null)
        {
            throw new \InvalidArgumentException('Choose an archived API log or a reviewed receipt, not both.');
        }

        $plan = $this->analyse($caseId, $reportId, $remoteId, $action, $operatorId, $reason, $apiLogId, $review, false);
        if (!$execute)
        {
            return $plan + ['executed' => false, 'recovery_id' => null];
        }
        if (!RecoveryDisposition::lock($this->app, $caseId))
        {
            throw new \RuntimeException('This case is being finalized or reviewed by another runner.');
        }
        $db = $this->db();
        $db->beginTransaction();
        try
        {
            // Recheck everything under current row locks. No dry-run plan is
            // reused as authorization for a later write.
            $plan = $this->analyse($caseId, $reportId, $remoteId, $action, $operatorId, $reason, $apiLogId, $review, true);
            if (!empty($plan['replayed']))
            {
                $db->commit();
                return $plan + ['executed' => true];
            }
            $reviewData = $plan['review_data'];
            $previous = $db->fetchAll('SELECT * FROM xf_usips_ncmec_recovery_log
                WHERE report_id = ? AND action = ? FOR UPDATE', [$reportId, $action]);
            foreach ($previous as $record)
            {
                if ((int)$record['operator_user_id'] === $operatorId && $record['reason'] === $reason
                    && json_decode($record['review_data'], true, 512, JSON_THROW_ON_ERROR) === $reviewData)
                {
                    $db->commit();
                    return $plan + ['executed' => true, 'recovery_id' => (int)$record['recovery_id'], 'replayed' => true];
                }
            }
            if ($action === 'verify-files')
            {
                $db->query('UPDATE xf_usips_ncmec_report SET submitted_on = COALESCE(NULLIF(submitted_on, 0), ?),
                    files_verified = 1, last_update_date = ? WHERE report_id = ?', [\XF::$time, \XF::$time, $reportId]);
            }
            elseif ($action === 'missing-review' && !empty($plan['record_finish']))
            {
                // Restore only the proven terminal status. A local missing-source
                // disposition is not remote export or file-list verification.
                $db->query('UPDATE xf_usips_ncmec_report SET submitted_on = ?, files_verified = 0,
                    last_update_date = ? WHERE report_id = ?', [\XF::$time, \XF::$time, $reportId]);
            }
            elseif ($action === 'replace-expired')
            {
                $old = $plan['report'];
                $db->insert('xf_usips_ncmec_report', [
                    'case_id' => $caseId, 'created_date' => \XF::$time, 'last_update_date' => \XF::$time,
                    'user_id' => $operatorId, 'username' => $plan['operator_username'],
                    'subject_user_id' => (int)$old['subject_user_id'], 'subject_username' => $old['subject_username'],
                    'subject_user_ids' => json_encode($reviewData['subject_user_ids'], JSON_THROW_ON_ERROR),
                ]);
                $replacementId = (int)$db->lastInsertId();
                $db->query('UPDATE xf_usips_ncmec_report SET superseded_by_report_id = ?
                    WHERE report_id = ?', [$replacementId, $reportId]);
                if ($reviewData['job_reset'] !== null)
                {
                    $now = time();
                    $due = $reviewData['job_reset']['previous_trigger_date'] === $now ? $now - 1 : $now;
                    // Manager claims prefetched jobs by (job_id, trigger_date).
                    // Change that token with the payload so an old array cannot
                    // claim and restore cursors for the superseded attempt.
                    $db->query('UPDATE xf_job SET execute_data = ?, trigger_date = ? WHERE job_id = ?',
                        [serialize(['case_id' => $caseId]), $due, $reviewData['job_reset']['job_id']]);
                }
                $reviewData['replacement_report_id'] = $replacementId;
                $plan['replacement_report_id'] = $replacementId;
            }
            $db->insert('xf_usips_ncmec_recovery_log', [
                'report_id' => $reportId, 'case_id' => $caseId, 'ncmec_report_id' => $remoteId,
                'action' => $action, 'operator_user_id' => $operatorId, 'operator_username' => $plan['operator_username'],
                'reason' => $reason, 'created_date' => \XF::$time,
                'review_data' => json_encode($reviewData, JSON_THROW_ON_ERROR),
            ]);
            $recoveryId = (int)$db->lastInsertId();
            $db->commit();
            $this->em()->clearEntityCache();
            return $plan + ['executed' => true, 'recovery_id' => $recoveryId, 'replayed' => false];
        }
        catch (\Throwable $e)
        {
            $db->rollback();
            throw $e;
        }
        finally
        {
            RecoveryDisposition::unlock($this->app, $caseId);
        }
    }

    protected function analyse(int $caseId, int $reportId, int $remoteId, string $action,
        int $operatorId, string $reason, ?int $apiLogId, ?array $review, bool $lock): array
    {
        $db = $this->db();
        $suffix = $lock ? ' FOR UPDATE' : '';
        $case = $db->fetchRow('SELECT * FROM xf_usips_ncmec_case WHERE case_id = ?' . $suffix, $caseId);
        $report = $db->fetchRow('SELECT * FROM xf_usips_ncmec_report WHERE report_id = ?' . $suffix, $reportId);
        if (!$case || !$case['finalized_on'] || !$report || (int)$report['case_id'] !== $caseId
            || (int)$report['ncmec_report_id'] !== $remoteId)
        {
            throw new \RuntimeException('The exact active report must belong to this finalized case and match the remote ID.');
        }
        $operator = $db->fetchRow('SELECT user.user_id, user.username, user.is_admin,
            admin.is_super_admin, admin.permission_cache FROM xf_user AS user
            INNER JOIN xf_admin AS admin ON admin.user_id = user.user_id WHERE user.user_id = ?' . $suffix, $operatorId);
        $permissions = $operator ? json_decode($operator['permission_cache'], true, 512, JSON_THROW_ON_ERROR) : [];
        if (!$operator || !$operator['is_admin'] || (!$operator['is_super_admin'] && empty($permissions['usips_ncmec'])))
        {
            throw new \RuntimeException('The operator must be an existing administrator with the NCMEC admin permission.');
        }
        if ($report['superseded_by_report_id'])
        {
            if ($action === 'replace-expired')
            {
                foreach ($db->fetchAll('SELECT * FROM xf_usips_ncmec_recovery_log
                    WHERE report_id = ? AND action = ?' . $suffix, [$reportId, $action]) as $decision)
                {
                    $data = json_decode($decision['review_data'], true, 512, JSON_THROW_ON_ERROR);
                    if ((int)$decision['case_id'] === $caseId && (int)$decision['ncmec_report_id'] === $remoteId
                        && (int)$decision['operator_user_id'] === $operatorId && $decision['reason'] === $reason
                        && $data['api_log_id'] === $apiLogId && $data['remote_review'] === $review
                        && (int)$data['replacement_report_id'] === (int)$report['superseded_by_report_id']
                        && $db->fetchOne('SELECT report_id FROM xf_usips_ncmec_report WHERE report_id = ? AND case_id = ?'
                            . $suffix, [$report['superseded_by_report_id'], $caseId]))
                    {
                        return ['case_id' => $caseId, 'report_id' => $reportId, 'ncmec_report_id' => $remoteId,
                            'action' => $action, 'operator_username' => $operator['username'], 'report' => $report,
                            'review_data' => $data, 'recovery_id' => (int)$decision['recovery_id'], 'replayed' => true,
                            'replacement_report_id' => (int)$report['superseded_by_report_id']];
                    }
                }
            }
            throw new \RuntimeException('This report is already superseded; only the exact recorded replacement decision can be replayed.');
        }
        $activeSql = 'SELECT report_id FROM xf_usips_ncmec_report WHERE case_id = ? AND superseded_by_report_id IS NULL';
        $activeParams = [$caseId];
        if (!$case['reported_person_id'])
        {
            $activeSql .= ' AND subject_user_id = ?';
            $activeParams[] = (int)$report['subject_user_id'];
        }
        if (count($db->fetchAllColumn($activeSql . $suffix, $activeParams)) !== 1)
        {
            throw new \RuntimeException('The active report selection is ambiguous; resolve duplicate attempts before recovery.');
        }
        $job = $db->fetchRow('SELECT * FROM xf_job WHERE unique_key = ?' . $suffix, 'usipsNcmecFinalize' . $caseId);
        if ($job)
        {
            $jobData = @unserialize($job['execute_data'], ['allowed_classes' => false]);
            if ($job['execute_class'] !== 'USIPS\\NCMEC:FinalizeCase' || !is_array($jobData)
                || (int)($jobData['case_id'] ?? 0) !== $caseId)
            {
                throw new \RuntimeException('The existing finalize job does not match this case and class.');
            }
        }
        if ($job && ((int)$job['trigger_date'] > time()
            || (int)$job['last_run_date'] > time() - 300))
        {
            throw new \RuntimeException('The finalize job is locked or ran within five minutes; retry after it becomes idle.');
        }
        $scope = $this->subjects($case, $report);
        $params = [$caseId];
        $filter = '';
        if (!$case['reported_person_id'])
        {
            $filter = ' AND association.user_id = ?';
            $params[] = (int)$report['subject_user_id'];
        }
        $content = $db->fetchAll('SELECT association.* FROM xf_usips_ncmec_incident_content AS association
            INNER JOIN xf_usips_ncmec_incident AS incident ON incident.incident_id = association.incident_id
            WHERE incident.case_id = ?' . $filter . ' ORDER BY association.incident_id, association.content_type, association.content_id'
            . $suffix, $params);
        $attachments = $db->fetchAll('SELECT association.* FROM xf_usips_ncmec_incident_attachment_data AS association
            INNER JOIN xf_usips_ncmec_incident AS incident ON incident.incident_id = association.incident_id
            WHERE incident.case_id = ?' . $filter . ' ORDER BY association.incident_id, association.data_id' . $suffix, $params);
        foreach (array_merge($content, $attachments) as $association)
        {
            if (!in_array((int)$association['user_id'], $scope, true))
            {
                throw new \RuntimeException('Current evidence contains a subject outside the frozen report scope; use a separate report.');
            }
        }
        $files = $db->fetchAll('SELECT * FROM xf_usips_ncmec_report_file WHERE report_id = ? ORDER BY file_id' . $suffix, $reportId);
        $logs = $db->fetchAll('SELECT * FROM xf_usips_ncmec_api_log WHERE report_id = ? ORDER BY log_id' . $suffix, $reportId);
        $data = ['subject_user_ids' => $scope, 'api_log_id' => $apiLogId, 'remote_review' => $review];
        if ($action === 'missing-review')
        {
            if (!$report['submitted_on'] || $apiLogId || $review !== null)
            {
                $data['terminal_evidence'] = $this->terminalEvidence($caseId, $reportId, $remoteId,
                    'finished', $apiLogId, $review, $logs, true);
            }
            $data['missing_content'] = [];
            $data['missing_attachments'] = [];
            foreach ($content as $association)
            {
                if ($this->contentAcknowledged($report, $association, $files))
                {
                    continue;
                }
                if (!ContentExport::sourceMissing($this->app, $association))
                {
                    throw new \RuntimeException('Unacknowledged content still exists locally; missing-source disposition is refused.');
                }
                $data['missing_content'][] = $this->missingRecord($association);
            }
            foreach ($attachments as $association)
            {
                if ($this->attachmentAcknowledged($report, $association, $files))
                {
                    continue;
                }
                if ($db->fetchOne('SELECT data_id FROM xf_attachment_data WHERE data_id = ?' . $suffix, $association['data_id']))
                {
                    throw new \RuntimeException('Unacknowledged attachment data still exists locally; missing-source disposition is refused.');
                }
                $data['missing_attachments'][] = $this->missingRecord($association);
            }
            if (!$data['missing_content'] && !$data['missing_attachments'])
            {
                throw new \RuntimeException('There is no missing unacknowledged source to review.');
            }
        }
        elseif ($action === 'verify-files')
        {
            $evidence = $this->terminalEvidence($caseId, $reportId, $remoteId, 'finished', $apiLogId, $review, $logs);
            $ids = $evidence['file_ids'];
            $localIds = [];
            foreach ($files as $file)
            {
                if (!$this->complete($report, $file))
                {
                    throw new \RuntimeException('Every local receipt must already have a confirmed upload and fileinfo; recovery cannot invent receipts.');
                }
                $localIds[] = (string)$file['ncmec_file_id'];
            }
            if (array_diff($localIds, $ids))
            {
                throw new \RuntimeException('The reviewed finish list omits local receipt IDs; retain the evidence and investigate those files.');
            }
            $dispositions = $report['submitted_on'] ? RecoveryDisposition::records($this->app, $reportId) : [];
            foreach ($attachments as $association)
            {
                if (!$this->attachmentAcknowledged($report, $association, $files)
                    && !RecoveryDisposition::attachmentMissing($this->app, $association, $dispositions))
                {
                    throw new \RuntimeException('Outstanding attachment evidence must be resolved before verifying the finished file list.');
                }
            }
            foreach ($content as $association)
            {
                if (!$this->contentAcknowledged($report, $association, $files)
                    && !RecoveryDisposition::contentMissing($this->app, $association, $dispositions))
                {
                    throw new \RuntimeException('Outstanding content or source metadata must be resolved before verifying the finished file list.');
                }
            }
            $data['terminal_evidence'] = $evidence;
            $data['local_file_ids'] = array_values(array_unique($localIds));
            $data['orphan_file_ids'] = array_values(array_diff($ids, $localIds));
        }
        else
        {
            if ($report['submitted_on'] || $report['files_verified'] || $case['submitted_on'])
            {
                throw new \RuntimeException('A locally finished report or submitted case cannot be replaced as expired.');
            }
            foreach ($logs as $log)
            {
                $xml = $this->xml($log['response_data']);
                if ($this->logMatches($log, $remoteId) && $xml
                    && ((string)$xml->responseCode === '5102'
                        || ($log['request_endpoint'] === '/finish' && (string)$xml->responseCode === '0')))
                {
                    throw new \RuntimeException('The API archive records a finished report; expiry replacement is refused.');
                }
            }
            $data['terminal_evidence'] = $this->terminalEvidence($caseId, $reportId, $remoteId, 'expired', $apiLogId, $review, $logs);
            $data['attachment_snapshots'] = $this->validateReplacementSources($attachments, $content, $lock);
            $data['job_reset'] = $job ? ['job_id' => (int)$job['job_id'],
                'previous_execute_data' => base64_encode($job['execute_data']),
                'previous_trigger_date' => (int)$job['trigger_date']] : null;
        }
        return ['case_id' => $caseId, 'report_id' => $reportId, 'ncmec_report_id' => $remoteId,
            'action' => $action, 'operator_username' => $operator['username'], 'report' => $report, 'review_data' => $data,
            'record_finish' => $action === 'missing-review' && !$report['submitted_on'],
            'cleanup_only' => (bool)$case['submitted_on']];
    }

    private function subjects(array $case, array $report): array
    {
        $scope = $report['subject_user_ids'] === null ? null
            : json_decode($report['subject_user_ids'], true, 512, JSON_THROW_ON_ERROR);
        if ($scope === null && !$case['reported_person_id'])
        {
            $scope = [(int)$report['subject_user_id']];
        }
        elseif ($scope === null)
        {
            // A combined legacy report needs its archived subject export.
            $files = $this->db()->fetchAll('SELECT * FROM xf_usips_ncmec_report_file
                WHERE report_id = ? AND (supplemental_key = ? OR
                    (supplemental_key IS NULL AND data_id IS NULL AND original_file_name = ?)) LOCK IN SHARE MODE',
                [$report['report_id'], 'users.json', 'users.json']);
            $file = count($files) === 1 ? reset($files) : null;
            $path = 'internal-data://ncmec/report_' . $report['report_id'] . '/users.json';
            if (!$file || !$this->complete($report, $file) || !$this->app->fs()->has($path))
            {
                throw new \RuntimeException('Combined legacy report has no archived, receipted subject scope; operator disposition is refused.');
            }
            $users = json_decode($this->app->fs()->read($path), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($users) || !$users || array_values($users) !== $users
                || array_filter($users, static fn($user) => !is_array($user) || !isset($user['user_id'])))
            {
                throw new \RuntimeException('The archived legacy subject export is invalid.');
            }
            $scope = array_map(static fn($user) => (int)$user['user_id'], $users);
        }
        if (!is_array($scope) || !$scope || array_filter($scope, static fn($id) => !is_int($id) || $id < 1))
        {
            throw new \RuntimeException('The frozen report subject scope is invalid.');
        }
        $scope = array_values(array_unique($scope));
        sort($scope);
        $current = array_map('intval', $this->db()->fetchAllColumn('SELECT DISTINCT held.user_id
            FROM xf_usips_ncmec_incident_user AS held INNER JOIN xf_usips_ncmec_incident AS incident
                ON incident.incident_id = held.incident_id WHERE incident.case_id = ? LOCK IN SHARE MODE', $case['case_id']));
        if (($case['reported_person_id'] && array_diff($current, $scope))
            || (!$case['reported_person_id'] && !in_array((int)$report['subject_user_id'], $current, true)))
        {
            throw new \RuntimeException('Current incident subjects do not match this report scope; use a separate report.');
        }
        return $scope;
    }

    private function terminalEvidence(int $caseId, int $reportId, int $remoteId, string $status,
        ?int $apiLogId, ?array $review, array $logs, bool $allowFinishedStatus = false): array
    {
        if ($review !== null)
        {
            $allowed = ['case_id', 'report_id', 'ncmec_report_id', 'status', 'reference',
                $status === 'finished' ? 'file_ids' : 'confirmed_absent'];
            if (array_diff(array_keys($review), $allowed) || array_diff($allowed, array_keys($review))
                || $review['case_id'] !== $caseId || $review['report_id'] !== $reportId
                || $review['ncmec_report_id'] !== $remoteId || $review['status'] !== $status
                || !is_string($review['reference']) || trim($review['reference']) === '' || strlen($review['reference']) > 2000)
            {
                throw new \RuntimeException('Reviewed receipt must identify this exact case, local report, remote report and terminal state with a reference.');
            }
            if ($status === 'expired' && $review['confirmed_absent'] !== true)
            {
                throw new \RuntimeException('Expiry review must explicitly confirm that the remote report is absent.');
            }
            if ($status === 'finished')
            {
                $review['file_ids'] = $this->fileIds($review['file_ids']);
            }
            return ['source' => 'operator-verified', 'review' => $review] + ($status === 'finished' ? ['file_ids' => $review['file_ids']] : []);
        }
        if (!$apiLogId)
        {
            throw new \RuntimeException('Select a terminal API log with --api-log-id or provide an externally verified receipt with --review-file.');
        }
        foreach ($logs as $log)
        {
            if ((int)$log['log_id'] !== $apiLogId)
            {
                continue;
            }
            $xml = $this->xml($log['response_data']);
            if (!$this->logMatches($log, $remoteId) || !$xml || (int)$log['response_code'] !== 200
                || ($status === 'finished' && !($allowFinishedStatus && (string)$xml->responseCode === '5102')
                    && ($log['request_endpoint'] !== '/finish'
                        || (string)$xml->responseCode !== '0' || (int)$xml->reportId !== $remoteId))
                || ($status === 'expired' && (string)$xml->responseCode !== '5001'))
            {
                throw new \RuntimeException('The selected API log does not prove this report terminal state.');
            }
            $evidence = ['source' => 'api-log', 'api_log_id' => $apiLogId,
                'response_sha256' => hash('sha256', $log['response_data'])];
            if ($status === 'finished')
            {
                $ids = [];
                foreach ($xml->files->fileId ?? [] as $fileId)
                {
                    $ids[] = (string)$fileId;
                }
                $evidence['file_ids'] = $this->fileIds($ids);
            }
            return $evidence;
        }
        throw new \RuntimeException('The selected API log does not belong to this report.');
    }

    private function logMatches(array $log, int $remoteId): bool
    {
        if ($log['request_method'] !== 'POST'
            || !in_array($log['request_endpoint'], ['/upload', '/fileinfo', '/finish', '/retract'], true))
        {
            return false;
        }
        $request = json_decode($log['request_data'], true, 512, JSON_THROW_ON_ERROR);
        if (isset($request['id']))
        {
            return (string)$request['id'] === (string)$remoteId;
        }
        $xml = isset($request['xml']) ? $this->xml($request['xml']) : null;
        return $xml && (int)$xml->reportId === $remoteId;
    }

    private function xml(string $body): ?\SimpleXMLElement
    {
        if (stripos($body, '<!DOCTYPE') !== false)
        {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        try
        {
            return simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET) ?: null;
        }
        finally
        {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function fileIds($ids): array
    {
        if (!is_array($ids) || array_values($ids) !== $ids)
        {
            throw new \RuntimeException('The reviewed file IDs must be a JSON list.');
        }
        foreach ($ids as $id)
        {
            if (!is_string($id) || $id === '' || strlen($id) > 100 || preg_match('/[\x00-\x20]/', $id))
            {
                throw new \RuntimeException('The reviewed file list contains an invalid file ID.');
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);
        return $ids;
    }

    private function complete(array $report, array $file): bool
    {
        return (int)$file['report_id'] === (int)$report['report_id']
            && (int)$file['case_id'] === (int)$report['case_id']
            && (int)$file['ncmec_report_id'] === (int)$report['ncmec_report_id']
            && $file['ncmec_file_id'] !== null && $file['ncmec_file_id'] !== '' && (bool)$file['file_details_submitted'];
    }

    private function attachmentAcknowledged(array $report, array $association, array $files): bool
    {
        foreach ($files as $file)
        {
            if ((int)$file['data_id'] === (int)$association['data_id'] && $this->complete($report, $file))
            {
                return true;
            }
        }
        return false;
    }

    private function contentAcknowledged(array $report, array $association, array $files): bool
    {
        $filename = $association['content_type'] . 's.json';
        foreach ($files as $file)
        {
            if ($file['supplemental_key'] === $filename && $this->complete($report, $file)
                && $this->app->fs()->has('internal-data://ncmec/report_' . $report['report_id'] . '/' . $filename)
                && ContentExport::containsAssociation($this->app, (int)$report['report_id'], $association))
            {
                return true;
            }
        }
        return false;
    }

    private function missingRecord(array $association): array
    {
        return ['source_status' => 'missing-at-review', 'association' => $association,
            'association_snapshot' => ContentExport::fingerprint($association)];
    }

    private function validateReplacementSources(array $attachments, array $content, bool $lock): array
    {
        $snapshots = [];
        foreach ($attachments as $association)
        {
            $dataId = (int)$association['data_id'];
            if (isset($snapshots[$dataId]))
            {
                continue;
            }
            $row = $this->db()->fetchRow('SELECT * FROM xf_attachment_data WHERE data_id = ?'
                . ($lock ? ' FOR UPDATE' : ''), $dataId);
            if (!$row || !preg_match('/^[a-f0-9]{32}$/iD', (string)$row['file_hash']))
            {
                throw new \RuntimeException('Replacement requires intact original attachment data; missing data_id ' . $dataId . '.');
            }
            // instantiateEntity returns cached entities even with fresh values.
            // Drop that type's cache before deriving a path from locked rows.
            $this->em()->clearEntityCache('XF:AttachmentData');
            $data = $this->em()->instantiateEntity('XF:AttachmentData', $row);
            $stream = $this->app->fs()->readStream($data->getAbstractedDataPath());
            if (!is_resource($stream))
            {
                throw new \RuntimeException('Replacement cannot read original attachment data_id ' . $dataId . '.');
            }
            $hash = hash_init('md5');
            $size = 0;
            try
            {
                while (!feof($stream))
                {
                    $chunk = fread($stream, 1048576);
                    if ($chunk === false || ($chunk === '' && !feof($stream)))
                    {
                        throw new \RuntimeException('Replacement attachment read failed for data_id ' . $dataId . '.');
                    }
                    $size += strlen($chunk);
                    hash_update($hash, $chunk);
                }
            }
            finally
            {
                fclose($stream);
            }
            if ($size !== (int)$row['file_size'] || !hash_equals(strtolower($row['file_hash']), hash_final($hash)))
            {
                throw new \RuntimeException('Replacement original attachment size or MD5 differs for data_id ' . $dataId . '.');
            }
            $snapshots[$dataId] = ContentExport::fingerprint($row);
        }
        foreach ($content as $association)
        {
            if (ContentExport::sourceMissing($this->app, $association))
            {
                throw new \RuntimeException('Replacement cannot export missing original content; retain the old archive for operator recovery.');
            }
        }
        return $snapshots;
    }
}
