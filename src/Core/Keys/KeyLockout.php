<?php

declare(strict_types=1);

namespace Whity\Core\Keys;

use Whity\Core\Store\SharedStoreInterface;

/**
 * Wrong keys from one address: five in a minute lock that address out of this
 * kind of key for 15 minutes, the sign-in throttle's pattern (DF.12, WHIT-1470;
 * API keys WHIT-1497).
 *
 * The counters live in the shared store, so every worker sees the same numbers,
 * and hold the address only as a hash with the deployment's pepper.
 */
final class KeyLockout
{
    public const FAILURES_BEFORE_LOCK = 5;
    public const LOCK_SECONDS = 900;

    /** @param string $namespace which kind of key: `feed` or `apikey` */
    public function __construct(
        private readonly SharedStoreInterface $store,
        private readonly string $ipPepper,
        private readonly string $namespace,
    ) {
    }

    /** The address, hashed with the deployment's pepper; never stored in the clear. */
    public function ipHash(?string $ip): ?string
    {
        return $ip === null || $ip === '' ? null : hash_hmac('sha256', $ip, $this->ipPepper);
    }

    /** Seconds until a locked-out address may try again, or null. */
    public function lockedFor(?string $ipHash): ?int
    {
        if ($ipHash === null || $this->store->count($this->lockKey($ipHash)) === 0) {
            return null;
        }

        return max(1, $this->store->ttl($this->lockKey($ipHash)));
    }

    /** Counts a failed key from this address; the fifth in a minute locks it out. */
    public function failed(?string $ipHash): void
    {
        if ($ipHash === null) {
            return;
        }
        $failures = $this->store->increment($this->namespace . ':fail:' . $ipHash . ':' . intdiv(time(), 60), 120);
        if ($failures >= self::FAILURES_BEFORE_LOCK && $this->store->count($this->lockKey($ipHash)) === 0) {
            $this->store->increment($this->lockKey($ipHash), self::LOCK_SECONDS);
        }
    }

    private function lockKey(string $ipHash): string
    {
        return $this->namespace . ':lock:' . $ipHash;
    }
}
