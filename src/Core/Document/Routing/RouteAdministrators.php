<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Tenant\WorkspaceOwners;

/**
 * Who looks after what waits on a route: the workspace's owners, and whoever may
 * manage forms (a form) or the workspace's settings (anything else: staff who
 * only send documents on don't choose who approves).
 */
final class RouteAdministrators
{
    /** The permission besides being an owner. */
    public static function permission(bool $form): string
    {
        return $form ? CorePermissions::FORMS_MANAGE : CorePermissions::SETTINGS_WRITE;
    }

    public static function isOne(PDO $db, RoleChecker $roles, int $tenantId, int $profileId, bool $form): bool
    {
        return $roles->hasPermissionForProfile($profileId, self::permission($form), $tenantId)
            || (new WorkspaceOwners($db))->isOwner($tenantId, $profileId);
    }

    public static function isForm(string $subjectType): bool
    {
        return $subjectType === FormSubmissionRouteSubject::TYPE;
    }

    /**
     * Everybody who is one, with access now.
     *
     * @return list<int>
     */
    public static function people(PDO $db, WorkspaceRecipients $recipients, int $tenantId, bool $form): array
    {
        $owners = $db->prepare(
            "SELECT o.profile_id FROM workspace_owners o
              WHERE o.tenant_id = :tenant_id
                AND EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                             WHERE m.tenant_id = o.tenant_id AND m.profile_id = o.profile_id AND m.status = 'active')
              ORDER BY o.profile_id LIMIT 50"
        );
        $owners->execute([':tenant_id' => $tenantId]);

        return array_values(array_unique([
            ...$recipients->profilesHolding($tenantId, self::permission($form)),
            ...array_map(intval(...), $owners->fetchAll(PDO::FETCH_COLUMN)),
        ]));
    }
}
