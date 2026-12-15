<?php

declare(strict_types=1);

namespace Whity\Core\Crm\Host;

use Whity\Core\Crm\CrmRejectedException;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Crm\CrmRejected;

/**
 * What the pipeline's host services share (SDK 1.179, WHIT-1451):
 *
 * - THE WORKSPACE is the one the call runs in ({@see TenantContext}), read on
 *   every call and never kept. None, or the system workspace, refuses with
 *   `no_workspace`.
 * - WRITES act as a person who is in that workspace and holds the
 *   permission, seeing deals as the API would show them to that person.
 * - REFUSALS from core become the SDK's {@see CrmRejected} with a stable reason.
 */
final class HostCrmGuard
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /**
     * @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace
     * @param \Closure(int): bool $ownDealsOnly whether the workspace's switch is on
     * @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly \Closure $hasPermission,
        private readonly \Closure $ownDealsOnly,
        ?\Closure $workspace = null,
    ) {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    /** @throws CrmRejected */
    public function workspace(): int
    {
        $id = ($this->workspace)();
        if ($id === null || $id <= 0) {
            throw new CrmRejected('The sales pipeline needs a workspace, and this call has none.', 403, null, CrmRejected::NO_WORKSPACE);
        }

        return $id;
    }

    /**
     * The viewer a write acts as, after checking the person and the permission.
     *
     * @throws CrmRejected
     */
    public function writer(int $tenantId, int $profileId, string $permission = CorePermissions::DEALS_WRITE): DealViewer
    {
        // 'service': a service account, such as the one a plugin's job acts as (WHIT-1592).
        $member = $profileId > 0 && $this->db->one(
            "SELECT 1 AS hit FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status IN ('active', 'service')",
            [':tenant_id' => $tenantId, ':profile_id' => $profileId]
        ) !== null;
        if (!$member) {
            throw new CrmRejected('That person is not in this workspace.', 403, null, CrmRejected::FORBIDDEN);
        }
        if (!($this->hasPermission)($profileId, $permission, $tenantId)) {
            throw new CrmRejected('That person can\'t do this here (' . $permission . ').', 403, null, CrmRejected::FORBIDDEN);
        }

        return DealViewer::person(
            $profileId,
            ($this->ownDealsOnly)($tenantId),
            ($this->hasPermission)($profileId, CorePermissions::DEALS_MANAGE, $tenantId),
        );
    }

    /**
     * Runs core work, turning its refusals into the SDK's.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     * @throws CrmRejected
     */
    public static function run(callable $work): mixed
    {
        try {
            return $work();
        } catch (CrmRejectedException $e) {
            $field = $e->extra['field'] ?? null;
            $reason = match (true) {
                ($e->extra['code'] ?? null) === 'vetoed' => CrmRejected::VETOED,
                $e->status === 403 => CrmRejected::FORBIDDEN,
                $e->status === 404 => CrmRejected::NOT_FOUND,
                $e->status === 409 => CrmRejected::CONFLICT,
                default => CrmRejected::INVALID,
            };

            throw new CrmRejected($e->clientMessage, $e->status, is_string($field) ? $field : null, $reason);
        }
    }
}
