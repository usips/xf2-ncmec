<?php

namespace USIPS\NCMEC\Service\Incident;

use USIPS\NCMEC\RecoveryDisposition;
use XF\Service\AbstractService;

class AttachmentManager extends AbstractService
{
    /**
     * Update the incident count for attachment data
     *
     * @param int $dataId
     */
    public function updateIncidentCount($dataId)
    {
        // This may run after an outer transaction has already established a
        // REPEATABLE READ snapshot. Locking reads see the association rows as
        // committed now, which is required when updating the shared counter.
        $count = count($this->db()->fetchAllColumn('SELECT incident_id
            FROM xf_usips_ncmec_incident_attachment_data
            WHERE data_id = ? FOR UPDATE', (int)$dataId));

        $attachmentData = $this->em()->find('XF:AttachmentData', $dataId);
        if ($attachmentData)
        {
            $attachmentData->fastUpdate('usips_ncmec_incident_count', $count);
        }
        else
        {
            $this->db()->update('xf_attachment_data', ['usips_ncmec_incident_count' => $count], 'data_id = ?', (int)$dataId);
        }
    }

    /**
     * Add an attachment to an incident
     *
     * @param int $incidentId
     * @param int $dataId
     * @param int $userId
     * @param string $username
     * @return \USIPS\NCMEC\Entity\IncidentAttachmentData|null
     */
    public function addAttachmentToIncident($incidentId, $dataId, $userId, $username)
    {
        return RecoveryDisposition::withIncidentAssociationTransaction(
            $this->app,
            (int)$incidentId,
            function () use ($incidentId, $dataId, $userId, $username)
            {
                return $this->addAttachmentToIncidentUnlocked($incidentId, $dataId, $userId, $username);
            }
        );
    }

    private function addAttachmentToIncidentUnlocked($incidentId, $dataId, $userId, $username)
    {
        // Use a current read so this remains correct if a caller's outer
        // transaction took its REPEATABLE READ snapshot before the case lock.
        $existing = $this->db()->fetchOne('SELECT data_id
            FROM xf_usips_ncmec_incident_attachment_data
            WHERE incident_id = ? AND data_id = ? FOR UPDATE', [(int)$incidentId, (int)$dataId]);

        if ($existing)
        {
            return null; // Already exists
        }

        $incidentAttachment = $this->em()->create('USIPS\NCMEC:IncidentAttachmentData');
        $incidentAttachment->incident_id = $incidentId;
        $incidentAttachment->data_id = $dataId;
        $incidentAttachment->user_id = $userId;
        $incidentAttachment->username = $username;
        $incidentAttachment->save();

        return $incidentAttachment;
    }

    /**
     * Remove an attachment from an incident
     *
     * @param int $incidentId
     * @param int $dataId
     * @return bool
     */
    public function removeAttachmentFromIncident($incidentId, $dataId)
    {
        return RecoveryDisposition::withIncidentAssociationTransaction(
            $this->app,
            (int)$incidentId,
            function () use ($incidentId, $dataId)
            {
                return $this->removeAttachmentFromIncidentUnlocked($incidentId, $dataId);
            }
        );
    }

    private function removeAttachmentFromIncidentUnlocked($incidentId, $dataId)
    {
        // Hydrate from the current row returned by a locking read. A Finder
        // may reuse a stale transaction snapshot and miss a just-committed row.
        $row = $this->db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_attachment_data
            WHERE incident_id = ? AND data_id = ? FOR UPDATE', [(int)$incidentId, (int)$dataId]);

        if (!$row)
        {
            return false;
        }

        $incidentAttachment = $this->em()->instantiateEntity('USIPS\NCMEC:IncidentAttachmentData', $row);
        $incidentAttachment->delete();
        return true;
    }
}
