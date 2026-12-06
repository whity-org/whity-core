<?php

declare(strict_types=1);

namespace Whity\Sdk\Promotions;

/**
 * What comes off a basket: at most one promotion for what is bought and one
 * for its delivery (SDK 1.197, WHIT-1520). Give it to
 * {@see Promotions::redeem()} when the order is placed.
 */
final class Discounts
{
    public function __construct(
        public readonly ?Discount $goods = null,
        public readonly ?Discount $delivery = null,
        /** Why the typed code took nothing off; null when it did, or none was typed. */
        public readonly ?PromotionRejected $code = null,
    ) {
    }

    public function totalMinor(): int
    {
        return ($this->goods->amountMinor ?? 0) + ($this->delivery->amountMinor ?? 0);
    }

    /** @return list<Discount> */
    public function all(): array
    {
        return array_values(array_filter([$this->goods, $this->delivery]));
    }
}
