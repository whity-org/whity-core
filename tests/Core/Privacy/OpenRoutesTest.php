<?php

declare(strict_types=1);

namespace Tests\Core\Privacy;

use PHPUnit\Framework\TestCase;

/**
 * Every route a member may use without holding a permission is decided on for
 * private people (WHIT-1751): open-routes.txt says what they get from it.
 *
 * It says what was decided, not that the handler does it. The routes closed to
 * them are called in {@see PrivatePeopleRoutesRealEngineTest} and, for team
 * chat, in PrivatePeopleChatRealEngineTest.
 */
final class OpenRoutesTest extends TestCase
{
    public function testEveryRouteWithoutAPermissionIsDecidedOnForPrivatePeople(): void
    {
        require_once dirname(__DIR__, 3) . '/scripts/lib/core-route-table.php';
        $open = [];
        foreach (whity_core_route_table(dirname(__DIR__, 3) . '/public/index.php') as $route) {
            if ($route['requiredPermission'] === null && $route['requiredRole'] === null) {
                $open[] = $route['method'] . ' ' . $route['path'];
            }
        }
        $lines = file(__DIR__ . '/open-routes.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        $decided = array_values(array_filter(array_map(trim(...), $lines), static fn (string $l): bool => $l !== '' && !in_array($l[0], ['#', '['], true)));

        self::assertSame([], array_values(array_diff(array_unique($open), $decided)), 'A route without a permission: decide what private people get from it, in tests/Core/Privacy/open-routes.txt.');
        self::assertSame([], array_values(array_diff($decided, $open)), 'This route is gone or needs a permission now: take it out of open-routes.txt.');
        self::assertSame(array_unique($decided), $decided, 'A route is decided on twice.');
    }
}
