<?php

declare(strict_types=1);

namespace Whity\Sdk\Catalogue;

/**
 * Something a workspace sells: an inventory item with a price, a place on the
 * menu and a state (SDK 1.196, WHIT-1520, register MK.9).
 */
final class Listing
{
    public const DRAFT = 'draft';
    public const LIVE = 'live';
    public const SOLD_OUT = 'sold_out';
    public const HIDDEN = 'hidden';

    /**
     * @param array<string, string> $name by language
     * @param array<string, string> $description by language
     * @param list<array{id: int, options: array<string, string>, price_minor: int}> $variants what a customer chooses from; empty when there is one
     * @param list<array{id: int, name: array<string, string>, min_choices: int, max_choices: ?int, choices: list<array{id: int, name: array<string, string>, price_minor: int, variant_id: ?int, variant_quantity: ?string, is_default: bool, available: bool}>}> $addOns
     */
    public function __construct(
        public readonly int $id,
        public readonly int $itemId,
        public readonly ?int $variantId,
        public readonly array $name,
        public readonly array $description,
        public readonly int $priceMinor,
        public readonly string $currency,
        /** `draft`, `live`, `sold_out`, `hidden`, or a plugin's own state. */
        public readonly string $status,
        /** `unit` (whole ones) or `weight` (any part the unit allows). */
        public readonly string $sellBy,
        /** The item's unit code: pc, kg. The price is for one of it. */
        public readonly string $unit,
        public readonly ?int $categoryId = null,
        public readonly array $variants = [],
        public readonly array $addOns = [],
        public readonly string $taxCode = '',
        /** A plugin's pricing rule, or null for the price above. */
        public readonly ?string $pricingKey = null,
        public readonly ?string $minQuantity = null,
        public readonly ?string $maxQuantity = null,
        /** `ask`, `similar` or `refund`: what may happen if it runs out after it was ordered. */
        public readonly string $whenOut = 'ask',
    ) {
    }

    /** @param array<string, mixed> $row the API's form of a listing */
    public static function fromArray(array $row): self
    {
        return new self(
            $row['id'],
            $row['item_id'],
            $row['variant_id'] ?? null,
            $row['name'],
            $row['description'] ?? [],
            $row['price_minor'],
            $row['currency'],
            $row['status'],
            $row['sell_by'],
            $row['unit']['code'],
            $row['category_id'] ?? null,
            $row['variants'] ?? [],
            $row['addon_groups'] ?? [],
            $row['tax_code'] ?? '',
            $row['pricing_key'] ?? null,
            $row['min_quantity'] ?? null,
            $row['max_quantity'] ?? null,
            $row['when_out'] ?? 'ask',
        );
    }
}
