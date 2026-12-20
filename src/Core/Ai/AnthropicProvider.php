<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

use Whity\Sdk\Ai\ModelEvent;
use Whity\Sdk\Ai\ModelMessage;
use Whity\Sdk\Ai\ModelPart;
use Whity\Sdk\Ai\ModelRefused;
use Whity\Sdk\Ai\ModelReply;
use Whity\Sdk\Ai\ModelRequest;
use Whity\Sdk\Ai\Models;
use Whity\Sdk\Ai\ModelUsage;
use Whity\Sdk\Ai\ToolCall;

/**
 * Claude through the Anthropic Messages API (WHIT-1631), over raw HTTP so the
 * same {@see AiHttp} serves both providers and every test answers from a
 * script.
 *
 * - API version `2026-10-21`: no `temperature`, `top_p` or `top_k` are sent.
 * - Tiers: Claude Opus 5.5, Sonnet 5.5, Haiku 5.5. Thinking is left to the
 *   model's own default (adaptive); `effort` is sent when the request has one.
 * - On Opus 5.5 and Sonnet 5.5 a declined request falls back on the server
 *   (`fallbacks: "default"`, beta `server-side-fallback-2026-07-01`), but only
 *   against api.anthropic.com itself: a gateway in between (ADR 0003's
 *   `WHITY_AI_ANTHROPIC_BASE_URL`) gets the plain request.
 * - The model's thinking and any other block it returns come back as opaque
 *   parts and are sent back unchanged on the next turn.
 * - The key goes in `x-api-key`. Through a gateway it also goes as a bearer:
 *   Whity ID's (ADR 0003, `<issuer>/assistant`) takes a Whity assistant key
 *   that way and holds the Anthropic key itself, so Whity-supplied models
 *   never need a provider key on this server.
 */
final class AnthropicProvider implements Provider
{
    public const DEFAULT_BASE_URL = 'https://api.anthropic.com';
    public const API_VERSION = '2026-10-21';
    public const MODELS = ['best' => 'claude-opus-5-5', 'balanced' => 'claude-sonnet-5-5', 'fast' => 'claude-haiku-5-5'];

    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';
    private const FALLBACK_MODELS = ['claude-opus-5-5', 'claude-sonnet-5-5'];

    private readonly string $baseUrl;

    public function __construct(private readonly ProviderCall $call, ?string $baseUrl = null)
    {
        $baseUrl = rtrim($baseUrl ?? '', '/');
        $this->baseUrl = $baseUrl !== '' && str_starts_with($baseUrl, 'https://') ? $baseUrl : self::DEFAULT_BASE_URL;
    }

    public function id(): string
    {
        return Models::ANTHROPIC;
    }

    /** @return array{best: string, balanced: string, fast: string} */
    public function models(): array
    {
        return self::MODELS;
    }

    public function supportsTools(): bool
    {
        return true;
    }

    public function streams(): bool
    {
        return true;
    }

    public function send(ModelRequest $request, string $model, string $key, ?callable $onEvent = null): ModelReply
    {
        $body = $this->body($request, $model);
        $headers = $this->headers($key);
        if ($this->baseUrl === self::DEFAULT_BASE_URL && in_array($model, self::FALLBACK_MODELS, true)) {
            $body['fallbacks'] = 'default';
            $headers['anthropic-beta'] = self::FALLBACK_BETA;
        }
        if ($onEvent === null) {
            $answer = $this->call->post($this->id(), $this->baseUrl . '/v1/messages', $headers, $body, $key);
            $message = json_decode($answer->body, true);
            if (!is_array($message)) {
                throw new ModelRefused(ModelRefused::UNAVAILABLE, 'The model answered with something unreadable.', $this->id());
            }

            return $this->reply($message, $model);
        }

        $body['stream'] = true;
        $stream = new AnthropicStream($onEvent, $key);
        $this->call->post($this->id(), $this->baseUrl . '/v1/messages', $headers, $body, $key, $stream->feed(...));

        return $this->reply($stream->message(), $model);
    }

    public function countTokens(ModelRequest $request, string $model, string $key): int
    {
        $body = $this->body($request, $model);
        unset($body['max_tokens'], $body['output_config']);
        $answer = $this->call->post($this->id(), $this->baseUrl . '/v1/messages/count_tokens', $this->headers($key), $body, $key);
        $decoded = json_decode($answer->body, true);

        return is_array($decoded) ? (int) ($decoded['input_tokens'] ?? 0) : 0;
    }

    public function test(string $key): void
    {
        $this->countTokens(new ModelRequest([ModelMessage::user('Hello')]), self::MODELS['fast'], $key);
    }

    /** @return array<string, string> */
    private function headers(string $key): array
    {
        $headers = ['x-api-key' => $key, 'anthropic-version' => self::API_VERSION];
        if ($this->baseUrl !== self::DEFAULT_BASE_URL) {
            // Whity ID's gateway (ADR 0003) reads its assistant key as a bearer
            // and sends Whity's own provider key upstream in its place.
            $headers['authorization'] = 'Bearer ' . $key;
        }

        return $headers;
    }

    /** @return array<string, mixed> */
    private function body(ModelRequest $request, string $model): array
    {
        $body = [
            'model' => $model,
            'max_tokens' => $request->maxTokens,
            'messages' => $this->messages($request->messages),
        ];
        if ($request->system !== '') {
            $body['system'] = $request->system;
        }
        if ($request->tools !== []) {
            $body['tools'] = array_map(static fn ($tool): array => [
                'name' => $tool->name,
                'description' => $tool->description,
                'input_schema' => $tool->inputSchema,
            ], $request->tools);
        }
        if ($request->effort !== null) {
            $body['output_config'] = ['effort' => $request->effort];
        }

        return $body;
    }

    /**
     * @param list<ModelMessage> $messages
     * @return list<array{role: string, content: list<array<string, mixed>>}>
     */
    private function messages(array $messages): array
    {
        $out = [];
        foreach ($messages as $message) {
            $blocks = [];
            foreach ($message->parts as $part) {
                $mine = $part->provider === Models::ANTHROPIC && $part->raw !== null;
                $block = match ($part->type) {
                    ModelPart::TEXT => $mine ? $part->raw : ($part->text === '' ? null : ['type' => 'text', 'text' => $part->text]),
                    ModelPart::TOOL_CALL => $mine ? $part->raw : [
                        'type' => 'tool_use',
                        'id' => $part->toolCallId,
                        'name' => $part->toolName,
                        'input' => (object) ($part->call !== null ? $part->call->input : []),
                    ],
                    ModelPart::TOOL_RESULT => [
                        'type' => 'tool_result',
                        'tool_use_id' => $part->toolCallId,
                        'content' => $part->text,
                        'is_error' => $part->isError,
                    ],
                    default => $mine ? $part->raw : null,
                };
                if ($block !== null) {
                    $blocks[] = $block;
                }
            }
            if ($blocks !== []) {
                $out[] = ['role' => $message->role, 'content' => $blocks];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $message */
    private function reply(array $message, string $model): ModelReply
    {
        $text = '';
        $calls = [];
        $parts = [];
        foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = (string) ($block['type'] ?? '');
            if ($type === 'text') {
                $text .= (string) ($block['text'] ?? '');
                $parts[] = ModelPart::text((string) ($block['text'] ?? ''), Models::ANTHROPIC, $block);
            } elseif ($type === 'tool_use') {
                $input = $block['input'] ?? [];
                $call = new ToolCall((string) ($block['id'] ?? ''), (string) ($block['name'] ?? ''), is_array($input) ? $input : []);
                $calls[] = $call;
                $parts[] = ModelPart::toolCall($call, Models::ANTHROPIC, $block);
            } else {
                $parts[] = ModelPart::opaque(Models::ANTHROPIC, $block);
            }
        }
        $usage = is_array($message['usage'] ?? null) ? $message['usage'] : [];

        return new ModelReply(
            $text,
            $calls,
            match ((string) ($message['stop_reason'] ?? '')) {
                'end_turn', 'stop_sequence' => ModelReply::END,
                'tool_use' => ModelReply::TOOL_CALLS,
                'max_tokens' => ModelReply::MAX_TOKENS,
                'refusal' => ModelReply::REFUSED,
                default => ModelReply::OTHER,
            },
            new ModelUsage(
                (int) ($usage['input_tokens'] ?? 0),
                (int) ($usage['output_tokens'] ?? 0),
                (int) ($usage['cache_read_input_tokens'] ?? 0),
                (int) ($usage['cache_creation_input_tokens'] ?? 0),
            ),
            Models::ANTHROPIC,
            is_string($message['model'] ?? null) && $message['model'] !== '' ? $message['model'] : $model,
            $parts,
        );
    }
}
