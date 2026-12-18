<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

/** What a provider answered (WHIT-1631). `body` is empty when it was streamed. */
final class AiHttpAnswer
{
    /** @param array<string, string> $headers lower-case names */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
    ) {
    }

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
