<?php

declare(strict_types=1);

namespace Whity\Sdk\Loyalty;

/**
 * What a customer's loyalty card shows now (SDK 1.199). Names are by language:
 * `en`, `ar` or both.
 */
final class WalletPass
{
    /**
     * @param string $id the same for this customer in this programme, always
     * @param array<string, string> $programNames
     * @param 'stamps'|'points' $kind
     * @param string $code what the customer shows at the counter: print it under a QR code of the same text
     * @param array<string, string>|null $tierNames
     * @param array<string, string>|null $nextRewardNames the cheapest reward they don't have enough for yet, or the dearest one
     * @param int|null $nextRewardCost what it costs, in stamps or points
     * @param string|null $expiresOn `YYYY-MM-DD`, the last day for the ones that expire first
     * @param list<WalletPlace> $places where the phone may show the card by itself
     * @param string $programId the same for every card of this programme, always (SDK 1.201)
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly string $id,
        public readonly array $programNames,
        public readonly string $kind,
        public readonly string $code,
        public readonly string $customerName,
        public readonly int $balance,
        public readonly \DateTimeImmutable $asOf,
        public readonly ?array $tierNames = null,
        public readonly ?array $nextRewardNames = null,
        public readonly ?int $nextRewardCost = null,
        public readonly ?string $expiresOn = null,
        public readonly array $places = [],
        public readonly string $programId = '',
    ) {
    }
}
