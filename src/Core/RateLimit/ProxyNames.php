<?php

declare(strict_types=1);

namespace Whity\Core\RateLimit;

/**
 * Host names in WHITY_TRUSTED_PROXIES, such as the `web` service of a compose
 * file (WHIT-1760).
 *
 * A container's address changes each time it is recreated and its name doesn't,
 * so naming it needs no fixed subnet and no shared secret, and trusts that one
 * container instead of its whole network. The names are looked up in the app
 * container's own DNS, which on a compose network is Docker's.
 *
 * An answer is kept for a minute. An address that isn't in it is looked up
 * again, at most every few seconds, so a container that just came back is
 * recognised without a lookup on every request.
 */
final class ProxyNames
{
    public const KEEP_SECONDS = 60;
    public const RETRY_SECONDS = 5;

    /** @var array<string, array{at: int, addresses: list<string>}> */
    private array $known = [];

    /** @var \Closure(string): list<string> */
    private readonly \Closure $lookup;

    /** @param (\Closure(string): list<string>)|null $lookup Tests replace the DNS. */
    public function __construct(?\Closure $lookup = null)
    {
        $this->lookup = $lookup ?? static fn (string $name): array => @gethostbynamel($name) ?: [];
    }

    /**
     * The host names in the setting. A part with no letter or with a slash is an
     * address or a mistyped one, never a name.
     *
     * @return list<string>
     */
    public static function parse(string $raw): array
    {
        $names = [];
        foreach (explode(',', $raw) as $part) {
            $part = strtolower(trim($part));
            if (preg_match('/^(?=.*[a-z])[a-z0-9](?:[a-z0-9._-]{0,250}[a-z0-9])?$/D', $part) === 1) {
                $names[] = $part;
            }
        }

        return $names;
    }

    /** @param list<string> $names */
    public function hold(string $ip, array $names, int $now): bool
    {
        foreach ($names as $name) {
            $age = isset($this->known[$name]) ? $now - $this->known[$name]['at'] : PHP_INT_MAX;
            $found = $age < self::KEEP_SECONDS && in_array($ip, $this->known[$name]['addresses'], true);
            if (!$found && $age >= self::RETRY_SECONDS) {
                $this->known[$name] = ['at' => $now, 'addresses' => ($this->lookup)($name)];
                $found = in_array($ip, $this->known[$name]['addresses'], true);
            }
            if ($found) {
                return true;
            }
        }

        return false;
    }
}
