<?php

declare(strict_types=1);

namespace Whity\Sdk\Catalogue;

/** What a {@see ListingPricing} rule answers (SDK 1.196, WHIT-1520). */
final class ListingPrice
{
    /** @param array{en?: string, ar?: string} $note said next to the price, such as "3 days" */
    public function __construct(
        /** For the whole quantity, in the listing's currency, without add-ons. */
        public readonly int $amountMinor,
        public readonly array $note = [],
    ) {
        if ($amountMinor < 0) {
            throw new \InvalidArgumentException('A price is never below zero');
        }
    }
}
