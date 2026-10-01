<?php

namespace USIPS\NCMEC;

/**
 * Deletion checks deliberately use current database rows, without finders or
 * per-request caches. The public finder filter must not change preservation
 * between public, admin, job and CLI requests.
 */
class Preservation
{
    /** @var \XF\Db\AbstractAdapter */
    protected $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    public function isUserPreserved(int $userId): bool
    {
        return $userId > 0 && $this->exists('
            SELECT 1
            FROM xf_usips_ncmec_incident_user
            WHERE user_id = ?
            LIMIT 1
        ', $userId);
    }

    public function isContentPreserved(string $contentType, int $contentId): bool
    {
        return $contentId > 0 && $this->exists('
            SELECT 1
            FROM xf_usips_ncmec_incident_content
            WHERE content_type = ? AND content_id = ?
            LIMIT 1
        ', [$contentType, $contentId]);
    }

    public function isAttachmentDataPreserved(int $dataId): bool
    {
        if ($dataId <= 0)
        {
            return false;
        }

        // Check both the denormalized count and the source association, so a
        // stale count cannot make incident evidence deletable.
        return $this->exists('
            SELECT 1 FROM xf_attachment_data
            WHERE data_id = ? AND usips_ncmec_incident_count > 0
            LIMIT 1
        ', $dataId) || $this->exists('
            SELECT 1 FROM xf_usips_ncmec_incident_attachment_data
            WHERE data_id = ?
            LIMIT 1
        ', $dataId) || $this->isContentPreserved('attachment_data', $dataId) || $this->exists('
            SELECT 1 FROM xf_attachment_data AS data
            INNER JOIN xf_usips_ncmec_incident_user AS incident_user
                ON incident_user.user_id = data.user_id
            WHERE data.data_id = ? AND data.user_id > 0
            LIMIT 1
        ', $dataId);
    }

    public function getUnusedAttachmentDataIds(): array
    {
        // Apply preservation before the limit: held rows must not occupy the
        // entire cleanup batch and starve unrelated orphaned data.
        return $this->db->fetchAllColumn('
            SELECT data.data_id FROM xf_attachment_data AS data
            WHERE data.attach_count = 0
                AND data.usips_ncmec_incident_count = 0
                AND NOT EXISTS (
                    SELECT 1 FROM xf_usips_ncmec_incident_attachment_data AS incident_data
                    WHERE incident_data.data_id = data.data_id
                )
                AND NOT EXISTS (
                    SELECT 1 FROM xf_usips_ncmec_incident_user AS incident_user
                    WHERE incident_user.user_id = data.user_id AND data.user_id > 0
                )
                AND NOT EXISTS (
                    SELECT 1 FROM xf_usips_ncmec_incident_content AS incident_content
                    WHERE incident_content.content_type = \'attachment_data\'
                        AND incident_content.content_id = data.data_id
                )
            ORDER BY data.data_id
            LIMIT 1000 LOCK IN SHARE MODE
        ');
    }

    public function isAttachmentPreserved(int $attachmentId, int $dataId, string $contentType, int $contentId): bool
    {
        if ($this->isAttachmentDataPreserved($dataId)
            || $this->isContentPreserved('attachment', $attachmentId)
            || $this->isContentPreserved($contentType, $contentId))
        {
            return true;
        }

        if ($contentType === 'post')
        {
            // Preserve attachments to a preserved author's post, and legacy
            // thread incident associations whose evidence includes the post.
            return $this->exists('
                SELECT 1 FROM xf_post AS post
                INNER JOIN xf_usips_ncmec_incident_user AS incident_user
                    ON incident_user.user_id = post.user_id
                WHERE post.post_id = ? AND post.user_id > 0
                LIMIT 1
            ', $contentId) || $this->exists('
                SELECT 1 FROM xf_post AS post
                INNER JOIN xf_usips_ncmec_incident_content AS incident_content
                    ON incident_content.content_type = \'thread\'
                        AND incident_content.content_id = post.thread_id
                WHERE post.post_id = ?
                LIMIT 1
            ', $contentId);
        }

        if ($contentType === 'conversation_message')
        {
            return $this->exists('
                SELECT 1 FROM xf_conversation_message AS message
                INNER JOIN xf_usips_ncmec_incident_user AS incident_user
                    ON incident_user.user_id = message.user_id
                WHERE message.message_id = ? AND message.user_id > 0
                LIMIT 1
            ', $contentId);
        }

        return false;
    }

    protected function exists(string $sql, $params): bool
    {
        // Locking reads use the current committed version even when a caller
        // already opened a REPEATABLE READ transaction before a hold was added.
        // In autocommit callers (including read-only user checks), the shared
        // locks are released at the end of this statement.
        return (bool)$this->db->fetchOne($sql . ' LOCK IN SHARE MODE', $params);
    }

    public function isThreadPreserved(int $threadId): bool
    {
        if ($threadId <= 0)
        {
            return false;
        }

        if ($this->isContentPreserved('thread', $threadId))
        {
            return true;
        }

        if ($this->exists('
            SELECT 1 FROM xf_thread AS thread
            INNER JOIN xf_usips_ncmec_incident_user AS incident_user
                ON incident_user.user_id = thread.user_id
            WHERE thread.thread_id = ? AND thread.user_id > 0
            LIMIT 1
        ', $threadId))
        {
            return true;
        }

        if ($this->exists('
            SELECT 1 FROM xf_post AS post
            INNER JOIN xf_usips_ncmec_incident_user AS incident_user
                ON incident_user.user_id = post.user_id
            WHERE post.thread_id = ? AND post.user_id > 0
            LIMIT 1
        ', $threadId))
        {
            return true;
        }

        if ($this->exists('
            SELECT 1 FROM xf_post AS post
            INNER JOIN xf_usips_ncmec_incident_content AS incident_content
                ON incident_content.content_type = \'post\'
                    AND incident_content.content_id = post.post_id
            WHERE post.thread_id = ?
            LIMIT 1
        ', $threadId))
        {
            return true;
        }

        // Core thread deletion removes post attachments with bulk SQL. Check
        // their evidence here because Attachment::_preDelete will not run.
        $base = 'FROM xf_post AS post
            INNER JOIN xf_attachment AS attachment
                ON attachment.content_type = \'post\' AND attachment.content_id = post.post_id';

        return $this->exists('SELECT 1 ' . $base . '
            INNER JOIN xf_attachment_data AS data ON data.data_id = attachment.data_id
            WHERE post.thread_id = ? AND data.usips_ncmec_incident_count > 0 LIMIT 1
        ', $threadId) || $this->exists('SELECT 1 ' . $base . '
            INNER JOIN xf_usips_ncmec_incident_attachment_data AS incident_data
                ON incident_data.data_id = attachment.data_id
            WHERE post.thread_id = ? LIMIT 1
        ', $threadId) || $this->exists('SELECT 1 ' . $base . '
            INNER JOIN xf_attachment_data AS data ON data.data_id = attachment.data_id
            INNER JOIN xf_usips_ncmec_incident_user AS incident_user
                ON incident_user.user_id = data.user_id
            WHERE post.thread_id = ? AND data.user_id > 0 LIMIT 1
        ', $threadId) || $this->exists('SELECT 1 ' . $base . '
            INNER JOIN xf_usips_ncmec_incident_content AS incident_content
                ON (incident_content.content_type = \'attachment\'
                    AND incident_content.content_id = attachment.attachment_id)
                    OR (incident_content.content_type = \'attachment_data\'
                        AND incident_content.content_id = attachment.data_id)
            WHERE post.thread_id = ? LIMIT 1
        ', $threadId);
    }
}
