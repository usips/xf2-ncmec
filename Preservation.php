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
    private ?SubmissionCleanup $submissionCleanup;

    public function __construct($db, ?\XF\Mvc\Entity\Entity $entity = null)
    {
        $this->db = $db;
        $this->submissionCleanup = $entity ? SubmissionCleanup::forEntity($entity) : null;
    }

    public function isUserPreserved(int $userId): bool
    {
        if ($this->submissionCleanup)
        {
            return $this->submissionCleanup->hasOtherUserHold($userId);
        }
        return $userId > 0 && $this->exists('
            SELECT 1
            FROM xf_usips_ncmec_incident_user
            WHERE user_id = ?
            LIMIT 1
        ', $userId);
    }

    public function isContentPreserved(string $contentType, int $contentId): bool
    {
        if ($this->submissionCleanup)
        {
            return $this->submissionCleanup->hasOtherContentHold($contentType, $contentId);
        }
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
        if ($this->submissionCleanup)
        {
            return $this->submissionCleanup->hasOtherAttachmentDataHold($dataId);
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

    public function isAttachmentDataAndContentPreserved(int $dataId): bool
    {
        if ($this->isAttachmentDataPreserved($dataId))
        {
            return true;
        }
        foreach ($this->db->fetchAll('SELECT attachment_id, content_type, content_id FROM xf_attachment
            WHERE data_id = ? LOCK IN SHARE MODE', $dataId) as $attachment)
        {
            if ($this->isAttachmentPreserved((int)$attachment['attachment_id'], $dataId,
                $attachment['content_type'], (int)$attachment['content_id']))
            {
                return true;
            }
        }
        return false;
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
            if ($this->submissionCleanup)
            {
                $post = $this->db->fetchRow('SELECT user_id, thread_id FROM xf_post
                    WHERE post_id = ? LOCK IN SHARE MODE', $contentId);
                return $post && ($this->isUserPreserved((int)$post['user_id'])
                    || $this->hasParentParticipantHold('thread', (int)$post['thread_id']));
            }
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
            if ($this->submissionCleanup)
            {
                $message = $this->db->fetchRow('SELECT user_id, conversation_id FROM xf_conversation_message
                    WHERE message_id = ? LOCK IN SHARE MODE', $contentId);
                return $message && ($this->isUserPreserved((int)$message['user_id'])
                    || $this->hasParentParticipantHold('conversation', (int)$message['conversation_id']));
            }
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

    public function isContentAndParentPreserved(string $type, int $id): bool
    {
        if ($this->isContentPreserved($type, $id))
        {
            return true;
        }
        if ($type === 'post')
        {
            $parentId = (int)$this->db->fetchOne('SELECT thread_id FROM xf_post WHERE post_id = ? LOCK IN SHARE MODE', $id);
            return $parentId > 0 && $this->hasParentParticipantHold('thread', $parentId);
        }
        if ($type === 'conversation_message')
        {
            $parentId = (int)$this->db->fetchOne('SELECT conversation_id FROM xf_conversation_message
                WHERE message_id = ? LOCK IN SHARE MODE', $id);
            return $parentId > 0 && $this->hasParentParticipantHold('conversation', $parentId);
        }
        return false;
    }

    private function hasParentParticipantHold(string $type, int $id): bool
    {
        if ($this->isContentPreserved($type, $id))
        {
            return true;
        }
        $sources = $type === 'thread'
            ? [['xf_thread', 'user_id', 'thread_id'], ['xf_post', 'user_id', 'thread_id']]
            : [['xf_conversation_master', 'user_id', 'conversation_id'], ['xf_conversation_recipient', 'user_id', 'conversation_id'],
                ['xf_conversation_user', 'owner_user_id', 'conversation_id'], ['xf_conversation_message', 'user_id', 'conversation_id']];
        foreach ($sources as [$table, $column, $parent])
        {
            foreach ($this->db->fetchAllColumn("SELECT DISTINCT $column FROM $table WHERE $parent = ?
                AND $column > 0 LOCK IN SHARE MODE", $id) as $userId)
            {
                if ($this->isUserPreserved((int)$userId))
                {
                    return true;
                }
            }
        }
        return false;
    }

    public function isConversationPreserved(int $conversationId): bool
    {
        if ($conversationId <= 0)
        {
            return false;
        }
        if ($this->isContentPreserved('conversation', $conversationId))
        {
            return true;
        }
        foreach ([['xf_conversation_master', 'user_id'], ['xf_conversation_recipient', 'user_id'],
            ['xf_conversation_user', 'owner_user_id'], ['xf_conversation_message', 'user_id']] as [$table, $column])
        {
            if ($this->exists("SELECT 1 FROM $table AS participant
                INNER JOIN xf_usips_ncmec_incident_user AS incident_user
                    ON incident_user.user_id = participant.$column
                WHERE participant.conversation_id = ? AND participant.$column > 0 LIMIT 1", $conversationId))
            {
                return true;
            }
        }
        if ($this->exists("SELECT 1 FROM xf_conversation_message AS message
            INNER JOIN xf_usips_ncmec_incident_content AS content
                ON content.content_type = 'conversation_message' AND content.content_id = message.message_id
            WHERE message.conversation_id = ? LIMIT 1", $conversationId))
        {
            return true;
        }
        return $this->exists("SELECT 1 FROM xf_conversation_message AS message
            INNER JOIN xf_attachment AS attachment ON attachment.content_type = 'conversation_message'
                AND attachment.content_id = message.message_id
            LEFT JOIN xf_attachment_data AS data ON data.data_id = attachment.data_id
            WHERE message.conversation_id = ? AND (
                data.usips_ncmec_incident_count > 0 OR EXISTS (
                    SELECT 1 FROM xf_usips_ncmec_incident_attachment_data AS incident_data
                    WHERE incident_data.data_id = attachment.data_id
                ) OR EXISTS (
                    SELECT 1 FROM xf_usips_ncmec_incident_content AS content
                    WHERE (content.content_type = 'attachment' AND content.content_id = attachment.attachment_id)
                        OR (content.content_type = 'attachment_data' AND content.content_id = attachment.data_id)
                ) OR EXISTS (
                    SELECT 1 FROM xf_usips_ncmec_incident_user AS incident_user
                    WHERE incident_user.user_id = data.user_id AND data.user_id > 0
                )
            ) LIMIT 1", $conversationId);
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
