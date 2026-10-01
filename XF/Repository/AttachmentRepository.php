<?php

namespace USIPS\NCMEC\XF\Repository;

class AttachmentRepository extends XFCP_AttachmentRepository
{
    public function deleteUnusedAttachmentData()
    {
        // Exclude evidence before applying the batch limit. Otherwise protected
        // data fills the oldest batch and prevents unrelated cleanup forever.
        $dataIds = (new \USIPS\NCMEC\Preservation($this->db()))->getUnusedAttachmentDataIds();

        foreach ($dataIds AS $dataId)
        {
            $data = $this->em->find('XF:AttachmentData', $dataId);
            if ($data)
            {
                // The entity guard rechecks current evidence. A hold created
                // after selection should skip this row, not abort the cron.
                $data->delete(false);
            }
        }
    }
}
