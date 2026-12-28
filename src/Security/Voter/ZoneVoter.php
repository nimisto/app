<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Authorization for a single DNS zone, the subject being a `user_domains` row.
 * ZONE_ACCESS grants when the user owns the zone; ZONE_EDIT additionally
 * requires the zone to be active. A token with
 * ROLE_ADMIN passes both unconditionally. Used by
 * the DNS panel controllers via denyAccessUnlessGranted() / isGranted().
 *
 * @see \App\Controller\Dns\ZoneController the main caller
 * @see \App\Controller\Dns\RecordController gates record CRUD on the zone
 *
 * @extends Voter<string, array<string, mixed>>
 */
class ZoneVoter extends Voter
{
    /** Owner (or admin) may view the zone. */
    public const ACCESS = 'ZONE_ACCESS';
    /** Owner (or admin) may modify the zone, and the zone must be active. */
    public const EDIT = 'ZONE_EDIT';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::ACCESS, self::EDIT], true)
            && is_array($subject)
            && isset($subject['user_id']);
    }

    /**
     * @param array<string, mixed> $subject
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (!$user instanceof User) {
            return false;
        }

        // The token, not the account: an administrator's API key without the `admin` scope has no ROLE_ADMIN.
        if (in_array('ROLE_ADMIN', $token->getRoleNames(), true)) {
            return true;
        }

        $ownsZone = (int) $subject['user_id'] === $user->getId();

        if ($attribute === self::ACCESS) {
            return $ownsZone;
        }

        // ZONE_EDIT: user must own the zone AND zone must be active
        return $ownsZone && ($subject['status'] ?? 'active') === 'active';
    }
}
