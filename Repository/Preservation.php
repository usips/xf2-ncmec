<?php

namespace USIPS\NCMEC\Repository;

use XF\Mvc\Entity\Repository;

class Preservation extends Repository
{
    /**
     * Check current source associations, including unsubmitted incidents.
     */
    public function isUserPreserved($userId)
    {
        return \USIPS\NCMEC\Listener::isUserPreserved($userId);
    }

    public function getPreservedUserIds()
    {
        return $this->db()->fetchAllColumn("
            SELECT DISTINCT iu.user_id
            FROM xf_usips_ncmec_incident_user AS iu
            WHERE iu.user_id > 0 LOCK IN SHARE MODE
        ");
    }
}
