<?php

namespace USIPS\NCMEC\Job;

use USIPS\NCMEC\Util\TimeLimit;
use XF\Job\AbstractRebuildJob;
use XF\Job\JobResult;

class AssociateUser extends AbstractRebuildJob
{
    /** @var \USIPS\NCMEC\Service\UserPromotion|null */
    protected $userPromotionService = null;

    protected $defaultData = [
        'incident_id' => 0,
        'user_ids' => [], // Array of user IDs to associate
        'time_limit_seconds' => -1,
        'failed_user_ids' => [],
        'start' => 0, // Required by XF\Job\AbstractRebuildJob status rendering.
        'resolve_users_from_content' => false,
        'content_items' => [],
        'content_owner_cursor' => null,
        'had_content_owner_failure' => false,
    ];

    public function run($maxRunTime)
    {
        if (!empty($this->data['resolve_users_from_content']))
        {
            return $this->runContentOwnerAssociations($maxRunTime);
        }

        $result = parent::run($maxRunTime);

        if ($result->result === JobResult::RESULT_COMPLETED && !empty($this->data['failed_user_ids']))
        {
            $failedIds = array_values(array_unique(array_map('intval', $this->data['failed_user_ids'])));
            // Explicit user-association jobs retain their original retry
            // behavior. Flag-created jobs use reference mode above and never
            // serialize owner IDs into their retry payload or error text.
            $retryData = $this->data;
            $retryData['start'] = min($failedIds) - 1;
            $retryData['failed_user_ids'] = [];
            return JobResult::newFailed($this->jobId, $retryData, new \RuntimeException(
                'NCMEC AssociateUser failed for user ids: ' . implode(', ', $failedIds)
            ));
        }

        return $result;
    }

    /**
     * Flag-created jobs resolve owner IDs from the incident's persisted content
     * references at run time. This keeps those IDs out of queued, resumed, and
     * failed job data while preserving the existing explicit-ID job contract.
     */
    protected function runContentOwnerAssociations(float $maxRunTime): JobResult
    {
        $incidentId = (int) ($this->data['incident_id'] ?? 0);
        $references = $this->normalizeContentReferences($this->data['content_items'] ?? []);

        // Rebuild this reference-mode payload from an explicit allowlist before
        // any resume/failure result can persist it. In particular, never copy
        // legacy start offsets, explicit user IDs, or unknown owner fields.
        $timeLimit = TimeLimit::normalizeSelection(
            isset($this->data['time_limit_seconds']) ? (int) $this->data['time_limit_seconds'] : null
        );
        $cursor = $this->normalizeContentCursor($this->data['content_owner_cursor'] ?? null, $references);
        $hadFailure = !empty($this->data['had_content_owner_failure']);
        $this->data = [
            'incident_id' => $incidentId,
            'user_ids' => [],
            'time_limit_seconds' => $timeLimit,
            'failed_user_ids' => [],
            // AbstractRebuildJob::resume() calls getStatusMessage(), which
            // reads this field even though reference-mode progress uses the
            // public content cursor below. Never preserve an input value here.
            'start' => 0,
            'resolve_users_from_content' => true,
            'content_items' => $references,
            'content_owner_cursor' => $cursor,
            'had_content_owner_failure' => $hadFailure,
        ];

        if (!$incidentId || !$this->app->find('USIPS\\NCMEC:Incident', $incidentId))
        {
            return $this->complete();
        }

        if (!$references)
        {
            return $this->contentOwnerFailure('NCMEC owner association job has no incident content references.');
        }

        $started = microtime(true);
        $pendingReferences = array_values(array_filter($references, function (array $reference) use ($cursor): bool {
            return $cursor === null || $this->compareContentReferences($reference, $cursor) > 0;
        }));
        if (!$pendingReferences)
        {
            if (!empty($this->data['had_content_owner_failure']))
            {
                return $this->contentOwnerFailure(
                    'NCMEC could not complete owner association for one or more incident content references. Retry after review.'
                );
            }

            return $this->complete();
        }

        $creator = $this->app->service('USIPS\\NCMEC:Incident\\Creator');
        $incident = $this->app->find('USIPS\\NCMEC:Incident', $incidentId);
        if (!$incident)
        {
            return $this->complete();
        }
        $creator->setIncident($incident);
        $timeLimitSeconds = TimeLimit::resolve($this->data['time_limit_seconds'] ?? null);
        $processedOwners = [];

        // Advance strictly through the public references. Owner IDs are held
        // only for the current run, so an interleaved A/B/A sequence cannot
        // move the cursor past a reference that was never visited. A resumed
        // chunk may repeat an owner cascade; those operations are idempotent.
        foreach ($pendingReferences as $index => $reference)
        {
            $this->data['content_owner_cursor'] = $reference;
            $userId = $this->resolveContentOwnerId($incidentId, $reference);

            if ($userId < 1)
            {
                $this->data['had_content_owner_failure'] = true;
                \XF::logError('NCMEC AssociateUser could not resolve owner for incident #'
                    . $incidentId . ', content ' . $reference['content_type'] . ' #'
                    . $reference['content_id'] . '.');
            }
            elseif (!isset($processedOwners[$userId]))
            {
                $processedOwners[$userId] = true;
                try
                {
                    $creator->associateUserCascade($userId, $timeLimitSeconds);
                }
                catch (\Throwable $e)
                {
                    $this->data['had_content_owner_failure'] = true;
                    \XF::logError('NCMEC AssociateUser content-owner cascade failed for incident #'
                        . $incidentId . ', content ' . $reference['content_type'] . ' #'
                        . $reference['content_id'] . ' (' . get_class($e) . ').');
                }
            }

            if (microtime(true) - $started >= $maxRunTime && $index < count($pendingReferences) - 1)
            {
                return $this->resume();
            }
        }

        if (!empty($this->data['had_content_owner_failure']))
        {
            return $this->contentOwnerFailure(
                'NCMEC could not complete owner association for one or more incident content references. Retry after review.'
            );
        }

        return $this->complete();
    }

    private function normalizeContentReferences(array $references): array
    {
        $normalized = [];
        foreach ($references as $reference)
        {
            if (!is_array($reference) || empty($reference['content_type']) || (int) ($reference['content_id'] ?? 0) < 1)
            {
                continue;
            }

            $contentType = (string) $reference['content_type'];
            $contentId = (int) $reference['content_id'];
            $normalized[$contentType . ':' . $contentId] = [
                'content_type' => $contentType,
                'content_id' => $contentId,
            ];
        }

        $normalized = array_values($normalized);
        usort($normalized, function (array $left, array $right): int {
            $typeOrder = strcmp($left['content_type'], $right['content_type']);
            if ($typeOrder !== 0)
            {
                return $typeOrder;
            }

            return $left['content_id'] <=> $right['content_id'];
        });

        return $normalized;
    }

    /** @return int A runtime-only owner id from the persisted incident row. */
    private function resolveContentOwnerId(int $incidentId, array $reference): int
    {
        return (int) $this->app->db()->fetchOne('SELECT user_id FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?',
            [$incidentId, $reference['content_type'], $reference['content_id']]);
    }

    private function normalizeContentCursor($cursor, array $references): ?array
    {
        if (!is_array($cursor) || empty($cursor['content_type']) || (int) ($cursor['content_id'] ?? 0) < 1)
        {
            return null;
        }

        $normalized = [
            'content_type' => (string) $cursor['content_type'],
            'content_id' => (int) $cursor['content_id'],
        ];
        foreach ($references as $reference)
        {
            if ($this->compareContentReferences($reference, $normalized) === 0)
            {
                return $normalized;
            }
        }

        return null;
    }

    private function compareContentReferences(array $left, array $right): int
    {
        $typeOrder = strcmp($left['content_type'], $right['content_type']);
        if ($typeOrder !== 0)
        {
            return $typeOrder;
        }

        return $left['content_id'] <=> $right['content_id'];
    }

    private function contentOwnerFailure(string $message): JobResult
    {
        $this->data['content_owner_cursor'] = null;
        $this->data['had_content_owner_failure'] = false;
        return JobResult::newFailed($this->jobId, $this->data, new \RuntimeException($message));
    }

    protected function getNextIds($start, $batch)
    {
        $userIds = $this->data['user_ids'];
        
        // Find the next batch of user IDs starting from $start
        $remainingIds = array_filter($userIds, function($id) use ($start) {
            return $id > $start;
        });
        
        sort($remainingIds);
        
        return array_slice($remainingIds, 0, $batch);
    }

    protected function rebuildById($id)
    {
        $incidentId = $this->data['incident_id'];
        $timeLimitSeconds = TimeLimit::resolve($this->data['time_limit_seconds'] ?? null);

        if (!$incidentId)
        {
            return;
        }

        $app = \XF::app();
        $creator = $app->service('USIPS\NCMEC:Incident\Creator');
        $incident = $app->find('USIPS\NCMEC:Incident', $incidentId);
        if (!$incident)
        {
            return;
        }

        $creator->setIncident($incident);

        try {
            $creator->associateUserCascade($id, $timeLimitSeconds);
        } catch (\Throwable $e) {
            // Isolate the failing user so the rest of the batch still runs; the
            // collected IDs turn the final result into a visible failure.
            \XF::logException($e, false, 'NCMEC AssociateUser job failed for user ' . $id . ': ');
            $this->data['failed_user_ids'][] = (int) $id;
        }
    }

    protected function getUserPromotionService()
    {
        if ($this->userPromotionService === null)
        {
            $this->userPromotionService = $this->app->service('USIPS\\NCMEC:UserPromotion');
        }

        return $this->userPromotionService;
    }

    protected function getStatusType()
    {
        return \XF::phrase('users');
    }

    public function canCancel()
    {
        return true;
    }

    public function canTriggerByChoice()
    {
        return false;
    }
}
