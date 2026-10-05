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
    ];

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

    public function run($maxRunTime)
    {
        $result = parent::run($maxRunTime);

        if ($result->result === JobResult::RESULT_COMPLETED && !empty($this->data['failed_user_ids']))
        {
            $failedIds = array_values(array_unique(array_map('intval', $this->data['failed_user_ids'])));
            // The finished pass advanced `start` past the failed ids, so the
            // persisted retry data would skip them on every reattempt. Rewind
            // it to just before the first failure (successes are idempotent)
            // and clear the failure list so a clean retry can complete.
            $retryData = $this->data;
            $retryData['start'] = min($failedIds) - 1;
            $retryData['failed_user_ids'] = [];
            return JobResult::newFailed($this->jobId, $retryData, new \RuntimeException(
                'NCMEC AssociateUser failed for user ids: ' . implode(', ', $failedIds)
            ));
        }

        return $result;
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