<?php

declare(strict_types=1);

namespace Tests\Core\Ai;

use PHPUnit\Framework\TestCase;
use Whity\Core\Ai\GeminiProvider;
use Whity\Core\Ai\ProviderCall;
use Whity\Sdk\Ai\ModelEvent;
use Whity\Sdk\Ai\ModelMessage;
use Whity\Sdk\Ai\ModelPart;
use Whity\Sdk\Ai\ModelRefused;
use Whity\Sdk\Ai\ModelReply;
use Whity\Sdk\Ai\ModelRequest;
use Whity\Sdk\Ai\ModelTool;

/**
 * The Google Gemini API adapter (WHIT-1631), against a scripted HTTP. The key
 * below is not a key; no real provider is called.
 */
final class GeminiProviderTest extends TestCase
{
    private const KEY = 'AIzaTEST-not-a-real-key-000000000000';

    private FakeAiHttp $http;

    protected function setUp(): void
    {
        $this->http = new FakeAiHttp();
    }

    public function testSendsGenerateContentWithTheKeyInAHeaderNeverTheAddress(): void
    {
        $this->http->answer(200, self::answer([['text' => 'Two bookings today.']], 'STOP'));

        $reply = $this->provider()->send(new ModelRequest(
            [ModelMessage::user('What is on today?')],
            system: 'You are the Example Bakery assistant.',
            tools: [new ModelTool('list_bookings', 'The day\'s bookings')],
            maxTokens: 1000,
        ), 'gemini-4-neon', self::KEY);

        $sent = $this->http->last();
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-4-neon:generateContent', $sent['url']);
        $this->assertStringNotContainsString('key=', $sent['url']);
        $this->assertSame(self::KEY, $sent['headers']['x-goog-api-key']);
        $this->assertSame([['role' => 'user', 'parts' => [['text' => 'What is on today?']]]], $sent['body']['contents']);
        $this->assertSame(['parts' => [['text' => 'You are the Example Bakery assistant.']]], $sent['body']['systemInstruction']);
        $this->assertSame('list_bookings', $sent['body']['tools'][0]['functionDeclarations'][0]['name']);
        $this->assertSame(['maxOutputTokens' => 1000], $sent['body']['generationConfig']);

        $this->assertSame('Two bookings today.', $reply->text);
        $this->assertSame(ModelReply::END, $reply->stopReason);
        // 30 prompt tokens, 10 of them from the cache; 8 written and 4 thought.
        $this->assertSame(20, $reply->usage->inputTokens);
        $this->assertSame(10, $reply->usage->cacheReadTokens);
        $this->assertSame(12, $reply->usage->outputTokens);
    }

    public function testAGatewayGetsTheSamePathsUnderItsPrefixAndTheKeyAsABearer(): void
    {
        $this->http->answer(200, self::answer([['text' => 'ok']], 'STOP'));
        $this->assertArrayNotHasKey('authorization', $this->sendTo($this->provider())['headers']);

        $this->http->answer(200, self::answer([['text' => 'ok']], 'STOP'));
        $sent = $this->sendTo(new GeminiProvider(new ProviderCall($this->http, 30, 0), 'https://id.example.test/assistant/gemini/v1beta/'));
        $this->assertSame('https://id.example.test/assistant/gemini/v1beta/models/gemini-4-neon:generateContent', $sent['url']);
        $this->assertSame('Bearer ' . self::KEY, $sent['headers']['authorization']);

        // Only https: anything else is ignored and Google itself is used.
        $this->http->answer(200, self::answer([['text' => 'ok']], 'STOP'));
        $sent = $this->sendTo(new GeminiProvider(new ProviderCall($this->http, 30, 0), 'http://id.example.test/assistant'));
        $this->assertStringStartsWith('https://generativelanguage.googleapis.com/v1beta/', $sent['url']);
    }

    /** @return array{url: string, headers: array<string, string>, body: array<string, mixed>} */
    private function sendTo(GeminiProvider $provider): array
    {
        $provider->send(new ModelRequest([ModelMessage::user('Hi')]), 'gemini-4-neon', self::KEY);

        return $this->http->last();
    }

    public function testFunctionCallsKeepTheirSignatureForTheNextTurn(): void
    {
        $call = ['functionCall' => ['name' => 'make_booking', 'args' => ['when' => '10:00']], 'thoughtSignature' => 'c2lnbmF0dXJl'];
        $this->http->answer(200, self::answer([$call], 'STOP'));

        $reply = $this->provider()->send(new ModelRequest([ModelMessage::user('Book Awss at ten')]), 'gemini-4-carbon', self::KEY);

        $this->assertSame(ModelReply::TOOL_CALLS, $reply->stopReason);
        $this->assertSame('make_booking', $reply->toolCalls[0]->name);
        $this->assertStringStartsWith('whity_', $reply->toolCalls[0]->id);

        $this->http->answer(200, self::answer([['text' => 'Sent for approval.']], 'STOP'));
        $this->provider()->send(new ModelRequest([
            ModelMessage::user('Book Awss at ten'),
            ModelMessage::fromReply($reply),
            ModelMessage::toolResults(ModelPart::toolResult($reply->toolCalls[0], 'Declined by a person.', true)),
        ]), 'gemini-4-carbon', self::KEY);

        $contents = $this->http->last()['body']['contents'];
        $this->assertSame(['role' => 'model', 'parts' => [$call]], $contents[1]);
        // Our own id for the call is never sent to Google.
        $this->assertSame(
            ['functionResponse' => ['name' => 'make_booking', 'response' => ['error' => 'Declined by a person.']]],
            $contents[2]['parts'][0],
        );
    }

    public function testAStreamMergesTextPiecesAndHandsThemOn(): void
    {
        $chunks = [
            self::answer([['text' => 'Two ']], null, false),
            self::answer([['text' => 'bookings.', 'thoughtSignature' => 'c2ln']], 'STOP'),
        ];
        $raw = implode('', array_map(static fn (array $c): string => 'data: ' . json_encode($c) . "\r\n\r\n", $chunks));
        $this->http->stream(str_split($raw, 11));

        $seen = [];
        $reply = $this->provider()->send(new ModelRequest([ModelMessage::user('Today?')]), 'gemini-4-hydrogen', self::KEY, function (ModelEvent $e) use (&$seen): void {
            $seen[] = $e->text;
        });

        $this->assertStringEndsWith(':streamGenerateContent?alt=sse', $this->http->last()['url']);
        $this->assertSame(['Two ', 'bookings.'], $seen);
        $this->assertSame('Two bookings.', $reply->text);
        $this->assertCount(1, $reply->parts);
        $this->assertSame('c2ln', $reply->parts[0]->raw['thoughtSignature'] ?? null);
        $this->assertSame(20, $reply->usage->inputTokens);
    }

    public function testABlockedPromptOrUnsafeAnswerIsARefusedReply(): void
    {
        $this->http->answer(200, ['promptFeedback' => ['blockReason' => 'SAFETY']]);
        $blockedPrompt = $this->provider()->send(new ModelRequest([ModelMessage::user('...')]), 'gemini-4-neon', self::KEY);
        $this->assertSame(ModelReply::REFUSED, $blockedPrompt->stopReason);

        $this->http->answer(200, self::answer([], 'SAFETY'));
        $unsafeAnswer = $this->provider()->send(new ModelRequest([ModelMessage::user('...')]), 'gemini-4-neon', self::KEY);
        $this->assertSame(ModelReply::REFUSED, $unsafeAnswer->stopReason);
    }

    public function testAnInvalidKeyIsRejectedAndNeverEchoed(): void
    {
        $this->http->answer(400, ['error' => ['code' => 400, 'message' => 'API key not valid: ' . self::KEY, 'status' => 'INVALID_ARGUMENT', 'details' => [['reason' => 'API_KEY_INVALID']]]]);

        try {
            $this->provider()->test(self::KEY);
            $this->fail('An invalid key refuses.');
        } catch (ModelRefused $e) {
            $this->assertSame(ModelRefused::KEY_REJECTED, $e->reason);
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            $this->assertStringEndsWith('gemini-4-hydrogen:countTokens', $this->http->last()['url']);
        }
    }

    public function testCountsTokens(): void
    {
        $this->http->answer(200, ['totalTokens' => 55]);

        $this->assertSame(55, $this->provider()->countTokens(new ModelRequest([ModelMessage::user('Hi')]), 'gemini-4-neon', self::KEY));
        $this->assertSame('models/gemini-4-neon', $this->http->last()['body']['generateContentRequest']['model']);
    }

    private function provider(): GeminiProvider
    {
        return new GeminiProvider(new ProviderCall($this->http, 30, 0));
    }

    /**
     * @param list<array<string, mixed>> $parts
     *
     * @return array<string, mixed>
     */
    private static function answer(array $parts, ?string $finish, bool $usage = true): array
    {
        $candidate = ['content' => ['role' => 'model', 'parts' => $parts], 'index' => 0];
        if ($finish !== null) {
            $candidate['finishReason'] = $finish;
        }
        $answer = ['candidates' => [$candidate], 'modelVersion' => 'gemini-test'];
        if ($usage) {
            $answer['usageMetadata'] = ['promptTokenCount' => 30, 'cachedContentTokenCount' => 10, 'candidatesTokenCount' => 8, 'thoughtsTokenCount' => 4, 'totalTokenCount' => 42];
        }

        return $answer;
    }
}
