<?php

namespace USIPS\NCMEC\Exception;

/** A completed per-item batch had one or more isolated validation failures. */
final class IncidentAssociationBatchFailure extends \RuntimeException
{
    private int $incidentId;

    public function __construct(int $incidentId, string $message)
    {
        $this->incidentId = $incidentId;
        parent::__construct($message);
    }

    public function getIncidentId(): int
    {
        return $this->incidentId;
    }
}
