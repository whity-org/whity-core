<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

/**
 * How the model providers reach their APIs (WHIT-1631). One POST, answered
 * whole or, with `$onChunk`, streamed as it arrives.
 *
 * Tests answer from a script ({@see \Whity\Tests\Core\Ai\FakeAiHttp}); nothing
 * in a test opens a socket or calls a real provider. In production it is
 * {@see CurlAiHttp}.
 */
interface AiHttp
{
    /**
     * @param array<string, string>        $headers
     * @param (callable(string): void)|null $onChunk Given the body piece by piece when the answer is 2xx;
     *                                               any other answer comes back whole in the body.
     *
     * @throws AiHttpFailure When no answer came at all (could not connect, timed out).
     */
    public function post(string $url, array $headers, string $body, int $timeoutSeconds, ?callable $onChunk = null): AiHttpAnswer;
}
