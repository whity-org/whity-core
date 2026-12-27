<?php

declare(strict_types=1);

namespace Whity\Auth;

use Whity\Core\Audit\AuditAddress;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\Store\SharedStoreInterface;

/**
 * WC-0abcc29f: per-account and per-source-IP failed-login throttle.
 *
 * Wraps SharedStoreInterface to enforce two independent fixed-window counters:
 * one keyed by user ID and one keyed by client IP address. Either counter
 * reaching its threshold causes isThrottled() to return true, regardless of
 * the other counter's value.
 *
 * TTL is set once on the first failure in a window and never extended by
 * subsequent failures (fixed-window semantics from SharedStoreInterface).
 */
final class LoginThrottleService
{
    /** Defaults (used when the operator sets no override). */
    public const DEFAULT_USER_THRESHOLD = 10;
    public const DEFAULT_IP_THRESHOLD   = 20;
    public const DEFAULT_WINDOW_SECONDS = 900; // 15 minutes

    private readonly int $userThreshold;
    private readonly int $ipThreshold;
    private readonly int $windowSeconds;

    /**
     * Thresholds/window are operator-configurable (composition root reads the
     * LOGIN_THROTTLE_* env), matching the HTTP RATE_LIMIT_* rules. Each is clamped
     * to at least 1 so a stray 0/negative can never silently disable the
     * brute-force protection.
     *
     * $scope names the counters. Two services with different scopes count
     * separately over one store, so wrong answers on a signed-in route cannot
     * lock the same person, or everyone behind their IP, out of signing in.
     *
     * $limits counts what the limits refuse, for the activity log (WHIT-2159): ask
     * whether something is throttled only where the answer refuses a try.
     */
    public function __construct(
        private readonly SharedStoreInterface $store,
        int $userThreshold = self::DEFAULT_USER_THRESHOLD,
        int $ipThreshold = self::DEFAULT_IP_THRESHOLD,
        int $windowSeconds = self::DEFAULT_WINDOW_SECONDS,
        private readonly string $scope = 'login',
        private readonly ?SignInLimits $limits = null,
    ) {
        $this->userThreshold = max(1, $userThreshold);
        $this->ipThreshold   = max(1, $ipThreshold);
        $this->windowSeconds = max(1, $windowSeconds);
    }

    /**
     * Returns true if either the per-user OR the per-IP counter is at or above
     * its respective threshold. Null arguments skip the corresponding check.
     */
    public function isThrottled(?int $userId, ?string $ip): bool
    {
        if ($userId !== null && $this->store->count("{$this->scope}:fail:user:{$userId}") >= $this->userThreshold) {
            $this->limits?->refused(SignInLimits::PROFILE, "{$this->scope}:fail:user:{$userId}", profileId: $userId);

            return true;
        }

        // An IPv6 connection counts by its network, as every per-address limit does.
        $ip = ClientIp::countingKey($ip);
        if ($ip !== null && $this->store->count("{$this->scope}:fail:ip:{$ip}") >= $this->ipThreshold) {
            $this->limits?->refused(SignInLimits::ADDRESS, "{$this->scope}:fail:ip:{$ip}", $ip);

            return true;
        }

        return false;
    }

    /**
     * Increment failure counters. Null arguments skip the corresponding counter.
     */
    public function recordFailure(?int $userId, ?string $ip): void
    {
        if ($userId !== null) {
            $this->store->increment("{$this->scope}:fail:user:{$userId}", $this->windowSeconds);
        }

        $ip = ClientIp::countingKey($ip);
        if ($ip !== null) {
            $this->store->increment("{$this->scope}:fail:ip:{$ip}", $this->windowSeconds);
        }
    }

    /**
     * The per-address counter (#2190). Every failed sign-in counts against the
     * address typed, registered or not, and the address is checked before the
     * database is read, so a known address and an unknown one hit the limit
     * after the same number of tries and get the same answer. Keyed by a hash,
     * so the store never holds the address itself.
     */
    public function isEmailThrottled(string $email): bool
    {
        if ($this->store->count($this->emailKey($email)) < $this->userThreshold) {
            return false;
        }
        $this->limits?->refused(SignInLimits::EMAIL, $this->emailKey($email), AuditAddress::masked($email));

        return true;
    }

    public function recordEmailFailure(string $email): void
    {
        $this->store->increment($this->emailKey($email), $this->windowSeconds);
    }

    public function clearEmail(string $email): void
    {
        $this->store->delete($this->emailKey($email));
    }

    private function emailKey(string $email): string
    {
        return "{$this->scope}:fail:email:" . hash('sha256', $email);
    }

    /**
     * Evict the per-user counter on successful login so a legitimate user is
     * not locked out after a password-reset or temporary lockout.
     */
    public function clearUser(int $userId): void
    {
        $this->store->delete("{$this->scope}:fail:user:{$userId}");
    }
}
