<?php

namespace USIPS\NCMEC\Exception;

final class FlaggedTombstonedOwner extends \RuntimeException
{
    public const REASON = 'tombstoned_pseudonym_owner';

    private int $incidentId;

    public function __construct(int $incidentId)
    {
        if ($incidentId < 1 || $incidentId > 4294967295)
        {
            throw new \InvalidArgumentException('Incident ID must be an unsigned 32-bit integer.');
        }

        $this->incidentId = $incidentId;

        parent::__construct(
            'The pseudonym owner account no longer exists. Evidence was recorded with a placeholder owner '
            . 'and must be reviewed manually.'
        );
    }

    public function getIncidentId(): int
    {
        return $this->incidentId;
    }
}
