<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Core\Contacts\ContactRejectedException;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryRejectedException;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Catalogue\CatalogueRejected;
use Whity\Sdk\Catalogue\Listing;
use Whity\Sdk\Catalogue\Listings as SdkListings;
use Whity\Sdk\Catalogue\PricedListing;

/**
 * What a workspace sells, for plugins (SDK 1.196, WHIT-1520), in the workspace
 * the call runs in. Writes act as a person who holds `catalogue:write` there
 * and do exactly what the routes do.
 */
final class HostListings implements SdkListings
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /**
     * @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace
     * @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default
     */
    public function __construct(
        private readonly Listings $listings,
        private readonly InventoryDb $db,
        private readonly \Closure $hasPermission,
        ?\Closure $workspace = null,
    ) {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function get(int $listingId): ?Listing
    {
        $tenantId = $this->tenant();
        if (!$this->listings->exists($tenantId, $listingId)) {
            return null;
        }

        return Listing::fromArray($this->listings->show($tenantId, $listingId));
    }

    public function onSale(int $limit = 50, int $offset = 0): array
    {
        $rows = $this->listings->list($this->tenant(), ['on_menu' => true], min(self::MAX_LIMIT, $limit), $offset)['data'];

        return array_map(Listing::fromArray(...), $rows);
    }

    public function price(int $listingId, string $quantity = '1', array $addOnIds = [], ?int $variantId = null, array $options = []): PricedListing
    {
        $tenantId = $this->tenant();

        return self::run(fn (): PricedListing => $this->listings->price($tenantId, $listingId, $quantity, $addOnIds, $variantId, $options));
    }

    public function create(array $data, int $actingProfileId): Listing
    {
        $tenantId = $this->tenant();
        $can = $this->writer($tenantId, $actingProfileId);

        return self::run(fn (): Listing => Listing::fromArray($this->listings->create($tenantId, $data, $actingProfileId, $can)));
    }

    public function update(int $listingId, array $changes, int $actingProfileId): Listing
    {
        $tenantId = $this->tenant();
        $can = $this->writer($tenantId, $actingProfileId);

        return self::run(fn (): Listing => Listing::fromArray($this->listings->update($tenantId, $listingId, $changes, $can)));
    }

    private function tenant(): int
    {
        $id = ($this->workspace)();
        if ($id === null || $id <= 0) {
            throw new CatalogueRejected('The catalogue needs a workspace, and this call has none.', 403, null, CatalogueRejected::NO_WORKSPACE);
        }

        return $id;
    }

    /** @return \Closure(string): bool */
    private function writer(int $tenantId, int $profileId): \Closure
    {
        // 'service': a service account, such as the one a plugin's job acts as (WHIT-1592).
        $member = $this->db->one(
            "SELECT 1 AS hit FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status IN ('active', 'service')",
            [':tenant_id' => $tenantId, ':profile_id' => $profileId]
        ) !== null;
        $can = $this->hasPermission;
        if (!$member || !$can($profileId, CorePermissions::CATALOGUE_WRITE, $tenantId)) {
            throw new CatalogueRejected('That person can\'t change what is sold here (' . CorePermissions::CATALOGUE_WRITE . ').', 403, null, CatalogueRejected::FORBIDDEN);
        }

        return static fn (string $permission): bool => $can($profileId, $permission, $tenantId);
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private static function run(callable $work): mixed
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
