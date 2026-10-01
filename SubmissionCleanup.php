<?php

namespace USIPS\NCMEC;

use USIPS\NCMEC\Entity\IncidentContent;
use USIPS\NCMEC\Entity\Report;
use XF\Entity\AttachmentData;
use XF\Mvc\Entity\Entity;

/**
 * The only authorization for removing evidence after a successful submission.
 * It is private to one exact entity during this call; callers cannot set an
 * entity option or disable the ordinary preservation listener.
 */
class SubmissionCleanup
{
    private static array $active = [];
    private \XF\App $app;
    private Report $report;
    private int $caseId = 0;
    private array $subjectIds = [];
    private array $reportState = [];
    private ?Entity $entity = null;

    public function __construct(\XF\App $app, Report $report)
    {
        $this->app = $app;
        $this->report = $report;
    }

    public static function forEntity(Entity $entity): ?self
    {
        $scope = self::$active[spl_object_id($entity)] ?? null;
        return $scope && $scope->entity === $entity ? $scope : null;
    }

    /** Used only by Preservation while this exact entity is being removed. */
    public function caseId(): int
    {
        return $this->caseId;
    }

    public function subjectIds(): array
    {
        return $this->subjectIds;
    }

    public function hasOtherUserHold(int $userId): bool
    {
        return $userId > 0 && $this->hasOtherAssociation('xf_usips_ncmec_incident_user',
            'association.user_id = ?', $userId);
    }

    public function hasOtherContentHold(string $type, int $id): bool
    {
        return $id > 0 && $this->hasOtherAssociation('xf_usips_ncmec_incident_content',
            'association.content_type = ? AND association.content_id = ?', [$type, $id]);
    }

    public function hasOtherAttachmentDataHold(int $dataId): bool
    {
        $db = $this->app->db();
        $associationCount = (int)$db->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_attachment_data
            WHERE data_id = ? LOCK IN SHARE MODE', $dataId);
        $data = $db->fetchRow('SELECT user_id, usips_ncmec_incident_count FROM xf_attachment_data
            WHERE data_id = ? LOCK IN SHARE MODE', $dataId);

        // A count larger than the source associations is unexplained evidence.
        // Never treat the report authorization as permission to discard it.
        return ($data && (int)$data['usips_ncmec_incident_count'] > $associationCount)
            || $this->hasOtherAssociation('xf_usips_ncmec_incident_attachment_data',
                'association.data_id = ?', $dataId)
            || $this->hasOtherContentHold('attachment_data', $dataId)
            || ($data && $this->hasOtherUserHold((int)$data['user_id']));
    }

    private function hasOtherAssociation(string $table, string $where, $params): bool
    {
        // Only the fixed source table names and conditions above reach here.
        // Missing incident parents retain their associations as uncertain holds.
        return (bool)$this->app->db()->fetchOne('SELECT 1 FROM ' . $table . ' AS association
            LEFT JOIN xf_usips_ncmec_incident AS incident ON incident.incident_id = association.incident_id
            WHERE ' . $where . ' AND (COALESCE(incident.case_id, 0) <> ' . $this->caseId . '
                OR association.user_id NOT IN (' . $this->app->db()->quote($this->subjectIds) . '))
            LIMIT 1 LOCK IN SHARE MODE', $params);
    }

    public function deleteAttachmentData(AttachmentData $data): string
    {
        return $this->run($data, function () use ($data)
        {
            $db = $this->app->db();
            $dataId = (int)$data->data_id;
            $receipt = $db->fetchRow('SELECT attachment_snapshot FROM xf_usips_ncmec_report_file
                WHERE report_id = ? AND case_id = ? AND ncmec_report_id = ? AND data_id = ?
                    AND ncmec_file_id IS NOT NULL AND ncmec_file_id <> \'\'
                    AND file_details_submitted = 1 LIMIT 1 LOCK IN SHARE MODE',
                [$this->report->report_id, $this->caseId, $this->reportState['ncmec_report_id'], $dataId]);
            $association = $db->fetchOne('SELECT 1 FROM xf_usips_ncmec_incident_attachment_data AS data
                INNER JOIN xf_usips_ncmec_incident AS incident ON incident.incident_id = data.incident_id
                WHERE data.data_id = ? AND incident.case_id = ?
                    AND data.user_id IN (' . $db->quote($this->subjectIds) . ')
                LIMIT 1 LOCK IN SHARE MODE', [$dataId, $this->caseId]);
            if (!$receipt || !$association)
            {
                throw new \RuntimeException('NCMEC evidence cleanup requires a persisted upload and fileinfo receipt for this report.');
            }
            $currentData = ContentExport::readEntity($data);
            if (!$receipt['attachment_snapshot'] || !$currentData || !ContentExport::matchesEntity($data, $currentData)
                || !hash_equals($receipt['attachment_snapshot'], ContentExport::fingerprint($currentData)))
            {
                \XF::logError("NCMEC Report #{$this->report->report_id}: retaining attachment data_id {$dataId} because its source changed or disappeared after upload, or the historical receipt has no source snapshot. Review the retained source and its remote receipt before retrying cleanup.");
                return 'retained';
            }

            $preservation = new Preservation($db, $data);
            if ($preservation->isAttachmentDataPreserved($dataId)
                || (new SubmissionHolds($db))->attachmentData($dataId) !== null)
            {
                return 'retained';
            }
            foreach ($db->fetchAll('SELECT * FROM xf_attachment WHERE data_id = ? LOCK IN SHARE MODE', $dataId) AS $attachment)
            {
                if ($preservation->isAttachmentPreserved((int)$attachment['attachment_id'], $dataId,
                    $attachment['content_type'], (int)$attachment['content_id']))
                {
                    return 'retained';
                }
            }
            return $data->delete(true, false) ? 'deleted' : 'retained';
        });
    }

    public function deleteContent(IncidentContent $content): string
    {
        $entity = $content->getContent();
        if (!$entity)
        {
            // Keep the incident association when its original is already gone.
            // It is an audit link, not evidence that needs another remote send.
            return 'retained';
        }

        return $this->run($entity, function () use ($content, $entity)
        {
            $db = $this->app->db();
            $type = (string)$content->content_type;
            $contentId = (int)$content->content_id;
            $association = $db->fetchRow('SELECT content.* FROM xf_usips_ncmec_incident_content AS content
                INNER JOIN xf_usips_ncmec_incident AS incident ON incident.incident_id = content.incident_id
                WHERE content.incident_id = ? AND content.content_type = ? AND content.content_id = ?
                    AND incident.case_id = ? AND content.user_id IN (' . $db->quote($this->subjectIds) . ')
                LIMIT 1 LOCK IN SHARE MODE', [$content->incident_id, $type, $contentId, $this->caseId]);
            $filename = $type . 's.json';
            $export = $db->fetchOne('SELECT 1 FROM xf_usips_ncmec_report_file
                WHERE report_id = ? AND case_id = ? AND ncmec_report_id = ? AND supplemental_key = ?
                    AND ncmec_file_id IS NOT NULL AND ncmec_file_id <> \'\'
                    AND file_details_submitted = 1 LIMIT 1 LOCK IN SHARE MODE',
                [$this->report->report_id, $this->caseId, $this->reportState['ncmec_report_id'], $filename]);
            if (!$this->reportState['submitted_on'] || !$association || !$export
                || !$this->app->fs()->has('internal-data://ncmec/report_' . $this->report->report_id . '/' . $filename))
            {
                throw new \RuntimeException('NCMEC content cleanup requires a finished report and a preserved, confirmed content export.');
            }
            if (!ContentExport::confirms($this->app, (int)$this->report->report_id, $association, $entity))
            {
                // A same-type export does not authorize later associations,
                // later subjects or content edited after that exact snapshot.
                \XF::logError("NCMEC Report #{$this->report->report_id}: retaining {$type} #{$contentId} because its current source or association is absent from the immutable export. Submit changed or later evidence in a separate report before reviewing this retained association.");
                return 'retained';
            }

            $preservation = new Preservation($db, $entity);
            if ($preservation->isContentAndParentPreserved($type, $contentId)
                || (isset($entity->user_id) && $preservation->isUserPreserved((int)$entity->user_id))
                || (new SubmissionHolds($db))->content($type, $contentId) !== null)
            {
                return 'retained';
            }

            // The export contains incident content, not all unrelated replies,
            // votes or album children. Never authorize their bulk destruction.
            if ($entity instanceof \XF\Entity\Thread
                || ($entity instanceof \XF\Entity\Post && $entity->isFirstPost()))
            {
                $thread = $entity instanceof \XF\Entity\Thread ? $entity : $entity->Thread;
                if ($thread && $thread->discussion_state !== 'deleted')
                {
                    $this->app->service('XF:Thread\\Deleter', $thread)->delete('soft', '[ncmec-submitted]');
                }
                \XF::logError("NCMEC Report #{$this->report->report_id}: retaining {$type} #{$contentId} and its thread because the incident export does not authorize deleting unrelated replies, votes or children. The thread is hidden where possible; review its retained content separately.");
                return 'retained';
            }
            if (!$entity instanceof \XF\Entity\Post && !$entity instanceof \XF\Entity\ConversationMessage)
            {
                return 'retained';
            }
            $identifiers = $entity->getIdentifierValues();
            foreach ($db->fetchAll('SELECT * FROM xf_attachment WHERE content_type = ? AND content_id = ? LOCK IN SHARE MODE',
                [$entity->getEntityContentType(), (int)reset($identifiers)]) AS $attachment)
            {
                if ($preservation->isAttachmentPreserved((int)$attachment['attachment_id'], (int)$attachment['data_id'],
                    $attachment['content_type'], (int)$attachment['content_id']))
                {
                    return 'retained';
                }
            }
            if (!$entity->delete(true, false))
            {
                return 'retained';
            }
            $db->delete('xf_usips_ncmec_incident_content', 'incident_id = ? AND content_type = ? AND content_id = ?',
                [$content->incident_id, $type, $contentId]);
            Listener::clearCache();
            return 'deleted';
        });
    }

    private function run(Entity $entity, callable $callback): string
    {
        $db = $this->app->db();
        $db->beginTransaction();
        try
        {
            // This is a current read of persisted state; stale service/entity
            // fields cannot supply the authorization.
            $report = $db->fetchRow('SELECT report.*, case_file.reported_person_id
                FROM xf_usips_ncmec_report AS report
                INNER JOIN xf_usips_ncmec_case AS case_file ON case_file.case_id = report.case_id
                WHERE report.report_id = ? FOR UPDATE', $this->report->report_id);
            if (!$report || !(int)$report['ncmec_report_id'] || !$report['submitted_on'] || !$report['files_verified'])
            {
                throw new \RuntimeException('NCMEC cleanup requires a persisted, finished report with a verified file list.');
            }
            $this->caseId = (int)$report['case_id'];
            $this->reportState = $report;
            if ($report['subject_user_ids'] === null && $report['reported_person_id'])
            {
                \XF::logError("NCMEC Report #{$this->report->report_id}: retaining evidence because the historical combined report has no reliable subject scope. Review its API log and source associations before any cleanup.");
                $db->commit();
                return 'retained';
            }
            $scope = $report['subject_user_ids'] === null ? [(int)$report['subject_user_id']]
                : json_decode($report['subject_user_ids'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($scope) || !$scope || array_filter($scope,
                static fn($id) => !is_int($id) || $id <= 0 || $id > 4294967295))
            {
                $db->commit();
                return 'retained';
            }
            $this->subjectIds = array_values(array_unique($scope));
            $this->entity = $entity;
            $objectId = spl_object_id($entity);
            if (isset(self::$active[$objectId]))
            {
                throw new \LogicException('NCMEC cleanup authorization cannot be nested for one entity.');
            }
            self::$active[$objectId] = $this;
            try
            {
                $result = $callback();
            }
            finally
            {
                unset(self::$active[$objectId]);
                $this->entity = null;
            }
            $db->commit();
            return $result;
        }
        catch (\Throwable $e)
        {
            $db->rollback();
            throw $e;
        }
    }
}
