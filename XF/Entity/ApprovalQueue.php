<?php

namespace USIPS\NCMEC\XF\Entity;

use XF\Entity\User;
use XF\Mvc\Entity\Entity;

class ApprovalQueue extends XFCP_ApprovalQueue
{
    public function getDefaultActions()
    {
        $actions = parent::getDefaultActions();

        if (!$actions || isset($actions['flag_csam']))
        {
            return $actions;
        }

        $handler = $this->getHandler();
        if (!$handler || !method_exists($handler, 'actionFlagCsam'))
        {
            return $actions;
        }

        $content = $this->getContent();
        if (!$content)
        {
            return $actions;
        }

        $visitor = \XF::visitor();
        if (!$visitor->user_id)
        {
            return $actions;
        }

        $contentOwner = $this->resolveContentOwner($content);
        if ((!$contentOwner || !$contentOwner->user_id) && !$this->hasPseudonymMemberOwner($content))
        {
            return $actions;
        }

        $actions['flag_csam'] = \XF::phrase('report_state.flag_as_csam');

        return $actions;
    }

    /**
     * Pseudonymous posts store user_id=0, so the public-owner check above
     * hides the action. Offer it when the private mapping names a member; the
     * flagger resolves (or placeholders) that owner through the same mapping.
     */
    protected function hasPseudonymMemberOwner(Entity $content): bool
    {
        $post = null;
        if ($content instanceof \XF\Entity\Post)
        {
            $post = $content;
        }
        elseif ($content instanceof \XF\Entity\Thread && $content->first_post_id)
        {
            $post = $content->FirstPost;
            if (!$post instanceof \XF\Entity\Post)
            {
                $post = $this->em()->find('XF:Post', $content->first_post_id);
            }
        }

        if (!$post instanceof \XF\Entity\Post || (int) $post->post_id < 1 || (int) $post->user_id !== 0)
        {
            return false;
        }

        $identityAccess = \USIPS\NCMEC\Util\PseudonymIdentity::identityAccess($this->em()->getDb());
        if (!$identityAccess)
        {
            return false;
        }

        $postId = (int) $post->post_id;
        $owners = $identityAccess->memberOwnerIdsByPostIdForIncidentAssociation([$postId]);
        return (int) ($owners[$postId] ?? 0) > 0;
    }

    protected function resolveContentOwner(Entity $content): ?User
    {
        if ($content instanceof User)
        {
            return $content;
        }

        if (isset($content->User) && $content->User instanceof User)
        {
            return $content->User;
        }

        if ($content->isValidColumn('user_id'))
        {
            $userId = (int) $content->get('user_id');
            if ($userId)
            {
                return $this->em()->find('XF:User', $userId);
            }
        }

        return null;
    }
}
