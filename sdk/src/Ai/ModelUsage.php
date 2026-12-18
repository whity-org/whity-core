<?php

declare(strict_types=1);

namespace Whity\Sdk\Ai;

/**
 * The tokens one call used (SDK 1.222), as the provider counted them.
 * `inputTokens` leaves out what came from the cache (`cacheReadTokens`) and
 * what was written to it (`cacheWriteTokens`); `outputTokens` includes the
 * model's thinking.
 */
final class ModelUsage
{
    public function __construct(
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
        public readonly int $cacheReadTokens = 0,
        public readonly int $cacheWriteTokens = 0,
    ) {
    }

    public function total(): int
    {
        return $this->inputTokens + $this->outputTokens + $this->cacheReadTokens + $this->cacheWriteTokens;
    }
}
