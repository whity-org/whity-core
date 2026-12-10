<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

/**
 * How many calls a connector may make (SDK 1.214). Each page read and each
 * record written counts as one. When a limit is spent core puts the job back
 * on the queue until it has room; nothing waits inside a worker.
 */
final class RateLimit
{
    /**
     * @param int      $calls          calls one connection may make in `$seconds`
     * @param int|null $productCalls   calls all of the product's connections together may make in `$productSeconds`, for an app-wide limit
     */
    public function __construct(
        public readonly int $calls,
        public readonly int $seconds,
        public readonly ?int $productCalls = null,
        public readonly int $productSeconds = 60,
    ) {
        if ($calls < 1 || $seconds < 1 || ($productCalls !== null && $productCalls < 1) || $productSeconds < 1) {
            throw new \InvalidArgumentException('RateLimit: calls and seconds are at least 1.');
        }
    }
}
