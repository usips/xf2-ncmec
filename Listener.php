<?php

namespace USIPS\NCMEC;

use XF\Mvc\Entity\Entity;

class Listener
{
    /**
     * Per-request cache of content IDs in incidents, keyed by content_type.
     * null = not loaded yet; empty array for a type = no content of that type in incidents.
     * @var array|null
     */
    protected static $incidentContentIds = null;

    public static function entityPreDelete(Entity $entity)
    {
        $contentType = $entity->getEntityContentType();
        if (!$contentType)
        {
            return;
        }

        $primaryKey = $entity->getIdentifierValues();
        $contentId = count($primaryKey) === 1 ? (int)reset($primaryKey) : 0;
        $userId = isset($entity->user_id) ? (int)$entity->user_id : 0;
        if (!$contentId && $userId <= 0)
        {
            return;
        }
        $preservation = new Preservation($entity->db(), $entity);
        $preserved = ($contentType === 'thread' && $preservation->isThreadPreserved($contentId))
            || ($contentType === 'post' && $preservation->isPseudonymPostAuthorPreserved($contentId))
            || ($contentId && $preservation->isContentPreserved($contentType, $contentId))
            || $preservation->isUserPreserved($userId);

        if ($preserved)
        {
            $entity->error(\XF::phrase('usips_ncmec_cannot_delete_preservation_required'));
        }
    }

    /**
     * Any incident preserves its users, including incidents not yet submitted.
     * Re-read each time so associations added in this request take effect.
     */
    public static function isUserPreserved(int $userId): bool
    {
        return (new Preservation(\XF::db()))->isUserPreserved($userId);
    }

    public static function finderSetup(\XF\Mvc\Entity\Finder $finder)
    {
        $app = \XF::app();

        // Only apply in Public App (not Admin, API, CLI)
        if (!$app instanceof \XF\Pub\App)
        {
            return;
        }

        // Allow in Reports, Approval Queue, Warnings
        $request = $app->request();
        $route = $request->getRoutePath();

        if (strpos($route, 'reports/') === 0 ||
            strpos($route, 'approval-queue/') === 0 ||
            strpos($route, 'warnings/') === 0)
        {
            return;
        }

        $structure = $finder->getStructure();
        $contentType = $structure->contentType;

        $supportedTypes = [
            'post',
            'thread',
            'profile_post',
            'conversation_message',
            'xfmg_media',
            'xfmg_album',
            'xfmg_comment',
            'resource_update'
        ];

        if (!in_array($contentType, $supportedTypes))
        {
            return;
        }

        $primaryKey = $structure->primaryKey;
        if (is_array($primaryKey))
        {
            return;
        }

        $contentIds = self::getIncidentContentIds($contentType);

        // For threads, also collect post IDs to check first_post_id
        $postIds = ($contentType === 'thread') ? self::getIncidentContentIds('post') : [];

        // Nothing in incidents at all — skip filtering entirely
        if (empty($contentIds) && empty($postIds))
        {
            return;
        }

        if (!empty($contentIds))
        {
            $idList = implode(',', array_map('intval', $contentIds));
            $finder->whereSql(
                $finder->columnSqlName($primaryKey) . " NOT IN (" . $idList . ")"
            );
        }

        // Threads: also hide if the first post (OP) is in an incident
        if ($contentType === 'thread' && !empty($postIds))
        {
            $idList = implode(',', array_map('intval', $postIds));
            $finder->whereSql(
                $finder->columnSqlName('first_post_id') . " NOT IN (" . $idList . ")"
            );
        }
    }

    /**
     * Get content IDs in incidents for a given content type, cached per-request.
     * This replaces the correlated NOT EXISTS subquery with a single upfront query.
     * The incident_content table is expected to be very small (dozens of rows at most).
     */
    protected static function getIncidentContentIds(string $contentType): array
    {
        if (self::$incidentContentIds === null)
        {
            self::$incidentContentIds = [];

            $rows = \XF::db()->fetchAll("
                SELECT content_type, content_id
                FROM xf_usips_ncmec_incident_content
            ");

            foreach ($rows as $row)
            {
                self::$incidentContentIds[$row['content_type']][] = (int)$row['content_id'];
            }
        }

        return self::$incidentContentIds[$contentType] ?? [];
    }

    /**
     * Clear all per-request caches.
     * Call after modifying incident content or preserved user associations.
     */
    public static function clearCache()
    {
        self::$incidentContentIds = null;
    }
}
