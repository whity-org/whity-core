<?php

declare(strict_types=1);

namespace Whity\Sdk\Ai;

/**
 * What a model answered (SDK 1.222).
 *
 * Check `stopReason` before using `text`:
 * - {@see self::END}: it finished.
 * - {@see self::TOOL_CALLS}: it asks for `toolCalls`; nothing ran them.
 * - {@see self::MAX_TOKENS}: it was cut off at the request's `maxTokens`.
 * - {@see self::REFUSED}: it declined; `text` may be empty.
 * - {@see self::OTHER}: anything else the provider reported.
 *
 * `parts` is the whole turn, for {@see ModelMessage::fromReply()}.
 */
final class ModelReply
{
    public const END = 'end';
    public const TOOL_CALLS = 'tool_calls';
    public const MAX_TOKENS = 'max_tokens';
    public const REFUSED = 'refused';
    public const OTHER = 'other';

    /**
     * @param list<ToolCall>  $toolCalls
     * @param list<ModelPart> $parts
     */
    public function __construct(
        public readonly string $text,
        public readonly array $toolCalls,
        public readonly string $stopReason,
        public readonly ModelUsage $usage,
        public readonly string $provider,
        public readonly string $model,
        public readonly array $parts = [],
    ) {
    }
}
