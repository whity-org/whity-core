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
    public static function people(WorkspaceRecipients $recipients, int $tenantId, bool $form): array
    {
        return $recipients->ownersAndHolding($tenantId, self::permission($form));
    }
}
