<?php

namespace USIPS\NCMEC\XF\Entity;

use XF\Mvc\Entity\Structure;

class AttachmentData extends XFCP_AttachmentData
{
    protected function _preDelete()
    {
        parent::_preDelete();

        if ($this->usips_ncmec_incident_count > 0
            || (new \USIPS\NCMEC\Preservation($this->db()))->isAttachmentDataPreserved((int)$this->data_id))
        {
            $this->error(\XF::phrase('usips_ncmec_cannot_delete_preservation_required'));
        }
    }

    public static function getStructure(Structure $structure)
    {
        $structure = parent::getStructure($structure);

        $structure->columns['usips_ncmec_incident_count'] = [
            'type' => self::UINT,
            'default' => 0
        ];

        $structure->relations['Incidents'] = [
            'entity' => 'USIPS\NCMEC:Incident',
            'type' => self::TO_MANY,
            'conditions' => [
                ['data_id', '=', '$data_id']
            ],
            'table' => 'xf_usips_ncmec_incident_attachment_data',
        ];

        return $structure;
    }
}
