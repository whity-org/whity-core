<?php

declare(strict_types=1);

namespace Whity\Core\Printing;

use Whity\Auth\RoleChecker;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Router;

/**
 * Lets someone who manages printers, and may not print, follow and take back
 * the test page they sent (WHIT-2155). The routes of a print job ask for
 * `printers:print`, and sending a test page asks for `printers:manage`.
 *
 * The routes keep their permission for everything else that reads it, as in
 * {@see \Whity\Core\Document\RecipientDocumentAccess}. This can only say yes, and
 * only for a job of their own; the handler still looks at both.
 */
final class PrintJobAccess
{
    private const PATH = '/api/printing/jobs/{id:\d+}';

    public static function allowOn(Router $router, PrintJobs $jobs, RoleChecker $roles): void
    {
        $manages = static fn (int $profileId, int $tenantId, array $params): bool => $roles->hasPermissionForProfile($profileId, CorePermissions::PRINTERS_MANAGE, $tenantId)
            && ($jobs->find($tenantId, (int) ($params['id'] ?? 0))['profile_id'] ?? null) === $profileId;
        foreach (['GET', 'DELETE'] as $method) {
            $router->allowRecordAccess($method, self::PATH, $manages);
        }
    }
}
