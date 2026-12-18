<?php

declare(strict_types=1);

namespace Tests\Core\Ai;

use PHPUnit\Framework\TestCase;
use Whity\Core\Ai\AnthropicProvider;
use Whity\Core\Ai\ProviderCall;
use Whity\Sdk\Ai\ModelEvent;
use Whity\Sdk\Ai\ModelMessage;
use Whity\Sdk\Ai\ModelPart;
use Whity\Sdk\Ai\ModelRefused;
use Whity\Sdk\Ai\ModelReply;
use Whity\Sdk\Ai\ModelRequest;
use Whity\Sdk\Ai\ModelTool;
use Whity\Sdk\Ai\ToolCall;

/**
 * The Anthropic Messages API adapter (WHIT-1631), against a scripted HTTP.
 * The key below is not a key; no real provider is called.
 */
final class AnthropicProviderTest extends TestCase
{
    private const KEY = 'sk-ant-test-not-a-real-key-0000000000';

    private FakeAiHttp $http;

    protected function setUp(): void
    {
        $this->http = new FakeAiHttp();
    }

    public function testSendsTheMessagesApiShapeWithTheKeyOnlyInItsHeader(): void
    {
        $this->http->answer(200, self::message([['type' => 'text', 'text' => 'Two bookings today.']], 'end_turn'));
        $request = new ModelRequest(
            [ModelMessage::user('What is on today?')],
            system: 'You are the Example Bakery assistant.',
            tools: [new ModelTool('list_bookings', 'The day\'s bookings', ['type' => 'object', 'properties' => ['day' => ['type' => 'string']]])],
            effort: 'low',
        );

        $reply = $this->provider()->send($request, 'claude-haiku-5-5', self::KEY);

        $sent = $this->http->last();
        $this->assertSame('https://api.anthropic.com/v1/messages', $sent['url']);
        $this->assertSame(self::KEY, $sent['headers']['x-api-key']);
        $this->assertSame('2026-10-21', $sent['headers']['anthropic-version']);
        $this->assertSame('claude-haiku-5-5', $sent['body']['model']);
        $this->assertSame('You are the Example Bakery assistant.', $sent['body']['system']);
        $this->assertSame([['role' => 'user', 'content' => [['type' => 'text', 'text' => 'What is on today?']]]], $sent['body']['messages']);
        $this->assertSame('list_bookings', $sent['body']['tools'][0]['name']);
        $this->assertSame(['effort' => 'low'], $sent['body']['output_config']);
        // API version 2026-10-21 refuses sampling parameters; Haiku has no server-side fallback.
        $this->assertArrayNotHasKey('temperature', $sent['body']);
        $this->assertArrayNotHasKey('fallbacks', $sent['body']);
        $this->assertStringNotContainsString(self::KEY, json_encode($sent['body']) ?: '');

        $this->assertSame('Two bookings today.', $reply->text);
        $this->assertSame(ModelReply::END, $reply->stopReason);
        $this->assertSame(12, $reply->usage->inputTokens);
        $this->assertSame(5, $reply->usage->outputTokens);
        $this->assertSame(3, $reply->usage->cacheReadTokens);
        $this->assertSame(2, $reply->usage->cacheWriteTokens);
    }

    public function testOpusAndSonnetFallBackOnTheServerOnlyAgainstAnthropicItself(): void
    {
        $this->http->answer(200, self::message([['type' => 'text', 'text' => 'ok']], 'end_turn'));
        $this->provider()->send(new ModelRequest([ModelMessage::user('Hi')]), 'claude-opus-5-5', self::KEY);
        $this->assertSame('default', $this->http->last()['body']['fallbacks']);
        $this->assertSame('server-side-fallback-2026-07-01', $this->http->last()['headers']['anthropic-beta']);

        // Through a gateway (ADR 0003), the plain request.
        $this->http->answer(200, self::message([['type' => 'text', 'text' => 'ok']], 'end_turn'));
        (new AnthropicProvider(new ProviderCall($this->http, 30, 0), 'https://id.example.test/assistant'))
            ->send(new ModelRequest([ModelMessage::user('Hi')]), 'claude-opus-5-5', self::KEY);
        $this->assertSame('https://id.example.test/assistant/v1/messages', $this->http->last()['url']);
        $this->assertArrayNotHasKey('fallbacks', $this->http->last()['body']);
        $this->assertArrayNotHasKey('anthropic-beta', $this->http->last()['headers']);
        // Whity ID's gateway reads its assistant key as a bearer.
        $this->assertSame('Bearer ' . self::KEY, $this->http->last()['headers']['authorization']);
    }

    public function testAnthropicItselfGetsNoBearer(): void
    {
        $this->http->answer(200, self::message([['type' => 'text', 'text' => 'ok']], 'end_turn'));
        $this->provider()->send(new ModelRequest([ModelMessage::user('Hi')]), 'claude-haiku-5-5', self::KEY);
        $this->assertArrayNotHasKey('authorization', $this->http->last()['headers']);
    }

    public function testToolCallsComeBackUnrunAndThinkingIsSentBackUnchanged(): void
    {
        $thinking = ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-1'];
        $toolUse = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'make_booking', 'input' => ['when' => '10:00']];
        $this->http->answer(200, self::message([$thinking, ['type' => 'text', 'text' => 'I will book it.'], $toolUse], 'tool_use'));

        $first = new ModelRequest([ModelMessage::user('Book Amro at ten')]);
        $reply = $this->provider()->send($first, 'claude-sonnet-5-5', self::KEY);

        $this->assertSame(ModelReply::TOOL_CALLS, $reply->stopReason);
        $this->assertEquals([new ToolCall('toolu_1', 'make_booking', ['when' => '10:00'])], $reply->toolCalls);
        $this->assertSame(ModelPart::OPAQUE, $reply->parts[0]->type);

        $this->http->answer(200, self::message([['type' => 'text', 'text' => 'Sent for approval.']], 'end_turn'));
        $this->provider()->send(new ModelRequest([
            ModelMessage::user('Book Amro at ten'),
            ModelMessage::fromReply($reply),
            ModelMessage::toolResults(ModelPart::toolResult($reply->toolCalls[0], 'Waiting for a person to approve.')),
        ]), 'claude-sonnet-5-5', self::KEY);

        $messages = $this->http->last()['body']['messages'];
        $this->assertSame([$thinking, ['type' => 'text', 'text' => 'I will book it.'], $toolUse], $messages[1]['content']);
        $this->assertSame(
            [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => 'Waiting for a person to approve.', 'is_error' => false]],
            $messages[2]['content'],
        );
    }

    public function testAStreamHandsTextOnAsItArrivesHoweverTheBytesAreSplit(): void
    {
        $events = implode('', [
            self::sse('message_start', ['type' => 'message_start', 'message' => ['model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 40, 'output_tokens' => 1]]]),
            self::sse('content_block_start', ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]),
            self::sse('content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Two ']]),
            self::sse('content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'bookings.']]),
            self::sse('content_block_stop', ['type' => 'content_block_stop', 'index' => 0]),
            self::sse('content_block_start', ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'list_bookings', 'input' => []]]),
            self::sse('content_block_delta', ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"day":']]),
            self::sse('content_block_delta', ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '"2026-12-19"}']]),
            self::sse('content_block_stop', ['type' => 'content_block_stop', 'index' => 1]),
            self::sse('message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 22]]),
            self::sse('message_stop', ['type' => 'message_stop']),
        ]);
        $this->http->stream(str_split($events, 7));

        $seen = [];
        $reply = $this->provider()->send(new ModelRequest([ModelMessage::user('Today?')]), 'claude-sonnet-5-5', self::KEY, function (ModelEvent $event) use (&$seen): void {
            $seen[] = $event->type === ModelEvent::TEXT ? $event->text : 'call:' . $event->toolCall?->name;
        });

        $this->assertTrue($this->http->last()['body']['stream']);
        $this->assertSame(['Two ', 'bookings.', 'call:list_bookings'], $seen);
        $this->assertSame('Two bookings.', $reply->text);
        $this->assertSame(['day' => '2026-12-19'], $reply->toolCalls[0]->input);
        $this->assertSame(ModelReply::TOOL_CALLS, $reply->stopReason);
        $this->assertSame(40, $reply->usage->inputTokens);
        $this->assertSame(22, $reply->usage->outputTokens);
    }

    public function testAnErrorInTheStreamIsARefusalWithoutTheKey(): void
    {
        $this->http->stream([self::sse('error', ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded for ' . self::KEY]])]);

        try {
            $this->provider()->send(new ModelRequest([ModelMessage::user('Hi')]), 'claude-haiku-5-5', self::KEY, static fn () => null);
            $this->fail('An error event refuses.');
        } catch (ModelRefused $e) {
            $this->assertSame(ModelRefused::UNAVAILABLE, $e->reason);
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }

    public function testADeclinedRequestIsAReplyNotAnError(): void
    {
        $this->http->answer(200, self::message([], 'refusal'));

        $reply = $this->provider()->send(new ModelRequest([ModelMessage::user('...')]), 'claude-opus-5-5', self::KEY);

        $this->assertSame(ModelReply::REFUSED, $reply->stopReason);
        $this->assertSame('', $reply->text);
    }

    public function testCountsTokensAndTestsAKeyWithTheFreeCounter(): void
    {
        $this->http->answer(200, ['input_tokens' => 321]);
        $this->assertSame(321, $this->provider()->countTokens(new ModelRequest([ModelMessage::user('Hi')]), 'claude-opus-5-5', self::KEY));
        $this->assertSame('https://api.anthropic.com/v1/messages/count_tokens', $this->http->last()['url']);
        $this->assertArrayNotHasKey('max_tokens', $this->http->last()['body']);

        $this->http->answer(401, ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']]);
        try {
            $this->provider()->test(self::KEY);
            $this->fail('A key the provider turns down refuses.');
        } catch (ModelRefused $e) {
            $this->assertSame(ModelRefused::KEY_REJECTED, $e->reason);
            $this->assertSame('claude-haiku-5-5', $this->http->last()['body']['model']);
        }
    }

    private function provider(): AnthropicProvider
    {
        return new AnthropicProvider(new ProviderCall($this->http, 30, 0));
    }

    /**
     * @param list<array<string, mixed>> $content
     *
     * @return array<string, mixed>
     */
    private static function message(array $content, string $stop): array
    {
        return [
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test',
            'content' => $content, 'stop_reason' => $stop,
            'usage' => ['input_tokens' => 12, 'output_tokens' => 5, 'cache_read_input_tokens' => 3, 'cache_creation_input_tokens' => 2],
        ];
    }

    /** @param array<string, mixed> $data */
    private static function sse(string $event, array $data): string
    {
        return "event: {$event}\ndata: " . json_encode($data) . "\n\n";
    }
}
