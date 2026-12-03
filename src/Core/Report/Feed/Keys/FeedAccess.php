<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Keys;

use Whity\Core\Store\SharedStoreInterface;
use Whity\Sdk\Http\Request;

/**
 * How a feed request proves who it is, and the limits it runs under
 * (WHIT-1470, design section 43 §5.4, §6.2, DF.12, DF.15).
 *
 * - A key comes in the Authorization header only: HTTP Basic with the user
 *   name `key` and the key as the password (what Power BI, Excel, Tableau and
 *   Qlik send), or `Bearer wfk_…` for scripts. A key in the address is
 *   refused, because addresses end up in logs and browser history.
 * - HTTPS only. Plain HTTP is refused before the key is read.
 * - Five failed keys from one address in a minute lock that address out of
 *   the feed for 15 minutes, the sign-in throttle's pattern.
 * - 60 requests a minute and 2 at once per key; 600 a minute per workspace.
 *
 * Counters live in the shared store, so every worker sees the same numbers.
 */
final class FeedAccess
{
    public const KEY_PER_MINUTE = 60;
    public const KEY_AT_ONCE = 2;
    public const WORKSPACE_PER_MINUTE = 600;
    public const FAILURES_BEFORE_LOCK = 5;
    public const LOCK_SECONDS = 900;

    public function __construct(
        private readonly SharedStoreInterface $store,
        private readonly string $ipPepper,
    ) {
    }

    /**
     * The key in the Authorization header, or null when there is none.
     * Basic with any user name but `key` is not a feed key.
     */
    public static function secretFrom(Request $request): ?string
    {
        $header = trim((string) $request->getHeader('Authorization'));
        if ($header === '') {
            return null;
        }
        if (stripos($header, 'Bearer ') === 0) {
            return trim(substr($header, 7));
        }
        if (stripos($header, 'Basic ') === 0) {
            $decoded = base64_decode(trim(substr($header, 6)), true);
            if (!is_string($decoded) || !str_contains($decoded, ':')) {
                return '';
            }
            [$user, $password] = explode(':', $decoded, 2);

            return strtolower(trim($user)) === 'key' ? $password : '';
        }

        return '';
    }

    /**
     * Whether the address carries something that looks like a key.
     *
     * @param array<string, string> $query
     */
    public static function keyInAddress(array $query): bool
    {
        foreach ($query as $name => $value) {
            $lower = strtolower((string) $name);
            if (str_contains($value, FeedKeys::PREFIX) || in_array($lower, ['key', 'api_key', 'apikey', 'token', 'access_token', 'feed_key'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the request reached us over HTTPS: directly, or through the
     * web app's forwarder, which states the scheme the client used.
     * `$allowLocalHttp` lets a development server on localhost answer over
     * plain HTTP; production never passes it.
     */
    public static function isHttps(Request $request, bool $allowLocalHttp): bool
    {
        if (strtolower(trim((string) $request->getHeader('X-Forwarded-Proto'))) === 'https') {
            return true;
        }
        if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        if (!$allowLocalHttp) {
            return false;
        }
        $host = \Whity\Core\Http\RequestHost::fromRequest($request);

        return preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $host) === 1;
    }

    /** The address, hashed with the deployment's pepper; never stored in the clear. */
    public function ipHash(?string $ip): ?string
    {
        return $ip === null || $ip === '' ? null : hash_hmac('sha256', $ip, $this->ipPepper);
    }

    /** Seconds until a locked-out address may try again, or null. */
    public function lockedFor(?string $ipHash): ?int
    {
        if ($ipHash === null || $this->store->count('feed:lock:' . $ipHash) === 0) {
            return null;
        }

        return max(1, $this->store->ttl('feed:lock:' . $ipHash));
    }

    /** Counts a failed key from this address; the fifth in a minute locks it out. */
    public function failed(?string $ipHash): void
    {
        if ($ipHash === null) {
            return;
        }
        $failures = $this->store->increment('feed:fail:' . $ipHash . ':' . intdiv(time(), 60), 120);
        if ($failures >= self::FAILURES_BEFORE_LOCK && $this->store->count('feed:lock:' . $ipHash) === 0) {
            $this->store->increment('feed:lock:' . $ipHash, self::LOCK_SECONDS);
        }
    }

    /** Maximum concurrent feed requests across a single workspace (#2673). */
    public const WORKSPACE_AT_ONCE = 12;

    /**
     * Takes one request against the key's and the workspace's limits. Answers
     * null when it may go ahead (and must then be {@see release()}d), or the
     * seconds to wait.
     */
    public function admit(int $tenantId, int $keyId): ?int
    {
        $minute = intdiv(time(), 60);
        $wait = 60 - (time() % 60);
        if ($this->store->increment('feed:rpm:k:' . $keyId . ':' . $minute, 120) > self::KEY_PER_MINUTE) {
            return $wait;
        }
        if ($this->store->increment('feed:rpm:t:' . $tenantId . ':' . $minute, 120) > self::WORKSPACE_PER_MINUTE) {
            return $wait;
        }
        if ($this->store->increment('feed:busy:' . $keyId, 60) > self::KEY_AT_ONCE) {
            $this->store->decrement('feed:busy:' . $keyId);

            return 2;
        }
        if ($this->store->increment('feed:busy:t:' . $tenantId, 60) > self::WORKSPACE_AT_ONCE) {
            $this->store->decrement('feed:busy:t:' . $tenantId);
            $this->store->decrement('feed:busy:' . $keyId);

            return 2;
        }

        return null;
    }

    /** Ends a request {@see admit()} let in. */
    public function release(int $keyId, ?int $tenantId = null): void
    {
        $this->store->decrement('feed:busy:' . $keyId);
        if ($tenantId !== null) {
            $this->store->decrement('feed:busy:t:' . $tenantId);
        }
    }
}
