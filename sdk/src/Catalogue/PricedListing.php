<?php

declare(strict_types=1);

namespace Whity\Sdk\Catalogue;

/**
 * What one choice from the menu costs, taken apart (SDK 1.196, WHIT-1520). An
 * order line keeps a copy, so a later price change never touches it.
 */
final class PricedListing
{
    /**
     * @param list<array{id: int, name: array<string, string>, price_minor: int}> $addOns what was chosen, each with the price for this whole line
     * @param array<string, string> $note what the pricing rule says about it ("3 days"), by language
     */
    public function __construct(
        public readonly int $listingId,
        public readonly int $variantId,
        /** In the item's unit: "2", "0.750". */
        public readonly string $quantity,
        public readonly string $currency,
        /** The thing itself, for the whole quantity, without add-ons. */
        public readonly int $listingMinor,
        public readonly array $addOns,
        public readonly int $totalMinor,
        public readonly array $note = [],
    ) {
    }
}
