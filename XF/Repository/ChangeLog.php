<?php

namespace USIPS\NCMEC\XF\Repository;

class ChangeLog extends XFCP_ChangeLog
{
    protected function getChangeLogPreservedUserSubqueries(): array
    {
        $subqueries = parent::getChangeLogPreservedUserSubqueries();

        $subqueries[] = "SELECT DISTINCT iu.user_id
            FROM xf_usips_ncmec_incident_user AS iu
            WHERE iu.user_id > 0";

        return $subqueries;
    }
}
