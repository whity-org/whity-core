<?php

declare(strict_types=1);

namespace Whity\Sdk\Catalogue;

use Whity\Sdk\Inventory\Quantity;

/** What a {@see ListingPricing} rule is asked about (SDK 1.196, WHIT-1520). */
final class ListingPriceRequest
{
    /** @param array<string, mixed> $options what the buyer chose for this rule, such as `{"from": "2027-02-01", "to": "2027-02-04"}`; not checked by core */
    public function __construct(
        public readonly Listing $listing,
        public readonly int $variantId,
        /** The listing's price, or the variant's own: for one of the unit. */
        public readonly int $priceMinor,
        public readonly Quantity $quantity,
        public readonly array $options,
        public readonly \DateTimeImmutable $at,
    ) {
    }
}
