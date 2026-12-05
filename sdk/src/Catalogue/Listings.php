<?php

declare(strict_types=1);

namespace Whity\Sdk\Catalogue;

/**
 * What a workspace sells, for a plugin (SDK 1.196, WHIT-1520, design section
 * 45 §6.1, register MK.9).
 *
 * A host service, resolved from the container:
 *
 *     $listings = \Whity\app(\Whity\Sdk\Catalogue\Listings::class);
 *     $price = $listings?->price($listingId, '2', [$oatMilk]);
 *
 * THE WORKSPACE is the one the call runs in, never an argument. Reads are not
 * permission-checked: show a person only what theirs allow (`catalogue:read`).
 * WRITES act as `$actingProfileId`, who needs `catalogue:write`, and do what
 * `POST` and `PATCH /api/catalogue/listings` do, with the same body.
 *
 * THE STATE (draft, live, sold out, hidden) changes through
 * {@see \Whity\Sdk\States\StateMachines}, subject `listing`.
 *
 * In tests use {@see \Whity\Sdk\Testing\FakeListings}. Absent (null from the
 * container) on a host older than 1.196.
 */
interface Listings
{
    public const MAX_LIMIT = 200;

    /** @throws CatalogueRejected */
    public function get(int $listingId): ?Listing;

    /**
     * What customers see, in the menu's order: live and sold out.
     *
     * @return list<Listing>
     * @throws CatalogueRejected
     */
    public function onSale(int $limit = 50, int $offset = 0): array;

    /**
     * What this choice costs now. It must be on sale, inside its hours, and
     * the add-ons must answer every question the listing asks.
     *
     * @param string $quantity in the item's unit: "2", "0.750"
     * @param list<int> $addOnIds
     * @param int|null $variantId needed when the listing has {@see Listing::$variants}
     * @param array<string, mixed> $options for the listing's {@see ListingPricing} rule
     * @throws CatalogueRejected
     */
    public function price(int $listingId, string $quantity = '1', array $addOnIds = [], ?int $variantId = null, array $options = []): PricedListing;

    /**
     * @param array<string, mixed> $data
     * @throws CatalogueRejected
     */
    public function create(array $data, int $actingProfileId): Listing;

    /**
     * Fields left out keep their value.
     *
     * @param array<string, mixed> $changes
     * @throws CatalogueRejected
     */
    public function update(int $listingId, array $changes, int $actingProfileId): Listing;
}
