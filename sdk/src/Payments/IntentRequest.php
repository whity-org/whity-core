<?php

declare(strict_types=1);

namespace Whity\Sdk\Payments;

use DateTimeImmutable;

/**
 * The money a workspace asks a customer for (SDK 1.193). Amounts are in the
 * currency's own minor units: $12.50 is 1250, JOD 12.500 is 12500.
 */
final class IntentRequest
{
    /**
     * @param string $reference core's own reference. Give it to the provider, and use it to make the request only once
     * @param string $description what the customer reads, such as "Booking deposit"
     * @param string|null $returnUrl where the customer comes back to; null when nobody is sent anywhere
     * @param DateTimeImmutable|null $expiresAt after this nobody should be able to pay it, where the provider can do that
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly string $reference,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly CaptureMode $capture = CaptureMode::Now,
        public readonly string $description = '',
        public readonly ?string $returnUrl = null,
        public readonly ?string $cancelUrl = null,
        public readonly ?string $customerEmail = null,
        public readonly ?DateTimeImmutable $expiresAt = null,
    ) {
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException('A payment is for more than nothing.');
        }
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \InvalidArgumentException('The currency must be a three-letter code such as USD.');
        }
    }
}
