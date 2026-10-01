<?php

namespace USIPS\NCMEC\XF\Repository;

class Ip extends XFCP_Ip
{
    protected function getIpPreservedUserSubqueries(): array
    {
        $subqueries = parent::getIpPreservedUserSubqueries();

        $subqueries[] = "SELECT DISTINCT iu.user_id
            FROM xf_usips_ncmec_incident_user AS iu
            WHERE iu.user_id > 0";

        return $subqueries;
    }
}
