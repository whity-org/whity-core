<?php

declare(strict_types=1);

namespace Whity\Auth;

use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * The person whose own sign-in the current request came with (WHIT-1988), for
 * code that has no {@see \Whity\Core\Request}, such as a host service a plugin calls.
 *
 * Request-scoped: {@see \Whity\Http\Middleware\EnforceTenantIsolation} sets it
 * from an `access` token, and the kernel clears it after every request. A job,
 * a schedule, an event told later, a public address, an API key and an AI app
 * have none, whichever profile they act for.
 */
final class SignedInPerson
{
    private static ?int $profileId = null;

    public static function set(?int $profileId): void
    {
        self::$profileId = $profileId;
    }

    /** Whether this person themselves is making the request now, not something acting for them. */
    public static function is(int $profileId): bool
    {
        return self::$profileId === $profileId && McpCallerScope::active() === null && ActiveApiKey::current() === null;
    }

    public static function reset(): void
    {
        self::$profileId = null;
    }
}
