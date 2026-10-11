<?php

namespace USIPS\NCMEC\Entity;

use USIPS\NCMEC\RecoveryDisposition;
use XF\Mvc\Entity\Entity;
use XF\Mvc\Entity\Structure;

/**
 * COLUMNS
 * @property int $incident_id
 * @property string $content_type
 * @property int $content_id
 * @property int $user_id
 * @property string $username
 *
 * GETTERS
 * @property-read Entity|null $content
 *
 * RELATIONS
 * @property-read \USIPS\NCMEC\Entity\Incident $Incident
 * @property-read \XF\Entity\User $User
 */
class IncidentContent extends Entity
{
    protected function _preSave()
    {
        if ($this->Incident && $this->Incident->finalized_on)
        {
            $this->error(\XF::phrase('usips_ncmec_incident_finalized_cannot_delete'));
        }
    }

    protected function _saveToSource()
    {
        RecoveryDisposition::assertIncidentAssociationOpen($this->app(), (int)$this->incident_id);
        return parent::_saveToSource();
    }

    protected function _preDelete()
    {
        if ($this->Incident && $this->Incident->finalized_on)
        {
            $this->error(\XF::phrase('usips_ncmec_incident_finalized_cannot_delete'));
        }
    }

    protected function _deleteFromSource(): int
    {
        try
        {
            RecoveryDisposition::assertIncidentAssociationOpen($this->app(), (int)$this->incident_id);
            return parent::_deleteFromSource();
        }
        catch (\Throwable $e)
        {
            // XF's final Entity::delete() does not catch source-hook failures.
            // Unwind only the level delete() opened (never the caller's own
            // transaction) so a stale entity cannot leak its delete savepoint.
            RecoveryDisposition::abortOwnedWriteLevel($this->db());
            $this->_deleted = false;
            $this->_writeRunning = false;
            $this->_writePending = false;
            $this->em()->detachEntity($this);
            throw $e;
        }
    }

    public static function getStructure(Structure $structure)
    {
        $structure->table = 'xf_usips_ncmec_incident_content';
        $structure->shortName = 'USIPS\NCMEC:IncidentContent';
        $structure->primaryKey = ['incident_id', 'content_type', 'content_id'];
        $structure->columns = [
            'incident_id' => ['type' => self::UINT, 'required' => true],
            'content_type' => ['type' => self::STR, 'maxLength' => 25, 'required' => true],
            'content_id' => ['type' => self::UINT, 'required' => true],
            'user_id' => ['type' => self::UINT, 'required' => true],
            'username' => ['type' => self::STR, 'maxLength' => 50, 'required' => true],
        ];
        $structure->getters = [
            'content' => true,
        ];
        $structure->relations = [
            'Incident' => [
                'entity' => 'USIPS\NCMEC:Incident',
                'type' => self::TO_ONE,
                'conditions' => [['incident_id', '=', '$incident_id']],
                'primary' => true,
            ],
            'User' => [
                'entity' => 'XF:User',
                'type' => self::TO_ONE,
                'conditions' => [['user_id', '=', '$user_id']],
            ],
        ];

        return $structure;
    }

    /**
     * @return Entity|null
     */
    public function getContent()
    {
        $contentType = $this->content_type;
        $contentId = $this->content_id;

        // Handle legacy thread associations - convert to first post
        if ($contentType === 'thread')
        {
            $thread = $this->em()->find('XF:Thread', $contentId);
            if ($thread && $thread->first_post_id)
            {
                $contentType = 'post';
                $contentId = $thread->first_post_id;
            }
        }

        return $this->app()->findByContentType($contentType, $contentId);
    }
}
