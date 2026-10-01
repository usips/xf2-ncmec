<?php

namespace USIPS\NCMEC;

use XF\Mvc\Entity\Entity;

/** Exact source snapshots that accompany the immutable submitted JSON archive. */
class ContentExport
{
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
        $path = 'internal-data://ncmec/report_' . $reportId . '/' . $association['content_type'] . 's.manifest.jsonl';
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
                    && $record['content_type'] === $association['content_type']
                    && ($fingerprint === null || hash_equals($record['snapshot'], $fingerprint)))
                {
                    return true;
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
