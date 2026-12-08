<?php

declare(strict_types=1);

namespace Whity\Sdk\Catalogue;

use Whity\Sdk\Inventory\Quantity;

/**
 * How a choice from the menu is priced, the same in the host and in
 * {@see \Whity\Sdk\Testing\FakeListings} (SDK 1.196, WHIT-1520). Pure.
 *
 * The thing is its price times the quantity, rounded once, half away from
 * zero; or what its pricing rule says. An add-on costs its price for each one
 * bought, and once for something sold by weight.
 */
final class PriceCalculator
{
    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $options
     * @param list<int> $addOnIds
     * @throws CatalogueRejected
     */
    public static function price(
        Listing $listing,
        int $unitDecimals,
        int $onlyVariantId,
        string $quantity,
        array $addOnIds = [],
        ?int $variantId = null,
        array $options = [],
        ?ListingPricing $rule = null,
        ?\DateTimeImmutable $at = null,
    ): PricedListing {
        if ($listing->status !== Listing::LIVE) {
            throw new CatalogueRejected(
                $listing->status === Listing::SOLD_OUT ? 'This is sold out.' : 'This isn\'t on sale.',
                409,
                null,
                CatalogueRejected::NOT_ON_SALE,
            );
        }
        if ($listing->pricingKey !== null && $rule?->key() !== $listing->pricingKey) {
            throw new CatalogueRejected('This can\'t be priced right now.', 409, null, CatalogueRejected::NOT_ON_SALE);
        }
        [$variantId, $each] = self::variant($listing, $onlyVariantId, $variantId);
        $amount = self::quantity($listing, $unitDecimals, $quantity);
        $note = [];
        if ($rule !== null && $listing->pricingKey !== null) {
            $priced = $rule->price(new ListingPriceRequest($listing, $variantId, $each, $amount, $options, $at ?? new \DateTimeImmutable()));
            [$base, $note] = [$priced->amountMinor, $priced->note];
        } else {
            $scale = 10 ** $amount->decimals;
            if ($amount->steps > intdiv(PHP_INT_MAX - $scale, max(1, $each) * 2)) {
                throw new CatalogueRejected('That is too many.', 422, 'quantity', CatalogueRejected::QUANTITY);
            }
            $base = intdiv($each * $amount->steps * 2 + $scale, $scale * 2);
        }
        $times = $listing->sellBy === 'weight' ? 1 : intdiv($amount->steps, 10 ** $amount->decimals);
        $addOns = array_map(static fn (array $a): array => ['price_minor' => $a['price_minor'] * $times] + $a, self::addOns($listing, $addOnIds));

        return new PricedListing(
            $listing->id,
            $variantId,
            $amount->toDecimal(),
            $listing->currency,
            $base,
            $addOns,
            $base + array_sum(array_column($addOns, 'price_minor')),
            $note,
        );
    }

    /** @return array{0: int, 1: int} the variant and the price of one */
    private static function variant(Listing $listing, int $only, ?int $chosen): array
    {
        if ($listing->variants === []) {
            if ($chosen !== null && $chosen !== $only) {
                throw new CatalogueRejected('This listing has no such variant.', 422, 'variant_id');
            }

            return [$only, $listing->priceMinor];
        }
        foreach ($listing->variants as $variant) {
            if ($variant['id'] === $chosen) {
                return [$variant['id'], $variant['price_minor']];
            }
        }

        throw new CatalogueRejected($chosen === null ? 'Choose which one first.' : 'This listing has no such variant.', 422, 'variant_id');
    }

    private static function quantity(Listing $listing, int $decimals, string $quantity): Quantity
    {
        $refuse = static fn (string $why): CatalogueRejected => new CatalogueRejected($why, 422, 'quantity', CatalogueRejected::QUANTITY);
        try {
            $amount = Quantity::parse($quantity, $decimals);
            $min = $listing->minQuantity === null ? null : Quantity::parse($listing->minQuantity, $decimals);
            $max = $listing->maxQuantity === null ? null : Quantity::parse($listing->maxQuantity, $decimals);
        } catch (\InvalidArgumentException $e) {
            throw $refuse($e->getMessage());
        }
        if ($amount->steps <= 0) {
            throw $refuse('Choose how many.');
        }
        if ($amount->steps > 10 ** ($decimals + 6)) {
            throw $refuse('That is too many.');
        }
        if ($listing->sellBy === 'unit' && $amount->steps % 10 ** $decimals !== 0) {
            throw $refuse('This is sold whole.');
        }
        if ($min !== null && $amount->steps < $min->steps) {
            throw $refuse('The least is ' . $min->toDecimal() . ' ' . $listing->unit . '.');
        }
        if ($max !== null && $amount->steps > $max->steps) {
            throw $refuse('The most is ' . $max->toDecimal() . ' ' . $listing->unit . '.');
        }

        return $amount;
    }

    /**
     * @param list<int> $ids
     * @return list<array{id: int, name: array<string, string>, price_minor: int}>
     */
    private static function addOns(Listing $listing, array $ids): array
    {
        $refuse = static fn (string $why): CatalogueRejected => new CatalogueRejected($why, 422, 'addon_ids', CatalogueRejected::ADD_ONS);
        $left = array_fill_keys($ids, true);
        if (count($left) !== count($ids)) {
            throw $refuse('An add-on is chosen once.');
        }
        $chosen = [];
        foreach ($listing->addOns as $group) {
            $count = 0;
            $name = $group['name']['en'] ?? $group['name']['ar'] ?? '';
            foreach ($group['choices'] as $choice) {
                if (!isset($left[$choice['id']])) {
                    continue;
                }
                if (!$choice['available']) {
                    throw $refuse(($choice['name']['en'] ?? $choice['name']['ar'] ?? '') . ' has run out.');
                }
                unset($left[$choice['id']]);
                $count++;
                $chosen[] = ['id' => $choice['id'], 'name' => $choice['name'], 'price_minor' => $choice['price_minor']];
            }
            if ($count < $group['min_choices']) {
                throw $refuse($name . ': choose at least ' . $group['min_choices'] . '.');
            }
            if ($group['max_choices'] !== null && $count > $group['max_choices']) {
                throw $refuse($name . ': choose at most ' . $group['max_choices'] . '.');
            }
        }
        if ($left !== []) {
            throw $refuse('This listing has no such add-on.');
        }

        return $chosen;
    }
}
