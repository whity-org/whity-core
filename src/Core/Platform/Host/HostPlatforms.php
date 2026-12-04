<?php

declare(strict_types=1);

namespace Whity\Core\Platform\Host;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Platform\OwnedPlatform;
use Whity\Core\Platform\PlatformEntitlements;
use Whity\Core\Platform\PlatformMembership;
use Whity\Core\Platform\PlatformRules;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Platform\Membership;
use Whity\Sdk\Platform\PlatformRefused;
use Whity\Sdk\Platform\Platforms;

/**
 * Platforms for plugins (SDK 1.198, WHIT-1519), in the workspace the call runs
 * in. A platform is this workspace's own or the one it is a vendor of; any other
 * id is `not_found`, whoever it came from.
 */
final class HostPlatforms implements Platforms
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /** @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly PlatformRules $rules,
        private readonly PlatformMembership $memberships,
        private readonly PlatformEntitlements $entitlements,
        ?\Closure $workspace = null,
    ) {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function membership(): ?Membership
    {
        $now = $this->memberships->holds($this->tenant());

        return $now === null ? null : new Membership($now['platform_id'], $now['vendor_id'], $now['status']);
    }

    public function owned(): ?int
    {
        return $this->own()?->id;
    }

    public function rule(int $platformId, string $key, ?\DateTimeImmutable $at = null): int|bool|string
    {
        if ($this->own()?->id !== $platformId && $this->membership()?->platformId !== $platformId) {
            throw new PlatformRefused('not_found', 'This workspace is not on that platform and does not own it.');
        }
        try {
            return $this->rules->value($platformId, $key, $at);
        } catch (\InvalidArgumentException) {
            throw new PlatformRefused('not_found', "No platform rule is called {$key}.");
        }
    }

    public function commission(int $platformId, int $vendorId, ?\DateTimeImmutable $at = null): int
    {
        $own = $this->own();
        $vendor = $own?->id === $platformId
            ? $this->db->one('SELECT id, plan_id FROM platform_vendors WHERE platform_id = :platform_id AND id = :id', [':platform_id' => $own->id, ':id' => $vendorId])
            : $this->db->one(
                'SELECT id, plan_id FROM platform_vendors WHERE tenant_id = :tenant_id AND platform_id = :platform_id AND id = :id',
                [':tenant_id' => $this->tenant(), ':platform_id' => $platformId, ':id' => $vendorId]
            );
        if ($vendor === null) {
            throw new PlatformRefused('not_found', 'This workspace has no such vendor.');
        }

        return $this->rules->commission($platformId, $vendorId, InventoryDb::int($vendor['plan_id']), $at);
    }

    public function limit(string $key): ?int
    {
        return $this->entitlements->limit($this->tenant(), $key);
    }

    private function own(): ?OwnedPlatform
    {
        return OwnedPlatform::of($this->db, $this->tenant());
    }

    private function tenant(): int
    {
        $id = ($this->workspace)();
        if ($id === null || $id <= 0) {
            throw new PlatformRefused('no_workspace', 'A platform needs a workspace, and this call has none.');
        }

        return $id;
    }
}
