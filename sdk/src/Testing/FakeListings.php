<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Catalogue\AddOnGroups;
use Whity\Sdk\Catalogue\CatalogueRejected;
use Whity\Sdk\Catalogue\Listing;
use Whity\Sdk\Catalogue\ListingPricing;
use Whity\Sdk\Catalogue\Listings;
use Whity\Sdk\Catalogue\PriceCalculator;
use Whity\Sdk\Catalogue\PricedListing;
use Whity\Sdk\Catalogue\Sections;

/**
 * What a workspace sells, in memory, for a plugin's tests (SDK 1.196). Prices
 * are worked out exactly as the host does, with the pricing rules given to
 * {@see self::rule()}; opening hours are not looked at.
 */
final class FakeListings implements Listings
{
    /** @var array<int, array{listing: Listing, decimals: int, variant: int}> */
    private array $listings = [];
    /** @var array<string, ListingPricing> */
    private array $rules = [];
    private ?AddOnGroups $addOnGroups = null;
    private ?Sections $sections = null;

    /** @param int $variantId the item's only variant, when the listing has no choice of variants */
    public function put(Listing $listing, int $unitDecimals = 0, int $variantId = 1): self
    {
        $this->listings[$listing->id] = ['listing' => $listing, 'decimals' => $unitDecimals, 'variant' => $listing->variantId ?? $variantId];

        return $this;
    }

    /**
     * From now on `addon_group_ids` in {@see self::create()} and
     * {@see self::update()} name these groups and become the listing's
     * add-ons (SDK 1.208), as on the host.
     */
    public function useAddOnGroups(AddOnGroups $groups): self
    {
        $this->addOnGroups = $groups;

        return $this;
    }

    /** From now on a `category_id` must be one of these sections (SDK 1.208), as on the host. */
    public function useSections(Sections $sections): self
    {
        $this->sections = $sections;

        return $this;
    }

    public function rule(ListingPricing $rule): self
    {
        $this->rules[$rule->key()] = $rule;

        return $this;
    }

    public function get(int $listingId): ?Listing
    {
        return $this->listings[$listingId]['listing'] ?? null;
    }

    public function onSale(int $limit = 50, int $offset = 0): array
    {
        $shown = array_filter(array_column($this->listings, 'listing'), static fn (Listing $l): bool => in_array($l->status, [Listing::LIVE, Listing::SOLD_OUT], true));

        return array_slice(array_values($shown), $offset, min(self::MAX_LIMIT, $limit));
    }

    public function price(int $listingId, string $quantity = '1', array $addOnIds = [], ?int $variantId = null, array $options = []): PricedListing
    {
        $row = $this->listings[$listingId] ?? throw new CatalogueRejected('Listing not found', 404, null, CatalogueRejected::NOT_FOUND);

        return PriceCalculator::price($row['listing'], $row['decimals'], $row['variant'], $quantity, $addOnIds, $variantId, $options, $this->rules[$row['listing']->pricingKey ?? ''] ?? null);
    }

    public function create(array $data, int $actingProfileId): Listing
    {
        $data = $this->attached($data);
        $id = $this->listings === [] ? 1 : max(array_keys($this->listings)) + 1;
        $name = $data['name'] ?? 'Listing ' . $id;
        $this->put(Listing::fromArray([
            'id' => $id, 'name' => is_array($name) ? $name : ['en' => $name], 'status' => Listing::DRAFT, 'unit' => ['code' => 'pc'],
        ] + $data + ['item_id' => $id, 'price_minor' => 0, 'currency' => 'USD', 'sell_by' => 'unit']));

        return $this->listings[$id]['listing'];
    }

    public function update(int $listingId, array $changes, int $actingProfileId): Listing
    {
        $row = $this->listings[$listingId] ?? throw new CatalogueRejected('Listing not found', 404, null, CatalogueRejected::NOT_FOUND);
        $old = $row['listing'];
        $changes = $this->attached($changes);
        $name = $changes['name'] ?? $old->name;
        $new = Listing::fromArray(['id' => $listingId, 'name' => is_array($name) ? $name : ['en' => $name]] + $changes + [
            'item_id' => $old->itemId, 'variant_id' => $old->variantId, 'description' => $old->description, 'price_minor' => $old->priceMinor,
            'currency' => $old->currency, 'status' => $old->status, 'sell_by' => $old->sellBy, 'unit' => ['code' => $old->unit], 'category_id' => $old->categoryId,
            'variants' => $old->variants, 'addon_groups' => $old->addOns, 'tax_code' => $old->taxCode, 'pricing_key' => $old->pricingKey,
            'min_quantity' => $old->minQuantity, 'max_quantity' => $old->maxQuantity, 'when_out' => $old->whenOut,
        ]);
        $this->put($new, $row['decimals'], $row['variant']);

        return $new;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function attached(array $data): array
    {
        $section = $data['category_id'] ?? null;
        if ($section !== null && $this->sections !== null && (!is_int($section) || $this->sections->get($section) === null)) {
            throw new CatalogueRejected('There is no such section here', 422, 'category_id');
        }
        if (!array_key_exists('addon_group_ids', $data) || $this->addOnGroups === null) {
            return $data;
        }
        $ids = $data['addon_group_ids'];
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > AddOnGroups::MAX_PER_LISTING || count(array_unique($ids, SORT_REGULAR)) !== count($ids)) {
            throw new CatalogueRejected('addon_group_ids is a list of at most ' . AddOnGroups::MAX_PER_LISTING . ' different add-on groups', 422, 'addon_group_ids');
        }
        $groups = [];
        foreach ($ids as $id) {
            $group = is_int($id) ? $this->addOnGroups->get($id) : null;
            $groups[] = $group?->toArray() ?? throw new CatalogueRejected('There are no such add-ons here', 422, 'addon_group_ids');
        }
        unset($data['addon_group_ids']);

        return ['addon_groups' => $groups] + $data;
    }
}
