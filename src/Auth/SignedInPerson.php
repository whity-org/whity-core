<?php

declare(strict_types=1);

namespace Whity\Auth;

use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Request;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * The person whose own sign-in the current request came with (WHIT-1988), for
 * code that has no {@see Request}, such as a host service a plugin calls.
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

    /** Whether a token with these claims is a person's own sign-in: the one rule, for core's routes and for plugins. */
    public static function ownsToken(object $claims): bool
    {
        return ($claims->type ?? null) === 'access' && !isset($claims->principal_kind);
    }

    /** Whether a person themselves made this request, for code that has it. */
    public static function made(Request $request): bool
    {
        return is_object($request->user) && self::ownsToken($request->user) && !$request->isAgent() && self::nothingActs();
    }

    /** Whether this person themselves is making the request now, not something acting for them. */
    public static function is(int $profileId): bool
    {
        return self::$profileId === $profileId && self::nothingActs();
    }

    private static function nothingActs(): bool
    {
        return McpCallerScope::active() === null && ActiveApiKey::current() === null;
    }

    public static function reset(): void
    {
        self::$profileId = null;
    }
}
