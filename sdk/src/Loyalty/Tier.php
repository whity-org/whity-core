<?php

declare(strict_types=1);

namespace Whity\Sdk\Loyalty;

/** A level of a programme (SDK 1.212, WHIT-1576). Its `from` tells one apart from another. */
final class Tier
{
    /**
     * @param int $from the lifetime it starts at
     * @param array<string, string> $names by language
     * @param int $earnPercent what it earns on spending, 100 being the rule
     */
    public function __construct(
        public readonly int $from,
        public readonly array $names,
        public readonly int $earnPercent,
    ) {
    }
}
