<?php

declare(strict_types=1);

namespace Whity\Sdk\Promotions;

/** One line of a {@see Basket}: a listing, what it costs with its add-ons, and its section of the menu (SDK 1.197, WHIT-1520). */
final class BasketLine
{
    public function __construct(
        public readonly int $listingId,
        /** For the whole line, in the basket's currency. */
        public readonly int $amountMinor,
        public readonly ?int $categoryId = null,
    ) {
        if ($amountMinor < 0 || $amountMinor > Basket::MAX_MINOR) {
            throw new \InvalidArgumentException('A line costs nothing or more');
        }
    }
}
