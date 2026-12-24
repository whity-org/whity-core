<?php

declare(strict_types=1);

namespace Whity\Http\Middleware;

use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\ApiKeys\ApiKeys;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Keys\KeyLockout;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\Usage\UsageLedger;
use Whity\Core\Usage\UsageMeters;
use Whity\Mcp\Tools\McpCallKeys;
use Whity\Sdk\Http\PrivateAnswer;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;
use Whity\Sdk\Http\StreamedResponse;

/**
 * What every call made with an API key goes through once it is let in
 * (WHIT-1497, design section 46 §3.2). Does nothing to any other request.
 *
 * `Idempotency-Key`: a POST that carries one runs at most once for that key in
 * a day. The same call again gets the first answer back, with
 * `Idempotency-Replayed: true`, and nothing runs. The store is the one MCP
 * calls already use ({@see McpCallKeys}), with the API key as the caller.
 *
 *   - the first is still running: 409 with `Retry-After`;
 *   - the same key with another address or body: 422;
 *   - the first was refused (4xx) or the service was not ready (503), so
 *     nothing happened: the key is free to try again;
 *   - anything else is the answer for a day, a 500 included, because what it
 *     did before it stopped is not known.
 *
 * An answer sent with `Cache-Control: no-store` ({@see PrivateAnswer}) or over
 * 1 MB is not kept: the same call again is told that it already ran (409).
 *
 * Counting: a call is counted on the key's day and on the workspace's
 * `api.calls` meter, which only warns. A replay is counted on the key's day
 * alone. The first call of a day is written to the audit log.
 */
final class ApiKeyCalls
{
    public const HEADER = 'Idempotency-Key';
    public const REPLAYED = 'Idempotency-Replayed';

    /** The headers of an answer that are part of it, so a replay has them too. */
    private const KEPT_HEADERS = ['content-type', 'content-disposition', 'location'];

    /** The largest answer kept for a retry. A bigger one is a download, not the result of a change. */
    private const MAX_STORED_BYTES = 1048576;

    /** @param \Closure(int): string $todayFor the workspace's date today, `Y-m-d` */
    public function __construct(
        private readonly McpCallKeys $calls,
        private readonly ApiKeys $keys,
        private readonly UsageLedger $usage,
        private readonly KeyLockout $lockout,
        private readonly \Closure $todayFor,
        private readonly ?AuditLoggerInterface $audit = null,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        $key = ActiveApiKey::current();
        if ($key === null) {
            return $next($request);
        }
        $idempotency = $request->getHeader(self::HEADER);
        if ($idempotency === null || strtoupper($request->getMethod()) !== 'POST') {
            $response = $next($request);
            $this->count($request, $key, true);

            return $response;
        }

        return $this->once($request, $next, $key, trim($idempotency));
    }

    private function once(Request $request, callable $next, ActiveApiKey $key, string $idempotency): Response
    {
        if ($idempotency === '' || strlen($idempotency) > McpCallKeys::MAX_KEY_LENGTH || preg_match('/^[\x21-\x7E]+$/D', $idempotency) !== 1) {
            return Response::error(
                sprintf('%s is 1 to %d letters, digits or symbols with no spaces, such as a UUID.', self::HEADER, McpCallKeys::MAX_KEY_LENGTH),
                400,
                ['code' => 'idempotency_key_invalid']
            );
        }
        $claim = $this->calls->claim($key->tenantId, 'api_key:' . $key->keyId, 'POST', $idempotency, self::fingerprint($request));
        if ($claim['state'] === 'mismatch') {
            return Response::error(
                sprintf('This %s was already used for a different call. Use a new one for each thing you make.', self::HEADER),
                422,
                ['code' => 'idempotency_key_reused']
            );
        }
        if ($claim['state'] === 'running') {
            return Response::error('The first call with this key is still running. Try again in a moment.', 409, ['code' => 'idempotency_key_running'])
                ->withHeaders(['Retry-After' => '2']);
        }
        if ($claim['state'] === 'done') {
            $this->count($request, $key, false);

            return self::replay($claim['result']);
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            // What ran before it stopped is not known, so it does not run again.
            $this->calls->finish($claim['id'], $key->tenantId, self::stored(Response::error('Internal Server Error', 500)));
            throw $e;
        }
        $status = $response->getStatusCode();
        if (($status >= 400 && $status < 500) || $status === 503) {
            $this->calls->release($claim['id'], $key->tenantId);
        } else {
            $this->calls->finish($claim['id'], $key->tenantId, self::stored($response));
        }
        $this->count($request, $key, true);

        return $response;
    }

    /** The call itself: its address and everything in its body, files included. */
    private static function fingerprint(Request $request): string
    {
        $query = $_GET;
        ksort($query);
        $files = [];
        foreach ($_FILES as $field => $file) {
            foreach ((array) ($file['tmp_name'] ?? []) as $i => $path) {
                $files[$field . ':' . $i] = is_string($path) && is_file($path) ? (string) hash_file('sha256', $path) : '';
            }
        }

        return hash('sha256', (string) json_encode([
            $request->getPath(),
            $query,
            hash('sha256', $request->getBody()),
            $request->getBody() === '' ? $_POST : [],
            $files,
        ], JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** @return array<string, mixed> */
    private static function stored(Response $response): array
    {
        $body = $response->getBody();
        $private = PrivateAnswer::isMarked($response);
        $keep = !$private && !$response instanceof StreamedResponse && strlen($body) <= self::MAX_STORED_BYTES;
        $text = $keep && mb_check_encoding($body, 'UTF-8');

        return [
            'status' => $response->getStatusCode(),
            'headers' => $keep ? array_intersect_key($response->getHeaders(), array_flip(self::KEPT_HEADERS)) : [],
            'body' => !$keep ? null : ($text ? $body : base64_encode($body)),
            'base64' => $keep && !$text,
            'private' => $private,
        ];
    }

    private static function replay(mixed $stored): Response
    {
        if (!is_array($stored) || !is_string($stored['body'] ?? null)) {
            $why = is_array($stored) && ($stored['private'] ?? false) === true
                ? 'This call already ran, and its answer was handed over then. The answer is private, so no copy was kept.'
                : 'This call already ran, and its answer was too large to keep. Read what it made instead.';

            return Response::error($why, 409, ['code' => 'idempotency_answer_not_kept'])
                ->withHeaders([self::REPLAYED => 'true']);
        }
        $body = ($stored['base64'] ?? false) === true ? (string) base64_decode($stored['body'], true) : $stored['body'];

        $headers = is_array($stored['headers'] ?? null) ? array_filter($stored['headers'], is_string(...)) : [];

        return new Response((int) ($stored['status'] ?? 200), $body, [self::REPLAYED => 'true'] + $headers);
    }

    private function count(Request $request, ActiveApiKey $key, bool $ran): void
    {
        try {
            $day = ($this->todayFor)($key->tenantId);
            $agent = $request->getHeader('User-Agent');
            $first = $this->keys->recordUse($key->tenantId, $key->keyId, $day, $this->lockout->ipHash(ClientIp::fromRequest($request)), $agent);
            if ($ran) {
                $this->usage->add($key->tenantId, UsageMeters::API_CALLS, 1, UsageMeters::CALLS_API);
            }
            if ($first) {
                $this->audit?->record('api_key.used', [
                    'tenant_id' => $key->tenantId,
                    'actor_user_id' => $key->profileId,
                    'target_type' => 'api_key',
                    'target_id' => $key->keyId,
                    'metadata' => ['name' => $key->name, 'day' => $day, 'agent' => mb_substr(mb_scrub((string) $agent, 'UTF-8'), 0, 120)],
                ]);
            }
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[ApiKeyCalls] counting a call failed', $e);
        }
    }
}
