<?php

declare(strict_types=1);

namespace Whity\Sdk\Promotions;

/** What one promotion takes off one basket (SDK 1.197, WHIT-1520). */
final class Discount
{
    /** @param list<int> $perLine what comes off each of the basket's lines, in their order; they add up to `amountMinor`. Empty for free delivery */
    public function __construct(
        public readonly Promotion $promotion,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly array $perLine = [],
    ) {
    }
}
