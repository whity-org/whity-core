<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use Whity\Core\RBAC\RoleGrantGuard;
use Whity\Core\Response;
use Whity\Core\Tenant\WorkspaceOwners;

/**
 * Who may help somebody back into their account (WHIT-1781): an administrator
 * may approve a two-step reset or a waiting password reset only for a person
 * who has no access the administrator doesn't have. It is the rule that already
 * decides who may change somebody's account in Users, so owning the workspace
 * counts as access too.
 *
 * The platform workspace is outside the rule. It is where a request goes when
 * nobody in the workspace may approve it, so there is always somebody who can
 * help, also where one administrator runs everything alone.
 *
 * Rejecting a request, or sending a reset link to the person's own address, is
 * not covered: neither gives anybody a way in.
 */
final class RecoveryAccessRule
{
    /** The machine-readable reason the screens translate. */
    public const REASON = 'person_has_more_access';

    private const SYSTEM_TENANT_ID = 0;

    public function __construct(private readonly RoleGrantGuard $guard, private readonly WorkspaceOwners $owners)
    {
    }

    public function mayHelp(int $adminId, int $tenantId, int $personId): bool
    {
        // Your own request is refused elsewhere, with its own words.
        if ($tenantId === self::SYSTEM_TENANT_ID || $adminId === $personId) {
            return true;
        }
        if ($this->owners->isOwner($tenantId, $personId) && !$this->owners->isOwner($tenantId, $adminId)) {
            return false;
        }

        return $this->guard->profileNotHeld($adminId, $tenantId, $personId) === [];
    }

    /** Says who can help, and names no permission: the administrator needs a person, not a slug. */
    public static function refusal(): Response
    {
        return Response::error(
            'This person has access you don\'t have, so you can\'t approve this. An administrator with the same access can, or the people who run this Whity site.',
            403,
            ['reason' => self::REASON],
        );
    }
}
