<?php

namespace USIPS\NCMEC\XF\Entity;

class ConversationMaster extends XFCP_ConversationMaster
{
    protected function _preDelete()
    {
        parent::_preDelete();

        // Core deletes messages and their attachments in bulk, so their
        // individual entity deletion checks do not run during this cascade.
        if ((new \USIPS\NCMEC\Preservation($this->db()))->isConversationPreserved((int)$this->conversation_id))
        {
            $this->error(\XF::phrase('usips_ncmec_cannot_delete_preservation_required'));
        }
    }
}
