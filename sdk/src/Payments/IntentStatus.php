<?php

declare(strict_types=1);

namespace Whity\Sdk\Payments;

use DateTimeImmutable;

/**
 * What the provider says about a payment now (SDK 1.193). When money was
 * reserved or taken, say how much and in which currency, as the provider has
 * it, before any tax the provider added: core checks it against what was asked
 * for, and shows people one that is different.
 */
final class IntentStatus
{
    public function __construct(
        public readonly IntentState $state,
        public readonly ?int $amountMinor = null,
        public readonly ?string $currency = null,
        public readonly ?DateTimeImmutable $captureBy = null,
    ) {
        GatewayEvent::check($state, $amountMinor, $currency);
    }
}
