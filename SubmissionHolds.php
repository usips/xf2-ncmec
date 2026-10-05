<?php

namespace USIPS\NCMEC;

/**
 * Independent legal holds for the narrowly authorized submitted-report cleanup.
 * Call inside the cleanup transaction so these current reads remain locked until
 * its deletes commit. Incident preservation belongs to the caller's own checks.
 */
class SubmissionHolds
{
    /** @var \XF\Db\AbstractAdapter */
    protected $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    public function content(string $contentType, int $contentId): ?string
    {
        return $this->guard($contentId, function () use ($contentType, $contentId)
        {
            return $this->contentHold($contentType, $contentId, $this->configuration());
        });
    }

    public function attachmentData(int $dataId): ?string
    {
        return $this->guard($dataId, function () use ($dataId)
        {
            $data = $this->row('SELECT user_id FROM xf_attachment_data WHERE data_id = ?', $dataId);
            // A previously deleted data row is an ordinary cleanup outcome.
            if (!$data)
            {
                return null;
            }

            $configuration = $this->configuration();
            if (in_array((int) $data['user_id'], $configuration['users'], true))
            {
                return 'litigation_user';
            }
            if ($configuration['users'])
            {
                $identityAccess = $this->pseudonymIdentityAccess();
                $pseudonymOwners = $identityAccess
                    ? $identityAccess->attachmentOwnerIdsForPreservation([$dataId])
                    : [];
                if (array_intersect($configuration['users'], $pseudonymOwners))
                {
                    return 'litigation_user';
                }
            }
            if ($this->report('attachment_data', $dataId))
            {
                return 'report';
            }

            $attachments = $this->rows('SELECT attachment_id, content_type, content_id
                FROM xf_attachment WHERE data_id = ?', $dataId);
            foreach ($attachments as $attachment)
            {
                if ($this->report('attachment', (int) $attachment['attachment_id']))
                {
                    return 'report';
                }
                $hold = $this->attachedContentHold($attachment, $configuration);
                if ($hold !== null)
                {
                    return $hold;
                }
            }
            return null;
        });
    }

    protected function contentHold(string $type, int $id, array $configuration): ?string
    {
        if ($this->report($type, $id))
        {
            return 'report';
        }

        switch ($type)
        {
            case 'user':
                return in_array($id, $configuration['users'], true) ? 'litigation_user' : null;

            case 'thread':
                return $this->threadHold($id, $configuration);

            case 'post':
                $post = $this->row('SELECT user_id, thread_id FROM xf_post WHERE post_id = ?', $id);
                if ($post)
                {
                    if (in_array((int) $post['user_id'], $configuration['users'], true))
                    {
                        return 'litigation_user';
                    }
                    $hold = $this->threadHold((int) $post['thread_id'], $configuration);
                    if ($hold !== null)
                    {
                        return $hold;
                    }
                }
                return $this->dmca('post', $id, $configuration) ? 'dmca' : null;

            case 'conversation':
                return $this->conversationHold($id, $configuration);

            case 'conversation_message':
                $message = $this->row('SELECT user_id, conversation_id FROM xf_conversation_message WHERE message_id = ?', $id);
                if (!$message)
                {
                    return null;
                }
                if (in_array((int) $message['user_id'], $configuration['users'], true))
                {
                    return 'litigation_user';
                }
                return $this->conversationHold((int) $message['conversation_id'], $configuration);

            case 'attachment':
                $attachment = $this->row('SELECT content_type, content_id FROM xf_attachment WHERE attachment_id = ?', $id);
                return $attachment ? $this->attachedContentHold($attachment, $configuration) : null;

            default:
                // Unrecognized content cannot be proved free of legal holds.
                return 'guard_error';
        }
    }

    protected function attachedContentHold(array $attachment, array $configuration): ?string
    {
        $type = $attachment['content_type'];
        $id = (int) $attachment['content_id'];
        if (!is_string($type) || !in_array($type, ['post', 'thread', 'conversation_message', 'conversation', 'user'], true)
            || $id < 1)
        {
            return 'guard_error';
        }

        // A dangling attachment still has evidence, but its deleted owner no
        // longer supplies enough information to rule out author or parent holds.
        $sources = [
            'post' => ['xf_post', 'post_id', 'thread_id', 'xf_thread', 'thread_id'],
            'thread' => ['xf_thread', 'thread_id'],
            'conversation_message' => ['xf_conversation_message', 'message_id', 'conversation_id', 'xf_conversation_master', 'conversation_id'],
            'conversation' => ['xf_conversation_master', 'conversation_id'],
            'user' => ['xf_user', 'user_id'],
        ];
        $source = $sources[$type];
        $column = $source[2] ?? $source[1];
        $content = $this->row("SELECT {$column} FROM {$source[0]} WHERE {$source[1]} = ?", $id);
        if (!$content)
        {
            return 'guard_error';
        }
        if (isset($source[2]) && ((int) $content[$column] < 1
            || !$this->exists("SELECT 1 FROM {$source[3]} WHERE {$source[4]} = ? LIMIT 1", (int) $content[$column])))
        {
            return 'guard_error';
        }
        return $this->contentHold($type, $id, $configuration);
    }

    protected function threadHold(int $id, array $configuration): ?string
    {
        if ($id < 1)
        {
            return 'guard_error';
        }
        if (in_array($id, $configuration['threads'], true))
        {
            return 'litigation_thread';
        }
        $users = $configuration['users'];
        if ($users)
        {
            if ($this->exists('SELECT 1 FROM xf_thread WHERE thread_id = ? AND user_id IN ('
                    . $this->placeholders($users) . ') LIMIT 1', array_merge([$id], $users))
                || $this->exists('SELECT 1 FROM xf_post WHERE thread_id = ? AND user_id IN ('
                    . $this->placeholders($users) . ') LIMIT 1', array_merge([$id], $users)))
            {
                return 'litigation_user';
            }

            if ($this->exists('SELECT 1 FROM xf_post AS post
                INNER JOIN xf_attachment AS attachment
                    ON attachment.content_type = \'post\' AND attachment.content_id = post.post_id
                INNER JOIN xf_attachment_data AS data ON data.data_id = attachment.data_id
                WHERE post.thread_id = ? AND data.user_id IN (' . $this->placeholders($users) . ') LIMIT 1',
                array_merge([$id], $users)))
            {
                return 'litigation_user';
            }

            $identityAccess = $this->pseudonymIdentityAccess();
            $pseudonymOwners = $identityAccess
                ? $identityAccess->memberOwnerIdsForThreadPreservation($id)
                : [];
            if (array_intersect($users, $pseudonymOwners))
            {
                return 'litigation_user';
            }

            if ($identityAccess)
            {
                $dataIds = $this->db->fetchAllColumn('SELECT DISTINCT attachment.data_id
                    FROM xf_post AS post
                    INNER JOIN xf_attachment AS attachment
                        ON attachment.content_type = \'post\' AND attachment.content_id = post.post_id
                    WHERE post.thread_id = ? LOCK IN SHARE MODE', $id);
                if ($dataIds && array_intersect($users,
                    $identityAccess->attachmentOwnerIdsForPreservation(array_map('intval', $dataIds))))
                {
                    return 'litigation_user';
                }
            }
        }
        if ($this->report('thread', $id)
            || $this->exists("SELECT 1 FROM xf_report AS report
                INNER JOIN xf_post AS post ON report.content_type = 'post' AND report.content_id = post.post_id
                WHERE post.thread_id = ? AND report.report_state IN ('open', 'assigned') LIMIT 1", $id))
        {
            return 'report';
        }
        if ($configuration['dmca'] && $this->exists("SELECT 1 FROM xf_hb_dmca_content AS held
            LEFT JOIN xf_hb_dmca_claim AS claim ON claim.dmca_id = held.dmca_id
            INNER JOIN xf_post AS post ON held.content_type = 'post' AND held.content_id = post.post_id
            WHERE post.thread_id = ?
                AND (claim.dmca_id IS NULL OR claim.status IS NULL OR claim.status NOT IN ('restored', 'resolved_visible')) LIMIT 1", $id))
        {
            return 'dmca';
        }
        return null;
    }

    protected function conversationHold(int $id, array $configuration): ?string
    {
        if ($id < 1)
        {
            return 'guard_error';
        }
        $users = $configuration['users'];
        if ($users && ($this->exists('SELECT 1 FROM xf_conversation_master WHERE conversation_id = ? AND user_id IN ('
                . $this->placeholders($users) . ') LIMIT 1', array_merge([$id], $users))
            || $this->exists('SELECT 1 FROM xf_conversation_recipient WHERE conversation_id = ? AND user_id IN ('
                . $this->placeholders($users) . ') LIMIT 1', array_merge([$id], $users))
            || $this->exists('SELECT 1 FROM xf_conversation_message WHERE conversation_id = ? AND user_id IN ('
                . $this->placeholders($users) . ') LIMIT 1', array_merge([$id], $users))))
        {
            return 'litigation_user';
        }
        if ($users)
        {
            if ($this->exists('SELECT 1 FROM xf_conversation_message AS message
                INNER JOIN xf_attachment AS attachment
                    ON attachment.content_type = \'conversation_message\' AND attachment.content_id = message.message_id
                INNER JOIN xf_attachment_data AS data ON data.data_id = attachment.data_id
                WHERE message.conversation_id = ? AND data.user_id IN (' . $this->placeholders($users) . ') LIMIT 1',
                array_merge([$id], $users)))
            {
                return 'litigation_user';
            }

            $identityAccess = $this->pseudonymIdentityAccess();
            if ($identityAccess)
            {
                $dataIds = $this->db->fetchAllColumn('SELECT DISTINCT attachment.data_id
                    FROM xf_conversation_message AS message
                    INNER JOIN xf_attachment AS attachment
                        ON attachment.content_type = \'conversation_message\' AND attachment.content_id = message.message_id
                    WHERE message.conversation_id = ? LOCK IN SHARE MODE', $id);
                if ($dataIds && array_intersect($users,
                    $identityAccess->attachmentOwnerIdsForPreservation(array_map('intval', $dataIds))))
                {
                    return 'litigation_user';
                }
            }
        }
        if ($this->report('conversation', $id)
            || $this->exists("SELECT 1 FROM xf_report AS report
                INNER JOIN xf_conversation_message AS message
                    ON report.content_type = 'conversation_message' AND report.content_id = message.message_id
                WHERE message.conversation_id = ? AND report.report_state IN ('open', 'assigned') LIMIT 1", $id))
        {
            return 'report';
        }
        return null;
    }

    protected function report(string $type, int $id): bool
    {
        return $this->exists("SELECT 1 FROM xf_report WHERE content_type = ? AND content_id = ?
            AND report_state IN ('open', 'assigned') LIMIT 1", [$type, $id]);
    }

    protected function dmca(string $type, int $id, array $configuration): bool
    {
        return $configuration['dmca'] && $this->exists("SELECT 1 FROM xf_hb_dmca_content AS held
            LEFT JOIN xf_hb_dmca_claim AS claim ON claim.dmca_id = held.dmca_id
            WHERE held.content_type = ? AND held.content_id = ?
                AND (claim.dmca_id IS NULL OR claim.status IS NULL OR claim.status NOT IN ('restored', 'resolved_visible')) LIMIT 1", [$type, $id]);
    }

    protected function configuration(): array
    {
        // Misc keeps this core-owned marker through uninstall, and deliberately
        // disables deletion until the old holds are restored and reviewed. A
        // malformed or stale payload must never make its marker ineffective.
        if ($this->exists('SELECT 1 FROM xf_data_registry WHERE data_key = ? LIMIT 1', 'hbPruneLitigationBackup'))
        {
            throw new \RuntimeException('Retained litigation configuration requires recovery.');
        }
        $miscInstalled = $this->exists('SELECT 1 FROM xf_addon WHERE addon_id = ? LIMIT 1', 'HappyBoard/Misc');
        return [
            'threads' => $this->optionIds('hbLitigationThreadIds', $miscInstalled),
            'users' => $this->optionIds('hbLitigationUserIds', $miscInstalled),
            'dmca' => $this->hasDmcaSchema(),
        ];
    }

    protected function optionIds(string $name, bool $required): array
    {
        $row = $this->row('SELECT option_value FROM xf_option WHERE option_id = ?', $name);
        if (!$row)
        {
            if ($required)
            {
                throw new \UnexpectedValueException('Required litigation option is missing.');
            }
            return [];
        }
        $value = $row['option_value'];
        if (!is_string($value))
        {
            throw new \UnexpectedValueException('Invalid litigation option.');
        }

        $ids = [];
        foreach (preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) as $token)
        {
            $normalized = ltrim($token, '0');
            if (!preg_match('/\A[0-9]+\z/D', $token) || strlen($normalized) > 10
                || (strlen($normalized) === 10 && strcmp($normalized, '4294967295') > 0))
            {
                throw new \UnexpectedValueException('Invalid litigation identifier.');
            }
            if ($normalized !== '')
            {
                $ids[] = (int) $normalized;
            }
        }
        return array_values(array_unique($ids));
    }

    protected function hasDmcaSchema(): bool
    {
        $installed = $this->exists('SELECT 1 FROM xf_addon WHERE addon_id = ? LIMIT 1', 'HappyBoard/Censorship');
        $schema = $this->db->getSchemaManager();
        $content = $schema->tableExists('xf_hb_dmca_content');
        $claim = $schema->tableExists('xf_hb_dmca_claim');
        $document = $schema->tableExists('xf_hb_dmca_document');
        if (!$installed && !$content && !$claim && !$document)
        {
            return false;
        }
        if (!$content || !$claim || ($installed && !$document))
        {
            throw new \RuntimeException('Incomplete DMCA preservation schema.');
        }
        foreach ([
            'xf_hb_dmca_content' => ['dmca_id', 'content_type', 'content_id'],
            'xf_hb_dmca_claim' => ['dmca_id', 'status'],
        ] as $table => $columns)
        {
            foreach ($columns as $column)
            {
                if (!$schema->columnExists($table, $column))
                {
                    throw new \RuntimeException('Incomplete DMCA preservation columns.');
                }
            }
        }
        return true;
    }

    protected function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    protected function pseudonymIdentityAccess()
    {
        return \USIPS\NCMEC\Util\PseudonymIdentity::identityAccess($this->db);
    }

    protected function exists(string $sql, $params): bool
    {
        return (bool) $this->db->fetchOne($sql . ' LOCK IN SHARE MODE', $params);
    }

    protected function row(string $sql, $params)
    {
        return $this->db->fetchRow($sql . ' LOCK IN SHARE MODE', $params);
    }

    protected function rows(string $sql, $params): array
    {
        return $this->db->fetchAll($sql . ' LOCK IN SHARE MODE', $params);
    }

    protected function guard(int $id, callable $callback): ?string
    {
        if ($id < 1)
        {
            return 'guard_error';
        }
        try
        {
            return $callback();
        }
        catch (\Throwable $e)
        {
            return 'guard_error';
        }
    }
}
