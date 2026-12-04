<?php

declare(strict_types=1);

namespace Whity\Sdk\Loyalty;

/** A shop: near it, the phone may show the card by itself (SDK 1.199). */
final class WalletPlace
{
    /** @param array<string, string> $names by language: `en`, `ar` or both */
    public function __construct(
        public readonly array $names,
        public readonly float $latitude,
        public readonly float $longitude,
    ) {
    }
}
