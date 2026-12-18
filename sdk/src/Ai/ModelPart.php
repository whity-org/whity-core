<?php

declare(strict_types=1);

namespace Whity\Sdk\Ai;

/**
 * One piece of a {@see ModelMessage} (SDK 1.222):
 *
 * - `text`: words.
 * - `tool_call`: the model asks for a tool to run ({@see self::$call}).
 * - `tool_result`: what a tool answered, for the call with `toolCallId`.
 * - `opaque`: something only the provider reads (its thinking, a signature).
 *   Keep it in the conversation as it came; never show it or change it.
 *
 * `provider` and `raw` are the provider's own block, kept so the same provider
 * gets it back unchanged; another provider sends the plain part instead.
 */
final class ModelPart
{
    public const TEXT = 'text';
    public const TOOL_CALL = 'tool_call';
    public const TOOL_RESULT = 'tool_result';
    public const OPAQUE = 'opaque';

    /** @param array<string, mixed>|null $raw */
    private function __construct(
        public readonly string $type,
        public readonly string $text = '',
        public readonly ?ToolCall $call = null,
        public readonly string $toolCallId = '',
        public readonly string $toolName = '',
        public readonly bool $isError = false,
        public readonly ?string $provider = null,
        public readonly ?array $raw = null,
    ) {
    }

    /** @param array<string, mixed>|null $raw */
    public static function text(string $text, ?string $provider = null, ?array $raw = null): self
    {
        return new self(self::TEXT, $text, provider: $provider, raw: $raw);
    }

    /** @param array<string, mixed>|null $raw */
    public static function toolCall(ToolCall $call, ?string $provider = null, ?array $raw = null): self
    {
        return new self(self::TOOL_CALL, call: $call, toolCallId: $call->id, toolName: $call->name, provider: $provider, raw: $raw);
    }

    /**
     * What a tool answered. `$text` is what the model reads: a short JSON
     * document or plain words. `$isError` when the tool failed or a person
     * declined it, so the model can say so rather than guess.
     */
    public static function toolResult(ToolCall $call, string $text, bool $isError = false): self
    {
        return new self(self::TOOL_RESULT, $text, toolCallId: $call->id, toolName: $call->name, isError: $isError);
    }

    /** @param array<string, mixed> $raw */
    public static function opaque(string $provider, array $raw): self
    {
        return new self(self::OPAQUE, provider: $provider, raw: $raw);
    }
}
