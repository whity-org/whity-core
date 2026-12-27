<?php

declare(strict_types=1);

namespace Whity\Core\Printing;

use Closure;
use Whity\Auth\RoleChecker;
use Whity\Core\RBAC\CorePermissions;

/**
 * Whether a person may print on a printer now (WHIT-2155, whity-desktop ADR
 * 0011, section 4). Asked when a job is made and again when the computer takes
 * it, so a right taken away in between stops the job.
 *
 * @phpstan-import-type Printer from Printers
 */
final class PrintAccess
{
    public const OFF = 'printing_off';
    public const NO_PERMISSION = 'no_permission';
    public const PRINTER_OFF = 'printer_off';
    public const ROLE = 'role_not_allowed';
    public const PLUGIN = 'plugin_not_allowed';

    /** @param Closure(int): bool $isOn whether the workspace turned printing on */
    public function __construct(private readonly RoleChecker $roles, private readonly Closure $isOn)
    {
    }

    public function isOn(int $tenantId): bool
    {
        return ($this->isOn)($tenantId);
    }

    /**
     * Why not, or null when they may. A test page is an admin's, so it needs
     * the permission to manage printers and not one of the printer's roles.
     *
     * @param Printer $printer
     */
    public function refusal(int $tenantId, int $profileId, array $printer, string $kind, ?string $plugin = null): ?string
    {
        if (!$this->isOn($tenantId)) {
            return self::OFF;
        }
        $test = $kind === PrintJobs::TEST;
        if (!$this->roles->hasPermissionForProfile($profileId, $test ? CorePermissions::PRINTERS_MANAGE : CorePermissions::PRINTERS_PRINT, $tenantId)) {
            return self::NO_PERMISSION;
        }
        if ($printer['tenant_id'] !== $tenantId || $printer['allowed_at'] === null) {
            return self::PRINTER_OFF;
        }
        if ($plugin !== null && !in_array($plugin, $printer['plugins'], true)) {
            return self::PLUGIN;
        }

        return $test || $this->roles->holdsAnyRole($profileId, $tenantId, $printer['role_ids']) ? null : self::ROLE;
    }
}
