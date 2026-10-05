<?php

namespace USIPS\NCMEC\XF\ApprovalQueue;

use XF\Mvc\Entity\Entity;

/**
 * Shared helper for approval queue handlers that expose the Flag as CSAM action.
 */
trait FlagCsamActionTrait
{
    protected function flagContentForNcmec(Entity $content): void
    {
        try
        {
            /** @var \USIPS\NCMEC\Service\Incident\ModeratorFlagger $flagger */
            $flagger = \XF::service('USIPS\\NCMEC:Incident\\ModeratorFlagger', $content);
            $flagger->flag();
        }
        catch (\Throwable $e)
        {
            // Mandatory reporting: leave a distinct operator alert and let the
            // failure reach the moderator; never report a silent success.
            \XF::logException($e, false, 'Failed to flag CSAM content: ');
            throw $e;
        }
    }
}
