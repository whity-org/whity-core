<?php

declare(strict_types=1);

namespace Whity\Sdk\Promotions;

/** What somebody is about to buy, for {@see Promotions::discounts()} (SDK 1.197, WHIT-1520). */
final class Basket
{
    /** The most a basket may come to: far above any price, and safe to multiply. */
    public const MAX_MINOR = 100_000_000_000_000;

    /**
     * @param list<BasketLine> $lines
     * @param string|null $code what the customer typed; one code a basket
     * @param bool|null $firstOrder whether the customer never bought here before; null when you don't know, and then a first-order promotion doesn't apply
     */
    public function __construct(
        public readonly string $currency,
        public readonly array $lines,
        public readonly int $deliveryMinor = 0,
        public readonly ?string $code = null,
        public readonly Customer $customer = new Customer(),
        public readonly ?bool $firstOrder = null,
    ) {
        if ($deliveryMinor < 0 || $deliveryMinor > self::MAX_MINOR || $this->goodsMinor() > self::MAX_MINOR) {
            throw new \InvalidArgumentException('The basket\'s amounts don\'t look right');
        }
    }

    public function goodsMinor(): int
    {
        return array_sum(array_map(static fn (BasketLine $l): int => $l->amountMinor, $this->lines));
    }
}
