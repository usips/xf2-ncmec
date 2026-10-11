<?php

namespace USIPS\NCMEC\Exception;

/**
 * The case is finalizing or submitted, so evidence/membership changes are
 * refused. Printable so admin controllers show a phrased error, not a 500.
 */
class CaseClosedToChanges extends \XF\PrintableException
{
    public function __construct()
    {
        parent::__construct(\XF::phrase('usips_ncmec_case_closed_to_changes'));
    }
}
