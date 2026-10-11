<?php

namespace USIPS\NCMEC\Job;

use XF\Job\AbstractJob;
use XF\Job\JobResult;

class AssociateContent extends AbstractJob
{
    protected $defaultData = [
        'incident_id' => 0,
        'content_items' => [], // Flexible: array of [content_type, content_id], or ['content_type' => [content_ids]], or iterable content objects
        'time_limit_seconds' => 0,
    ];

    public function run($maxRunTime)
    {
        $incidentId = $this->data['incident_id'];
        $contentItems = $this->data['content_items'];

        if (!$incidentId || empty($contentItems))
        {
            return $this->complete();
        }

        $app = \XF::app();
        $creator = $app->service('USIPS\NCMEC:Incident\Creator');
        $incident = $app->find('USIPS\NCMEC:Incident', $incidentId);
        if (!$incident)
        {
            return $this->complete();
        }

        $creator->setIncident($incident);

        try {
            $creator->associateContentCascade($contentItems);
        } catch (\Throwable $e) {
            // A partially recorded batch must surface as a failed job, never a
            // silent completion. Keep the failed-job diagnostic generic because
            // XF persists its Exception text outside the request log redactor.
            \XF::logException($e, false, 'NCMEC AssociateContent job failed: ');
            return JobResult::newFailed($this->jobId, $this->data,
                new \RuntimeException('NCMEC content association failed. Retry after review.'));
        }

        return $this->complete();
    }

    public function getStatusMessage()
    {
        return \XF::phrase('usips_ncmec_associating_content_with_incident');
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
