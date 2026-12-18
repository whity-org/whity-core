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
 * Gemini through the Google Gemini API (WHIT-1631):
 * `generativelanguage.googleapis.com/v1beta`, `generateContent`,
 * `streamGenerateContent?alt=sse` and `countTokens`.
 *
 * - Tiers: Gemini 4 Carbon, Neon and Hydrogen (Google's model list, 18 Dec
 *   2026: Carbon is the strongest reasoning model and replaces Argon).
 * - The key goes in the `x-goog-api-key` header, never in the address, so it
 *   can't end up in a log line that prints a URL. Through a gateway
 *   (`WHITY_AI_GOOGLE_BASE_URL`) it also goes as a bearer, which is what
 *   Whity ID's gateway reads.
 * - Parts come back with their `thoughtSignature`, and the model's thought
 *   parts as opaque ones; both are sent back unchanged, as function calling
 *   requires.
 * - A call without its own id gets one starting `whity_`, which is never sent
 *   to Google.
 */
final class GeminiProvider implements Provider
{
    public const BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';
    public const MODELS = ['best' => 'gemini-4-carbon', 'balanced' => 'gemini-4-neon', 'fast' => 'gemini-4-hydrogen'];

    private const OUR_ID = 'whity_';

    private readonly string $baseUrl;

    /**
     * $baseUrl (https only) points at a gateway that passes the Gemini API
     * through under its own prefix, such as Whity ID's (WHIT-1573); it ends
     * where Google's `/v1beta` would. Empty means Google itself.
     */
    public function __construct(private readonly ProviderCall $call, ?string $baseUrl = null)
    {
        $baseUrl = rtrim($baseUrl ?? '', '/');
        $this->baseUrl = $baseUrl !== '' && str_starts_with($baseUrl, 'https://') ? $baseUrl : self::BASE_URL;
    }

    public function id(): string
    {
        return Models::GOOGLE;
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
        $body = $this->body($request);
        $base = $this->baseUrl . '/models/' . rawurlencode($model);
        if ($onEvent === null) {
            $answer = $this->call->post($this->id(), $base . ':generateContent', $this->headers($key), $body, $key);
            $decoded = json_decode($answer->body, true);
            if (!is_array($decoded)) {
                throw new ModelRefused(ModelRefused::UNAVAILABLE, 'The model answered with something unreadable.', $this->id());
            }

            return $this->reply([$decoded], $model);
        }

        $reader = new SseReader();
        $chunks = [];
        $seenCalls = 0;
        $this->call->post($this->id(), $base . ':streamGenerateContent?alt=sse', $this->headers($key), $body, $key, function (string $piece) use ($reader, &$chunks, &$seenCalls, $onEvent, $key): void {
            foreach ($reader->feed($piece) as $event) {
                $chunk = json_decode($event['data'], true);
                if (!is_array($chunk)) {
                    continue;
                }
                if (isset($chunk['error']) && is_array($chunk['error'])) {
                    throw ProviderCall::streamError($this->id(), (string) ($chunk['error']['status'] ?? ''), (string) ($chunk['error']['message'] ?? ''), $key);
                }
                $chunks[] = $chunk;
                foreach (self::partsOf($chunk) as $part) {
                    if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                        $onEvent(ModelEvent::toolCall(self::callOf($part['functionCall'], ++$seenCalls)));
                    } elseif (isset($part['text']) && ($part['thought'] ?? false) !== true && $part['text'] !== '') {
                        $onEvent(ModelEvent::text((string) $part['text']));
                    }
                }
            }
        });

        return $this->reply($chunks, $model);
    }

    public function countTokens(ModelRequest $request, string $model, string $key): int
    {
        $inner = ['model' => 'models/' . $model] + $this->body($request);
        unset($inner['generationConfig']);
        $answer = $this->call->post(
            $this->id(),
            $this->baseUrl . '/models/' . rawurlencode($model) . ':countTokens',
            $this->headers($key),
            ['generateContentRequest' => $inner],
            $key,
        );
        $decoded = json_decode($answer->body, true);

        return is_array($decoded) ? (int) ($decoded['totalTokens'] ?? 0) : 0;
    }

    public function test(string $key): void
    {
        $this->countTokens(new ModelRequest([ModelMessage::user('Hello')]), self::MODELS['fast'], $key);
    }

    /** @return array<string, string> */
    private function headers(string $key): array
    {
        // A gateway reads its own key as a bearer (Whity ID's does) and puts
        // the provider's key in its place upstream; Google itself only needs
        // the header.
        return $this->baseUrl === self::BASE_URL
            ? ['x-goog-api-key' => $key]
            : ['x-goog-api-key' => $key, 'authorization' => 'Bearer ' . $key];
    }

    /** @return array<string, mixed> */
    private function body(ModelRequest $request): array
    {
        $body = ['contents' => $this->contents($request->messages)];
        if ($request->system !== '') {
            $body['systemInstruction'] = ['parts' => [['text' => $request->system]]];
        }
        if ($request->tools !== []) {
            $body['tools'] = [['functionDeclarations' => array_map(static fn ($tool): array => [
                'name' => $tool->name,
                'description' => $tool->description,
                'parametersJsonSchema' => $tool->inputSchema,
            ], $request->tools)]];
        }
        $body['generationConfig'] = ['maxOutputTokens' => $request->maxTokens];

        return $body;
    }

    /**
     * @param list<ModelMessage> $messages
     * @return list<array{role: string, parts: list<array<string, mixed>>}>
     */
    private function contents(array $messages): array
    {
        $out = [];
        foreach ($messages as $message) {
            $parts = [];
            foreach ($message->parts as $part) {
                $mine = $part->provider === Models::GOOGLE && $part->raw !== null;
                $wire = match ($part->type) {
                    ModelPart::TEXT => $mine ? $part->raw : ($part->text === '' ? null : ['text' => $part->text]),
                    ModelPart::TOOL_CALL => $mine ? $part->raw : ['functionCall' => [
                        'name' => $part->toolName,
                        'args' => (object) ($part->call !== null ? $part->call->input : []),
                    ]],
                    ModelPart::TOOL_RESULT => ['functionResponse' => array_filter([
                        'name' => $part->toolName,
                        'response' => $part->isError ? ['error' => $part->text] : ['result' => $part->text],
                        'id' => str_starts_with($part->toolCallId, self::OUR_ID) ? null : $part->toolCallId,
                    ], static fn ($value): bool => $value !== null && $value !== '')],
                    default => $mine ? $part->raw : null,
                };
                if ($wire !== null) {
                    $parts[] = $wire;
                }
            }
            if ($parts !== []) {
                $out[] = ['role' => $message->role === ModelMessage::ASSISTANT ? 'model' : 'user', 'parts' => $parts];
            }
        }

        return $out;
    }

    /**
     * One reply from the whole answer or from every streamed chunk in order.
     *
     * @param list<array<string, mixed>> $chunks
     */
    private function reply(array $chunks, string $model): ModelReply
    {
        $raw = [];
        $finish = '';
        $blocked = false;
        $usage = [];
        $modelVersion = '';
        foreach ($chunks as $chunk) {
            foreach (self::partsOf($chunk) as $part) {
                $raw[] = $part;
            }
            $finish = (string) ($chunk['candidates'][0]['finishReason'] ?? $finish);
            $blocked = $blocked || isset($chunk['promptFeedback']['blockReason']);
            if (is_array($chunk['usageMetadata'] ?? null)) {
                $usage = $chunk['usageMetadata'];
            }
            if (is_string($chunk['modelVersion'] ?? null)) {
                $modelVersion = $chunk['modelVersion'];
            }
        }

        $text = '';
        $calls = [];
        $parts = [];
        foreach (self::mergeText($raw) as $part) {
            if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                $call = self::callOf($part['functionCall'], count($calls) + 1);
                $calls[] = $call;
                $parts[] = ModelPart::toolCall($call, Models::GOOGLE, $part);
            } elseif (isset($part['text']) && ($part['thought'] ?? false) !== true) {
                $text .= (string) $part['text'];
                $parts[] = ModelPart::text((string) $part['text'], Models::GOOGLE, $part);
            } else {
                $parts[] = ModelPart::opaque(Models::GOOGLE, $part);
            }
        }

        $prompt = (int) ($usage['promptTokenCount'] ?? 0);
        $cached = (int) ($usage['cachedContentTokenCount'] ?? 0);

        return new ModelReply(
            $text,
            $calls,
            match (true) {
                $blocked => ModelReply::REFUSED,
                $calls !== [] => ModelReply::TOOL_CALLS,
                $finish === 'STOP' => ModelReply::END,
                $finish === 'MAX_TOKENS' => ModelReply::MAX_TOKENS,
                in_array($finish, ['SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'IMAGE_SAFETY'], true) => ModelReply::REFUSED,
                default => ModelReply::OTHER,
            },
            new ModelUsage(
                max(0, $prompt - $cached) + (int) ($usage['toolUsePromptTokenCount'] ?? 0),
                (int) ($usage['candidatesTokenCount'] ?? 0) + (int) ($usage['thoughtsTokenCount'] ?? 0),
                $cached,
                0,
            ),
            Models::GOOGLE,
            $modelVersion !== '' ? $modelVersion : $model,
            $parts,
        );
    }

    /**
     * @param array<string, mixed> $chunk
     *
     * @return list<array<string, mixed>>
     */
    private static function partsOf(array $chunk): array
    {
        $parts = $chunk['candidates'][0]['content']['parts'] ?? [];

        return is_array($parts) ? array_values(array_filter($parts, 'is_array')) : [];
    }

    /**
     * Streamed text arrives in pieces; one text part per run of them, keeping
     * a thought signature that came with any piece.
     *
     * @param list<array<string, mixed>> $parts
     * @return list<array<string, mixed>>
     */
    private static function mergeText(array $parts): array
    {
        $out = [];
        foreach ($parts as $part) {
            $isText = isset($part['text']) && !isset($part['functionCall']);
            $last = $out === [] ? null : $out[count($out) - 1];
            if ($isText && $last !== null && isset($last['text']) && !isset($last['functionCall'])
                && ($last['thought'] ?? false) === ($part['thought'] ?? false)) {
                $merged = $last;
                $merged['text'] = (string) $last['text'] . (string) $part['text'];
                if (isset($part['thoughtSignature'])) {
                    $merged['thoughtSignature'] = $part['thoughtSignature'];
                }
                $out[count($out) - 1] = $merged;
                continue;
            }
            $out[] = $part;
        }

        return $out;
    }

    /** @param array<string, mixed> $call */
    private static function callOf(array $call, int $n): ToolCall
    {
        $args = $call['args'] ?? [];
        $id = is_string($call['id'] ?? null) && $call['id'] !== '' ? $call['id'] : self::OUR_ID . $n;

        return new ToolCall($id, (string) ($call['name'] ?? ''), is_array($args) ? $args : []);
    }
}
