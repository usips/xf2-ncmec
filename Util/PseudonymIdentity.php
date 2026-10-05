<?php

namespace USIPS\NCMEC\Util;

/**
 * Resolve the GuestPosts pseudonym IdentityAccess service when available.
 *
 * The integration stays optional: no GuestPosts means public attribution only.
 * An installed GuestPosts that predates the incident-association API must fail
 * closed, because silently skipping private attribution would record
 * incomplete evidence or let a preservation check miss a held identity.
 */
class PseudonymIdentity
{
    /** GuestPosts 1.4.0, the first version with the incident-association API. */
    private const MIN_GUEST_POSTS_VERSION_ID = 9;

    /** IdentityAccess methods NCMEC calls, all introduced by GuestPosts 1.4.0. */
    private const REQUIRED_METHODS = [
        'attachmentDataIdsForMemberIncidentSelection',
        'attachmentDataIdsForMemberPreservation',
        'attachmentDataIdsForPreservedMembers',
        'attachmentOwnerIdsByDataIdForIncidentAssociation',
        'attachmentOwnerIdsForPreservation',
        'memberOwnerIdsByPostIdForIncidentAssociation',
        'memberOwnerIdsForPreservation',
        'memberOwnerIdsForThreadPreservation',
        'postIdsForMemberPreservation',
    ];

    /**
     * @param \XF\Db\AbstractAdapter $db
     * @return \HappyBoard\GuestPosts\Service\Pseudonym\IdentityAccess|null
     */
    public static function identityAccess($db)
    {
        // A locking read matches the preservation callers' current-read
        // convention and is a plain no-op lock for the autocommit callers.
        if (!$db->fetchOne('SELECT 1 FROM xf_addon WHERE addon_id = ? LOCK IN SHARE MODE', 'HappyBoard/GuestPosts'))
        {
            return null;
        }

        $versionId = (int) $db->fetchOne('SELECT version_id FROM xf_addon WHERE addon_id = ?', 'HappyBoard/GuestPosts');
        if ($versionId < self::MIN_GUEST_POSTS_VERSION_ID)
        {
            throw new \RuntimeException(
                'HappyBoard/GuestPosts 1.4.0 (version_id ' . self::MIN_GUEST_POSTS_VERSION_ID
                . ') or newer is required for NCMEC pseudonym attribution; found version_id '
                . $versionId . '. Upgrade GuestPosts before relying on NCMEC attribution.'
            );
        }

        $class = 'HappyBoard\\GuestPosts\\Service\\Pseudonym\\IdentityAccess';
        if (!class_exists($class))
        {
            throw new \RuntimeException(
                'HappyBoard/GuestPosts is installed without the pseudonym IdentityAccess service; '
                . 'upgrade GuestPosts before relying on NCMEC attribution.'
            );
        }

        $service = \XF::service('HappyBoard\\GuestPosts:Pseudonym\\IdentityAccess');
        foreach (self::REQUIRED_METHODS as $method)
        {
            if (!method_exists($service, $method))
            {
                throw new \RuntimeException(
                    'HappyBoard/GuestPosts is installed without the pseudonym incident API ('
                    . $class . '::' . $method . '); upgrade GuestPosts before relying on NCMEC attribution.'
                );
            }
        }

        return $service;
    }
}
