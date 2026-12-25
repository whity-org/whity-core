<?php

declare(strict_types=1);

/**
 * Keeps the cookies the sign-in code sends, which the command line throws away.
 *
 * Load it with `require` from a test that runs in its own process: it stands in
 * for header() in Whity\Auth, and must not do so for any other test.
 */

namespace Whity\Auth {
    function header(string $header, bool $replace = true): void
    {
        \Tests\Support\CapturedCookies::keep($header);
    }
}

namespace Tests\Support {
    final class CapturedCookies
    {
        /** @var array<string, list<string>> */
        private static array $cookies = [];

        public static function keep(string $header): void
        {
            if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/', $header, $found) === 1) {
                self::$cookies[$found[1]][] = urldecode($found[2]);
            }
        }

        /** @return array<string, list<string>> name => every value sent, in order */
        public static function all(): array
        {
            return self::$cookies;
        }
    }
}
