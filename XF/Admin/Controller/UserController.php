<?php

namespace USIPS\NCMEC\XF\Admin\Controller;

use USIPS\NCMEC\Job\AssociateUser;
use USIPS\NCMEC\Util\TimeLimit;
use XF\Searcher\User;

class UserController extends XFCP_UserController
{
    public function actionBatchUpdateConfirm()
    {
        $response = parent::actionBatchUpdateConfirm();

        if ($response instanceof \XF\Mvc\Reply\View)
        {
            $viewParams = $response->getParams();
            // Only list incidents to admins with NCMEC permission. Incidents in
            // a finalized case are left out as well, since they can't be changed.
            $viewParams['nonFinalizedIncidents'] = \XF::visitor()->hasAdminPermission('usips_ncmec')
                ? $this->finder('USIPS\NCMEC:Incident')
                    ->where('finalized_on', null)
                    ->with('Case')
                    ->order('created_date', 'DESC')
                    ->fetch()
                    ->filter(function ($incident) { return !$incident->isClosedToChanges(); })
                : $this->em()->getEmptyCollection();
            $viewParams['timeLimitDefault'] = TimeLimit::getDefaultSeconds();
            $viewParams['timeLimitSelection'] = TimeLimit::normalizeSelection(null);
            $viewParams['timeLimitDefaultDescription'] = TimeLimit::describeDefault();
            $response->setParams($viewParams);
        }

        return $response;
    }

    public function actionBatchUpdateAction()
    {
        $actions = $this->filter('actions', 'array');

        if ($this->request->exists('ncmec_incident') && empty($actions['ncmec_incident']))
        {
            return $this->error(\XF::phrase('usips_ncmec_you_must_confirm_to_proceed'));
        }

        if (!empty($actions['ncmec_incident']))
        {
            $this->assertPostOnly();
            $this->assertAdminPermission('usips_ncmec');

            if ($this->request->exists('user_ids'))
            {
                $userIds = $this->filter('user_ids', 'json-array');
            }
            else
            {
                $criteria = $this->filter('criteria', 'json-array');
                $searcher = $this->searcher(User::class, $criteria);
                $userIds = $searcher->getFinder()->fetch()->pluckNamed('user_id');
            }

            if (!$userIds)
            {
                throw $this->exception($this->error(\XF::phraseDeferred('no_items_matched_your_filter')));
            }

            $incidentId = $this->filter('incident_id', 'uint');
            $timeLimitSelection = $this->filter('time_limit_seconds', 'int');
            $timeLimitSelection = TimeLimit::normalizeSelection($timeLimitSelection);
            $incident = null;

            if ($incidentId)
            {
                $incident = $this->em()->find('USIPS\NCMEC:Incident', $incidentId);
                if (!$incident)
                {
                    // Don't silently create a new incident for a bad ID.
                    return $this->error(\XF::phrase('requested_page_not_found'), 404);
                }
                if ($incident->isClosedToChanges())
                {
                    return $this->error(\XF::phrase('usips_ncmec_incident_finalized_cannot_delete'));
                }
            }

            if (!$incident)
            {
                // Create new incident
                $creator = $this->service('USIPS\NCMEC:Incident\Creator');
                $incident = $creator->createIncident(\XF::visitor()->user_id, \XF::visitor()->username);
            }

            // Enqueue AssociateUser job to handle user association and content/attachment collection
            $uniqueId = 'ncmec_associate_' . $incident->incident_id . '_' . \XF::$time;
            \XF::app()->jobManager()->enqueueUnique($uniqueId, 'USIPS\NCMEC:AssociateUser', [
                'incident_id' => $incident->incident_id,
                'user_ids' => $userIds,
                'time_limit_seconds' => $timeLimitSelection
            ]);

            return $this->redirect(
                $this->buildLink('tools/run-job', null, [
                    'only' => $uniqueId,
                    '_xfRedirect' => $this->buildLink('ncmec-incidents/view', $incident),
                ])
            );
        }

        return parent::actionBatchUpdateAction();
    }
}