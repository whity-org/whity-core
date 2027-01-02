<?php

declare(strict_types=1);

namespace Whity\Core\Http;

/**
 * The page a signed-out person asked for, to open once they are signed in
 * (WHIT-2342).
 *
 * The one rule for what may be kept: a plain path on this site, never an
 * address that could lead off it, call the API, or send the person round the
 * sign-in pages again. Anything else is null, and the sign-in lands on the home
 * page as it always did.
 *
 * `web/lib/return-path.ts` is the same rule for the sign-in page. Both are
 * tested against `tests/fixtures/return-paths.json`; change them together.
 */
final class ReturnPath
{
    /** It rides in a signed cookie, which a browser drops above 4096 bytes. */
    public const MAX_LENGTH = 500;

    /** First parts of an address that act, lead back to signing in, or are no page. */
    private const CLOSED = [
        // Signing in and out, and the pages around them.
        'login', 'logout', 'sign-out', 'signout', 'operator-sign-in', 'register', 'forgot-password',
        'reset-password', 'account-recovery', 'verify-email', 'accept-invitation', 'join', 'welcome', 'onboarding',
        // Not pages.
        'api', 'mcp', 'odata', '_next', '_whity', '.well-known', 'web-build', 'csp-report', 'plugin-assets',
        'app-icon', 'push-icon', 'stop-reminders', 'sw.js', 'manifest.webmanifest', 'openapi.json',
    ];

    /** A query or fragment that carries a secret is not copied into another address. */
    private const SECRET = '/[?&#](?:[a-z_]*token|code|[a-z_]*secret|password|otp|signature|api_?key)=/i';

    public static function clean(?string $value): ?string
    {
        if ($value === null || strlen($value) > self::MAX_LENGTH
            // Starts with one slash; visible ASCII only, and no backslash, which browsers read as a slash.
            || preg_match('#^/[\x21-\x5B\x5D-\x7E]*\z#', $value) !== 1
            // A broken escape, or a control character written as one.
            || preg_match('/%(?![0-9a-f]{2})|%[01][0-9a-f]|%7f/i', $value) === 1
            || preg_match(self::SECRET, $value) === 1
        ) {
            return null;
        }

        $path = substr($value, 0, strcspn($value, '?#'));
        // No empty or dot parts, nor a slash, backslash, dot or percent sign hidden in an escape:
        // each can turn into another address once something tidies the path.
        if (preg_match('#//|/\.{1,2}(?:/|\z)|%(?:2f|5c|2e|25)#i', $path) === 1) {
            return null;
        }

        $first = strtolower(explode('/', $path)[1]);

        return $first === '' || str_contains($first, '%') || in_array($first, self::CLOSED, true) ? null : $value;
    }
}
