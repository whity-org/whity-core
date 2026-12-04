<?php

declare(strict_types=1);

namespace Whity\Sdk\Payments;

/**
 * What a gateway can do for one workspace (SDK 1.193). Core offers only what is
 * true here, and refuses the rest before the gateway is asked.
 */
final class GatewayCapabilities
{
    /** @var list<string>|null */
    public readonly ?array $currencies;

    /**
     * @param bool $redirect the customer pays on a page the gateway gives us
     * @param bool $pushPayment the customer sends the money themselves, from their bank's app
     * @param bool $cards takes cards
     * @param bool $savedCards can charge a card kept earlier
     * @param bool $holds can reserve money now and take it later
     * @param bool $partialCapture can take less than it reserved
     * @param bool $refunds can give money back from here
     * @param bool $partialRefund can give back part of it
     * @param int|null $holdDays how long a reservation lasts; null when the gateway doesn't hold
     * @param list<string>|null $currencies three-letter codes; null takes any
     * @param array<string, int> $minimums the least it takes, in minor units, by currency
     * @param bool $ownNotifications the provider already sends its notifications to an address of yours, and you pass them
     *     on with {@see GatewayNotifications}. People are then not given core's address for them
     */
    public function __construct(
        public readonly bool $redirect = false,
        public readonly bool $pushPayment = false,
        public readonly bool $cards = false,
        public readonly bool $savedCards = false,
        public readonly bool $holds = false,
        public readonly bool $partialCapture = false,
        public readonly bool $refunds = false,
        public readonly bool $partialRefund = false,
        public readonly ?int $holdDays = null,
        ?array $currencies = null,
        public readonly array $minimums = [],
        public readonly bool $ownNotifications = false,
    ) {
        if ($holds !== ($holdDays !== null && $holdDays > 0)) {
            throw new \InvalidArgumentException('A gateway that holds money says for how many days, and one that does not says nothing.');
        }
        $this->currencies = $currencies === null ? null : array_map('strtoupper', $currencies);
    }

    /** Whether it takes this amount in this currency. */
    public function accepts(string $currency, int $amountMinor): bool
    {
        $currency = strtoupper($currency);

        return $amountMinor >= max(1, $this->minimums[$currency] ?? 1)
            && ($this->currencies === null || in_array($currency, $this->currencies, true));
    }
}
