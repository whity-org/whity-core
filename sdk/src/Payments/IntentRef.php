<?php

declare(strict_types=1);

namespace Whity\Sdk\Payments;

/**
 * A payment the gateway already knows (SDK 1.193): its own reference for it,
 * core's, and what it was for, so a gateway can check them against the
 * provider's record before money moves.
 */
final class IntentRef
{
    public function __construct(
        public readonly int $tenantId,
        public readonly string $gatewayRef,
        public readonly string $reference,
        public readonly int $amountMinor,
        public readonly string $currency,
    ) {
    }
}
