<?php

declare(strict_types=1);

namespace Whity\Sdk\Loyalty;

/** Something handed over at the counter for stamps or points (SDK 1.212, WHIT-1576). Never cash. */
final class Reward
{
    /**
     * @param array<string, string> $names by language
     * @param bool $ready the account has enough for it now
     */
    public function __construct(
        public readonly int $id,
        public readonly array $names,
        public readonly int $cost,
        public readonly bool $ready,
    ) {
    }
}
