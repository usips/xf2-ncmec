<?php

namespace USIPS\NCMEC\Entity;

use XF\Mvc\Entity\Entity;
use XF\Mvc\Entity\Structure;

/** Operator decisions are append-only; they never replace export receipts. */
class RecoveryLog extends Entity
{
    protected function _preSave()
    {
        if (!$this->isInsert())
        {
            throw new \LogicException('NCMEC recovery decisions are immutable.');
        }
    }

    protected function _preDelete()
    {
        throw new \LogicException('NCMEC recovery decisions are immutable.');
    }

    public static function getStructure(Structure $structure)
    {
        $structure->table = 'xf_usips_ncmec_recovery_log';
        $structure->shortName = 'USIPS\NCMEC:RecoveryLog';
        $structure->primaryKey = 'recovery_id';
        $structure->columns = [
            'recovery_id' => ['type' => self::UINT, 'autoIncrement' => true],
            'report_id' => ['type' => self::UINT, 'required' => true],
            'case_id' => ['type' => self::UINT, 'required' => true],
            'ncmec_report_id' => ['type' => self::UINT, 'required' => true],
            'action' => ['type' => self::STR, 'maxLength' => 30, 'required' => true,
                'allowedValues' => ['missing-review', 'verify-files', 'replace-expired']],
            'operator_user_id' => ['type' => self::UINT, 'required' => true],
            'operator_username' => ['type' => self::STR, 'maxLength' => 50, 'required' => true],
            'reason' => ['type' => self::STR, 'maxLength' => 4000, 'required' => true],
            'created_date' => ['type' => self::UINT, 'default' => \XF::$time],
            'review_data' => ['type' => self::JSON_ARRAY, 'required' => true],
        ];
        return $structure;
    }
}
