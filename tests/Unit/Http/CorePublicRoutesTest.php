<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Whity\Http\Middleware\EnforceTenantIsolation;

/**
 * Core's lists of routes that need no session hold core's routes only (issue 3033).
 *
 * A plugin's live route used to be written into the list. It named a product in
 * a public repository, and when a clean-up renamed the entry the route silently
 * asked for a session again. A plugin now declares its own (`'public'` on the
 * route), so an entry that core itself registers no route for is a mistake:
 * either a plugin's route, or a leftover.
 */
final class CorePublicRoutesTest extends TestCase
{
    /** Values that fill a route's parameters, so a pattern can be tried on a real address. */
    private const SAMPLES = ['1', 'a', 'en', 'accept', 'pdf'];

    public function testEveryPublicEntryIsARouteCoreRegisters(): void
    {
        $served = self::servedByCore();
        self::assertGreaterThan(1000, count($served), 'The scan of public/index.php no longer finds the routes');

        $strangers = [];
        foreach (['PUBLIC_ROUTES', 'PUBLIC_ROUTE_PREFIXES', 'PUBLIC_ROUTE_PATTERNS'] as $list) {
            $entries = self::entries($list);
            self::assertNotEmpty($entries, $list);
            foreach ($entries as $entry) {
                if (!self::isServed($list, $entry, $served)) {
                    $strangers[] = "{$list}: {$entry}";
                }
            }
        }

        self::assertSame([], $strangers, "Core registers no route for these. A plugin's route never goes on core's list: the plugin declares it with 'public' (docs/wiki/Plugin-Public-Forms.md, Plugin-Sign-In-Exchange.md).");
    }

    public function testAPluginsRouteWouldBeCaughtInEveryList(): void
    {
        $served = self::servedByCore();

        self::assertFalse(self::isServed('PUBLIC_ROUTES', '/api/v1/examplebakery/auth/token', $served));
        self::assertFalse(self::isServed('PUBLIC_ROUTE_PREFIXES', '/api/v1/examplebakery/', $served));
        self::assertFalse(self::isServed('PUBLIC_ROUTE_PATTERNS', '#^/api/v1/examplebakery/auth/[^/]+$#', $served));
        // And the check isn't simply refusing everything.
        self::assertTrue(self::isServed('PUBLIC_ROUTES', '/api/v1/login', $served));
    }

    /**
     * The plugin store is Whity's own, so core may name its routes. Those lists
     * must not become a way round the check above.
     */
    public function testTheStoreListsHoldOnlyTheStore(): void
    {
        foreach (['PLUGIN_STORE_PUBLIC_GET_PATTERNS', 'PLUGIN_STORE_PUBLIC_POST_PATTERNS'] as $list) {
            foreach (self::entries($list) as $entry) {
                self::assertStringStartsWith('#^/api/v1/plugin-store/', $entry, $list);
            }
        }
    }

    /** @return list<string> */
    private static function entries(string $list): array
    {
        return (new \ReflectionClassConstant(EnforceTenantIsolation::class, $list))->getValue();
    }

    /** @param list<string> $served */
    private static function isServed(string $list, string $entry, array $served): bool
    {
        foreach ($served as $path) {
            $match = match ($list) {
                'PUBLIC_ROUTES' => $path === $entry,
                'PUBLIC_ROUTE_PREFIXES' => str_starts_with($path, $entry),
                default => self::patternMatches($entry, $path),
            };
            if ($match) {
                return true;
            }
        }

        return false;
    }

    private static function patternMatches(string $pattern, string $path): bool
    {
        foreach (self::SAMPLES as $sample) {
            // A parameter may hold its own pattern, braces included: {id:[a-z]{1,9}}.
            $filled = (string) preg_replace('/\{(?:[^{}]|\{[^{}]*\})*\}/', $sample, $path);
            if (preg_match($pattern, $filled) === 1) {
                return true;
            }
        }
        // A file is named by its 64-character checksum, and an issuer by at least two letters.
        foreach ([str_repeat('a', 64), 'ab'] as $sample) {
            $filled = (string) preg_replace(['/\{\w+:\\\\d\+\}/', '/\{(?:[^{}]|\{[^{}]*\})*\}/'], ['1', $sample], $path);
            if (preg_match($pattern, $filled) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> Every address public/index.php registers, as it is served. */
    private static function servedByCore(): array
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php');
        preg_match_all('/->(register|registerUnversioned)\(\s*\'[A-Z]+\',\s*\'([^\']+)\'/', $source, $found, PREG_SET_ORDER);

        $served = [];
        foreach ($found as [, $call, $path]) {
            $served[] = $call === 'register' ? (string) preg_replace('#^/api/#', '/api/v1/', $path) : $path;
        }

        return array_values(array_unique($served));
    }
}
