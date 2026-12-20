<?php

declare(strict_types=1);

namespace Tests\Core\Ai;

use PHPUnit\Framework\TestCase;
use Whity\Core\Ai\ProviderCall;
use Whity\Sdk\Ai\ModelRefused;

/** Timeouts, retries and errors that never carry a key (WHIT-1631). */
final class ProviderCallTest extends TestCase
{
    private const KEY = 'sk-ant-test-not-a-real-key-1111111111';

    /** @var list<int> */
    private array $waited = [];

    public function testRetriesARateLimitAfterTheWaitTheProviderAskedFor(): void
    {
        $http = (new FakeAiHttp())->answer(429, '{}', ['retry-after' => '7'])->answer(200, '{"ok":true}');

        $answer = $this->call($http)->post('anthropic', 'https://api.example.test', [], ['a' => 1], self::KEY);

        $this->assertSame(200, $answer->status);
        $this->assertSame([7], $this->waited);
        $this->assertCount(2, $http->requests);
    }

    public function testGivesUpAfterTwoRetriesWithAPlainReason(): void
    {
        $http = (new FakeAiHttp())->answer(529, '{}')->answer(503, '{}')->answer(500, '{"error":{"message":"boom"}}');

        try {
            $this->call($http)->post('anthropic', 'https://api.example.test', [], [], self::KEY);
            $this->fail('Three failures refuse.');
        } catch (ModelRefused $e) {
            $this->assertSame(ModelRefused::UNAVAILABLE, $e->reason);
            $this->assertSame([1, 2], $this->waited);
            $this->assertStringContainsString('boom', $e->getMessage());
        }
    }

    public function testATurnedDownKeyIsNotRetriedAndNotEchoed(): void
    {
        $http = (new FakeAiHttp())->answer(401, ['error' => ['message' => 'Key ' . self::KEY . ' and sk-ant-other0000 are invalid']]);

        try {
            $this->call($http)->post('anthropic', 'https://api.example.test', ['x-api-key' => self::KEY], [], self::KEY);
            $this->fail('A 401 refuses.');
        } catch (ModelRefused $e) {
            $this->assertSame(ModelRefused::KEY_REJECTED, $e->reason);
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            $this->assertStringNotContainsString('sk-ant-other', $e->getMessage());
            $this->assertSame([], $this->waited);
        }
    }

    public function testATimeoutIsRetriedThenRefusedAsATimeout(): void
    {
        $http = (new FakeAiHttp())->fail(true)->fail(true)->fail(true);

        try {
            $this->call($http)->post('google', 'https://api.example.test', [], [], self::KEY);
            $this->fail('Three timeouts refuse.');
        } catch (ModelRefused $e) {
            $this->assertSame(ModelRefused::TIMEOUT, $e->reason);
            $this->assertSame('google', $e->provider);
            $this->assertCount(3, $http->requests);
        }
    }

    public function testABadRequestIsNotRetried(): void
    {
        $http = (new FakeAiHttp())->answer(400, ['error' => ['message' => 'model: not found']]);

        try {
            $this->call($http)->post('anthropic', 'https://api.example.test', [], [], self::KEY);
            $this->fail('A 400 refuses.');
        } catch (ModelRefused $e) {
            $this->assertSame(ModelRefused::BAD_REQUEST, $e->reason);
            $this->assertCount(1, $http->requests);
        }
    }

    private function call(FakeAiHttp $http): ProviderCall
    {
        return new ProviderCall($http, 30, 2, function (int $seconds): void {
            $this->waited[] = $seconds;
        });
    }
}
