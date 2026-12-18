<?php

declare(strict_types=1);

namespace Whity\Sdk\Ai;

/**
 * Something a model wrote while streaming (SDK 1.222): a piece of `text`, or
 * a whole `toolCall` once its arguments are complete.
 */
final class ModelEvent
{
    public const TEXT = 'text';
    public const TOOL_CALL = 'tool_call';

    private function __construct(
        public readonly string $type,
        public readonly string $text = '',
        public readonly ?ToolCall $toolCall = null,
    ) {
    }

    public static function text(string $text): self
    {
        return new self(self::TEXT, $text);
    }

    public static function toolCall(ToolCall $call): self
    {
        return new self(self::TOOL_CALL, toolCall: $call);
    }
}
