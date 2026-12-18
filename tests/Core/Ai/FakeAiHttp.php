<?php

declare(strict_types=1);

namespace Tests\Core\Ai;

use Whity\Core\Ai\AiHttp;
use Whity\Core\Ai\AiHttpAnswer;
use Whity\Core\Ai\AiHttpFailure;

/**
 * The providers' HTTP from a script (WHIT-1631). Nothing opens a socket and no
 * real provider is ever called; every request is kept for the test to read.
 *
 * A scripted answer is an {@see AiHttpAnswer}, an {@see AiHttpFailure} to
 * throw, or a list of chunks to stream (status 200).
 */
final class FakeAiHttp implements AiHttp
{
    /** @var list<AiHttpAnswer|AiHttpFailure|list<string>> */
    private array $script = [];
    /** @var list<array{url: string, headers: array<string, string>, body: array<string, mixed>}> */
    public array $requests = [];

    /**
     * @param array<string, mixed>|string $body
     * @param array<string, string> $headers
     */
    public function answer(int $status, array|string $body, array $headers = []): self
    {
        $this->script[] = new AiHttpAnswer($status, is_string($body) ? $body : (string) json_encode($body), $headers);

        return $this;
    }

    /** @param list<string> $chunks */
    public function stream(array $chunks): self
    {
        $this->script[] = $chunks;

        return $this;
    }

    public function fail(bool $timedOut = false): self
    {
        $this->script[] = new AiHttpFailure('Could not reach the host.', $timedOut);

        return $this;
    }

    public function post(string $url, array $headers, string $body, int $timeoutSeconds, ?callable $onChunk = null): AiHttpAnswer
    {
        $decoded = json_decode($body, true);
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => is_array($decoded) ? $decoded : []];
        $next = array_shift($this->script);
        if ($next === null) {
            throw new \LogicException('FakeAiHttp: no answer left for ' . $url);
        }
        if ($next instanceof AiHttpFailure) {
            throw $next;
        }
        if (is_array($next)) {
            if ($onChunk === null) {
                throw new \LogicException('FakeAiHttp: a stream was scripted for a call that does not stream.');
            }
            foreach ($next as $chunk) {
                $onChunk($chunk);
            }

            return new AiHttpAnswer(200, '');
        }

        return $next;
    }

    /** @return array{url: string, headers: array<string, string>, body: array<string, mixed>} */
    public function last(): array
    {
        return $this->requests[count($this->requests) - 1];
    }
}
