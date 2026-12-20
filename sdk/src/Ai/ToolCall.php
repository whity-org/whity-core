<?php

declare(strict_types=1);

namespace Whity\Sdk\Ai;

/**
 * A model asking for a tool (SDK 1.222). Check `input` against the tool's
 * schema before acting on it, and send anything with consequences to a person
 * as a proposal (see {@see Models}).
 */
final class ToolCall
{
    /** @param array<string, mixed> $input */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly array $input,
    ) {
    }
}
