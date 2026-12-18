<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

use Whity\Sdk\Ai\ModelRefused;

/**
 * One call to a provider's API with timeouts, retries and plain errors
 * (WHIT-1631).
 *
 * RETRIES. A timeout, a failed connection, 408, 429, 5xx and 529 are tried
 * again, twice at most, after the `retry-after` the provider gave (capped at
 * 20 seconds) or 1 then 2 seconds. A stream that already handed on a piece is
 * never tried again: the caller has shown it to someone.
 *
 * ERRORS. Every failure becomes a {@see ModelRefused} with a stable reason and
 * the provider's own words, cut short, with the key and anything shaped like a
 * key taken out. Neither the key nor the request body reaches a message, a log
 * or an exception.
 */
final class ProviderCall
{
    private const RETRY_STATUSES = [408, 429, 500, 502, 503, 504, 529];
    private const MAX_WAIT = 20;
    private const MESSAGE_LENGTH = 300;

    /** @var callable(int): void */
    private $sleep;

    /** @param (callable(int): void)|null $sleep seconds; tests pass a recorder */
    public function __construct(
        private readonly AiHttp $http,
        private readonly int $timeoutSeconds = 120,
        private readonly int $retries = 2,
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * @param array<string, string>        $headers
     * @param array<string, mixed>         $body
     * @param (callable(string): void)|null $onChunk
     *
     * @throws ModelRefused
     */
    public function post(string $provider, string $url, array $headers, array $body, string $key, ?callable $onChunk = null): AiHttpAnswer
    {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $handedOn = false;
        $relay = $onChunk === null ? null : static function (string $chunk) use (&$handedOn, $onChunk): void {
            $handedOn = true;
            $onChunk($chunk);
        };
        $headers['content-type'] = 'application/json';

        for ($attempt = 0; ; $attempt++) {
            $canRetry = $attempt < $this->retries;
            try {
                $answer = $this->http->post($url, $headers, $json, $this->timeoutSeconds, $relay);
            } catch (AiHttpFailure $e) {
                if ($canRetry && !$handedOn) {
                    ($this->sleep)(2 ** $attempt);
                    continue;
                }
                throw new ModelRefused(
                    $e->timedOut ? ModelRefused::TIMEOUT : ModelRefused::UNAVAILABLE,
                    $e->timedOut ? 'The model took too long to answer.' : 'Could not reach the model provider.',
                    $provider,
                );
            }
            if ($answer->ok()) {
                return $answer;
            }
            $retryAfter = self::retryAfter($answer);
            if ($canRetry && !$handedOn && in_array($answer->status, self::RETRY_STATUSES, true)) {
                ($this->sleep)(min(self::MAX_WAIT, $retryAfter ?? 2 ** $attempt));
                continue;
            }
            throw self::refusal($provider, $answer, $key, $retryAfter);
        }
    }

    /** The refusal for an answer that is not 2xx. */
    public static function refusal(string $provider, AiHttpAnswer $answer, string $key, ?int $retryAfter = null): ModelRefused
    {
        $said = self::providerMessage($answer->body, $key);
        $reason = match (true) {
            $answer->status === 401, $answer->status === 403 => ModelRefused::KEY_REJECTED,
            $answer->status === 400 && str_contains($answer->body, 'API_KEY_INVALID') => ModelRefused::KEY_REJECTED,
            $answer->status === 429 => ModelRefused::RATE_LIMITED,
            $answer->status === 408 => ModelRefused::TIMEOUT,
            $answer->status >= 500 => ModelRefused::UNAVAILABLE,
            default => ModelRefused::BAD_REQUEST,
        };
        $words = match ($reason) {
            ModelRefused::KEY_REJECTED => 'The provider did not accept the key.',
            ModelRefused::RATE_LIMITED => 'The provider asked to slow down.',
            ModelRefused::TIMEOUT => 'The model took too long to answer.',
            ModelRefused::UNAVAILABLE => 'The model provider is busy or failing.',
            default => 'The provider could not use the request.',
        };

        return new ModelRefused($reason, $said === '' ? $words : $words . ' ' . $said, $provider, $retryAfter);
    }

    /** A streamed `error` event, as a refusal. */
    public static function streamError(string $provider, string $type, string $message, string $key): ModelRefused
    {
        $reason = match ($type) {
            'overloaded_error', 'api_error', 'UNAVAILABLE', 'INTERNAL' => ModelRefused::UNAVAILABLE,
            'rate_limit_error', 'RESOURCE_EXHAUSTED' => ModelRefused::RATE_LIMITED,
            'authentication_error', 'permission_error', 'PERMISSION_DENIED', 'UNAUTHENTICATED' => ModelRefused::KEY_REJECTED,
            default => ModelRefused::BAD_REQUEST,
        };

        return new ModelRefused($reason, 'The model stopped with an error. ' . self::scrub($message, $key), $provider);
    }

    /** Takes the key, and anything that looks like a provider key, out of a text. */
    public static function scrub(string $text, string $key): string
    {
        if ($key !== '') {
            $text = str_replace($key, '[key]', $text);
        }
        $text = (string) preg_replace('/sk-ant-[A-Za-z0-9_-]+|AIza[0-9A-Za-z_-]{20,}|\bsk-[A-Za-z0-9_-]{16,}/', '[key]', $text);
        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        return mb_strlen($text) > self::MESSAGE_LENGTH ? mb_substr($text, 0, self::MESSAGE_LENGTH) . '…' : $text;
    }

    private static function providerMessage(string $body, string $key): string
    {
        $decoded = json_decode($body, true);
        $message = is_array($decoded) ? ($decoded['error']['message'] ?? null) : null;
        if (is_array($decoded) && isset($decoded[0]['error']['message'])) {
            $message = $decoded[0]['error']['message'];
        }

        return is_string($message) ? self::scrub($message, $key) : '';
    }

    private static function retryAfter(AiHttpAnswer $answer): ?int
    {
        $value = $answer->headers['retry-after'] ?? null;
        if ($value === null || !is_numeric($value)) {
            return null;
        }

        return max(1, (int) ceil((float) $value));
    }
}
