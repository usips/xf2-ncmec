<?php

namespace USIPS\NCMEC;

/** Missing-at-review metadata settles bookkeeping, never source deletion. */
class RecoveryDisposition
{
    public static function lock(\XF\App $app, int $caseId): bool
    {
        return (int)$app->db()->fetchOne('SELECT GET_LOCK(?, 0)', 'usipsNcmecCase' . $caseId) === 1;
    }

    public static function unlock(\XF\App $app, int $caseId): void
    {
        $app->db()->fetchOne('SELECT RELEASE_LOCK(?)', 'usipsNcmecCase' . $caseId);
    }

    public static function records(\XF\App $app, int $reportId): array
    {
        $records = $app->db()->fetchAllColumn('SELECT decision.review_data FROM xf_usips_ncmec_recovery_log AS decision
            INNER JOIN xf_usips_ncmec_report AS report ON report.report_id = decision.report_id
                AND report.case_id = decision.case_id AND report.ncmec_report_id = decision.ncmec_report_id
            WHERE decision.report_id = ? AND decision.action = ? AND report.submitted_on > 0
                AND report.superseded_by_report_id IS NULL ORDER BY decision.recovery_id DESC LOCK IN SHARE MODE',
            [$reportId, 'missing-review']);
        return array_map(static fn($json) => json_decode($json, true, 512, JSON_THROW_ON_ERROR), $records);
    }

    public static function contentMissing(\XF\App $app, array $association, array $records): bool
    {
        if (!self::matches($association, 'missing_content', $records))
        {
            return false;
        }
        return ContentExport::sourceMissing($app, $association);
    }

    public static function attachmentMissing(\XF\App $app, array $association, array $records): bool
    {
        if (!self::matches($association, 'missing_attachments', $records))
        {
            return false;
        }
        return !$app->db()->fetchOne('SELECT data_id FROM xf_attachment_data WHERE data_id = ? LOCK IN SHARE MODE',
            (int)$association['data_id']);
    }

    private static function matches(array $association, string $key, array $records): bool
    {
        $snapshot = ContentExport::fingerprint($association);
        foreach ($records as $record)
        {
            if (!in_array((int)$association['user_id'], $record['subject_user_ids'] ?? [], true))
            {
                continue;
            }
            foreach ($record[$key] ?? [] as $missing)
            {
                if (($missing['source_status'] ?? '') === 'missing-at-review'
                    && is_string($missing['association_snapshot'] ?? null)
                    && hash_equals($missing['association_snapshot'], $snapshot))
                {
                    return true;
                }
            }
        }
        return false;
    }
}
