<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Core\Contacts\ContactRejectedException;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryRejectedException;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Catalogue\CatalogueRejected;

/**
 * What the catalogue's host services share (WHIT-1578): the call's workspace,
 * the acting person's right to change the menu, and core's refusals turned
 * into the SDK's {@see CatalogueRejected}.
 */
final class HostCatalogueCalls
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /**
     * @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace
     * @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly \Closure $hasPermission,
        ?\Closure $workspace = null,
    ) {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function tenant(): int
    {
        $id = ($this->workspace)();
        if ($id === null || $id <= 0) {
            throw new CatalogueRejected('The catalogue needs a workspace, and this call has none.', 403, null, CatalogueRejected::NO_WORKSPACE);
        }

        return $id;
    }

    /** Refuses unless the person is an active member here who holds `catalogue:write`. */
    public function mayWrite(int $tenantId, int $profileId): void
    {
        // 'service': a service account, such as the one a plugin's job acts as (WHIT-1592).
        $member = $this->db->one(
            "SELECT 1 AS hit FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status IN ('active', 'service')",
            [':tenant_id' => $tenantId, ':profile_id' => $profileId]
        ) !== null;
        if (!$member || !($this->hasPermission)($profileId, CorePermissions::CATALOGUE_WRITE, $tenantId)) {
            throw new CatalogueRejected('That person can\'t change what is sold here (' . CorePermissions::CATALOGUE_WRITE . ').', 403, null, CatalogueRejected::FORBIDDEN);
        }
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function run(callable $work): mixed
    {
        try {
            return $work();
        } catch (CatalogueRejectedException | InventoryRejectedException | ContactRejectedException $e) {
            $field = $e->extra['field'] ?? null;

            throw new CatalogueRejected($e->clientMessage, $e->status, is_string($field) ? $field : null, match ($e->status) {
                403 => CatalogueRejected::FORBIDDEN,
                404 => CatalogueRejected::NOT_FOUND,
                default => CatalogueRejected::INVALID,
            });
        }
    }
}
