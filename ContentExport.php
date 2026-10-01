<?php

namespace USIPS\NCMEC;

use XF\Mvc\Entity\Entity;

/** Exact source snapshots that accompany the immutable submitted JSON archive. */
class ContentExport
{
    /** Confirm source absence with a current read, rather than a cached miss. */
    public static function sourceMissing(\XF\App $app, array $association): bool
    {
        $type = (string)$association['content_type'];
        $entityName = $app->getContentTypeEntity($type, false);
        if (!$entityName)
        {
            throw new \RuntimeException('Cannot confirm absence for an unsupported NCMEC content type.');
        }
        $structure = $app->em()->getEntityStructure($entityName);
        $primaryKey = $structure->primaryKey;
        if (!is_string($primaryKey) || !preg_match('/^[a-zA-Z0-9_]+$/D', $primaryKey)
            || !preg_match('/^[a-zA-Z0-9_]+$/D', $structure->table))
        {
            throw new \RuntimeException('Cannot confirm absence for an unsupported NCMEC source identifier.');
        }
        $row = $app->db()->fetchRow('SELECT * FROM `' . $structure->table . '` WHERE `' . $primaryKey
            . '` = ? LOCK IN SHARE MODE', (int)$association['content_id']);
        if (!$row)
        {
            return true;
        }
        // Legacy thread associations export their first post. A surviving
        // thread shell is not proof that the first post could be exported.
        return $type === 'thread' && !empty($row['first_post_id'])
            && !$app->db()->fetchOne('SELECT post_id FROM xf_post WHERE post_id = ? LOCK IN SHARE MODE',
                (int)$row['first_post_id']);
    }

    public static function readEntity(Entity $entity): ?array
    {
        $structure = $entity->structure();
        $where = [];
        $values = [];
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $structure->table))
        {
            throw new \RuntimeException('Unsupported NCMEC export source table.');
        }
        foreach ($entity->getIdentifierValues() as $column => $value)
        {
            if (!preg_match('/^[a-zA-Z0-9_]+$/D', $column))
            {
                throw new \RuntimeException('Unsupported NCMEC export source identifier.');
            }
            $where[] = '`' . $column . '` = ?';
            $values[] = $value;
        }
        if (!$where)
        {
            return null;
        }
        return $entity->db()->fetchRow('SELECT * FROM `' . $structure->table . '` WHERE '
            . implode(' AND ', $where) . ' LOCK IN SHARE MODE', $values) ?: null;
    }

    public static function fingerprint(array $row): string
    {
        // Normalize driver numeric types and safely represent binary columns.
        ksort($row);
        foreach ($row as &$value)
        {
            $value = $value === null ? null : base64_encode((string)$value);
        }
        unset($value);
        return hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
    }

    public static function payload(Entity $entity, array $row): array
    {
        $payload = [];
        foreach ($entity->structure()->columns as $name => $column)
        {
            if (array_key_exists($name, $row))
            {
                $payload[$name] = $entity->em()->decodeValueFromSourceExtended($column['type'], $row[$name], $column);
            }
        }
        return $payload;
    }

    public static function matchesEntity(Entity $entity, array $row): bool
    {
        foreach (self::payload($entity, $row) as $name => $value)
        {
            if ($entity->getValue($name) !== $value)
            {
                return false;
            }
        }
        return true;
    }

    public static function confirms(\XF\App $app, int $reportId, array $association, Entity $entity): bool
    {
        $path = 'internal-data://ncmec/report_' . $reportId . '/' . $association['content_type'] . 's.manifest.jsonl';
        if (!$app->fs()->has($path))
        {
            return false;
        }
        $row = self::readEntity($entity);
        if (!$row || !self::matchesEntity($entity, $row))
        {
            return false;
        }
        if ($entity instanceof \XF\Entity\Post)
        {
            $parent = $entity->Thread;
        }
        elseif ($entity instanceof \XF\Entity\ConversationMessage)
        {
            $parent = $entity->Conversation;
        }
        else
        {
            $parent = null;
        }
        if ($entity instanceof \XF\Entity\Post || $entity instanceof \XF\Entity\ConversationMessage)
        {
            $parentRow = $parent ? self::readEntity($parent) : null;
            if (!$parentRow || !self::matchesEntity($parent, $parentRow))
            {
                // The core deleter uses cached ownership/parent metadata. An
                // exact live-row export must not authorize a stale cached tree.
                return false;
            }
        }
        $fingerprint = self::fingerprint($row);
        return self::containsAssociation($app, $reportId, $association, $fingerprint);
    }

    public static function containsAssociation(\XF\App $app, int $reportId, array $association, ?string $fingerprint = null): bool
    {
        $exportName = $association['content_type'] . 's';
        $prefix = 'internal-data://ncmec/report_' . $reportId . '/' . $exportName;
        if (self::containsInManifest($app, $prefix . '.manifest.jsonl', $association, $fingerprint))
        {
            return true;
        }
        if ($fingerprint !== null)
        {
            // A supplemental missing-source record can never authorize deletion.
            return false;
        }
        $receipt = $app->db()->fetchOne('SELECT 1 FROM xf_usips_ncmec_report_file AS file
            INNER JOIN xf_usips_ncmec_report AS report ON report.report_id = file.report_id
            WHERE file.report_id = ? AND file.case_id = report.case_id AND file.ncmec_report_id = report.ncmec_report_id
                AND file.supplemental_key = ? AND file.ncmec_file_id IS NOT NULL AND file.ncmec_file_id <> \'\'
                AND file.file_details_submitted = 1 LIMIT 1 LOCK IN SHARE MODE',
            [$reportId, $exportName . '.missing.json']);
        return $receipt && $app->fs()->has($prefix . '.missing.json')
            && self::containsInManifest($app, $prefix . '.missing.manifest.jsonl', $association, null);
    }

    private static function containsInManifest(\XF\App $app, string $path, array $association, ?string $fingerprint): bool
    {
        if (!$app->fs()->has($path))
        {
            return false;
        }
        $stream = $app->fs()->readStream($path);
        if (!is_resource($stream))
        {
            return false;
        }
        try
        {
            while (($line = fgets($stream)) !== false)
            {
                $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                if ((int)$record['incident_id'] === (int)$association['incident_id']
                    && (int)$record['content_id'] === (int)$association['content_id']
                    && (int)$record['user_id'] === (int)$association['user_id']
                    && $record['content_type'] === $association['content_type'])
                {
                    if (($record['source_status'] ?? 'exported') === 'missing')
                    {
                        // Missing-source metadata acknowledges the unavailable
                        // evidence, never a content snapshot. It cannot authorize
                        // deletion or acknowledge an original that reappears.
                        return $fingerprint === null && ($record['snapshot'] ?? null) === null
                            && isset($record['association_snapshot'])
                            && hash_equals($record['association_snapshot'], self::fingerprint($association))
                            && self::sourceMissing($app, $association);
                    }
                    return $fingerprint === null || (is_string($record['snapshot'] ?? null)
                        && hash_equals($record['snapshot'], $fingerprint));
                }
            }
            return false;
        }
        finally
        {
            fclose($stream);
        }
    }
}
