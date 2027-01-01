<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\PluginNavigationBridge;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;

/**
 * #2887 and #2888, through a real loader: a plugin names and places its own nav
 * group, keeps a detail screen out of the menus, and a malformed declaration is
 * dropped with a reason rather than defaulted.
 */
final class PluginNavGroupsTest extends TestCase
{
    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/whity_nav_groups_' . uniqid();
        mkdir(self::$dir . '/NavGroups', 0755, true);
        file_put_contents(self::$dir . '/NavGroups/Plugin.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace NavGroups;

use Whity\Sdk\PluginFrontendInterface;
use Whity\Sdk\PluginInterface;

final class Plugin implements PluginInterface, PluginFrontendInterface
{
    public function getName(): string { return 'NavGroups'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getHooks(): array { return []; }
    public function getMigrations(): array { return []; }
    public function getSdkConstraint(): string { return '^1.101'; }
    public function getCoreConstraint(): string { return ''; }
    public function getPluginDependencies(): array { return []; }
    public function getPermissions(): array { return ['navgroups:view', 'navgroups:manage']; }
    public function getRoutes(): array
    {
        $route = static fn (string $path, string $permission): array => [
            'method' => 'GET', 'path' => $path, 'requiredPermission' => $permission,
            'handler' => static fn () => \Whity\Sdk\Http\Response::json(['data' => ['count' => 3, 'urgent' => true]]),
        ];

        return [$route('/api/navgroups/waiting', 'navgroups:view'), $route('/api/navgroups/other', 'navgroups:manage')];
    }
    public function getFrontendFeatures(): array
    {
        $screen = static fn (string $id, array $extra = []): array => $extra + [
            'id' => $id,
            'label' => ['en' => 'Questions', 'ar' => 'الأسئلة'],
            'screen' => 'custom',
            'group' => 'assessment',
            'requiredPermission' => 'navgroups:view',
        ];

        return [
            $screen('navgroups-questions', [
                'navGroup' => ['label' => ['en' => 'Assessment', 'ar' => 'التقييم'], 'after' => 'overview'],
            ]),
            $screen('navgroups-question-detail', ['nav' => false]),
            $screen('navgroups-bad-nav', ['nav' => 'no']),
            $screen('navgroups-bad-group', ['navGroup' => ['label' => '']]),
            $screen('navgroups-counted', ['count' => ['apiPath' => '/api/navgroups/waiting']]),
            $screen('navgroups-count-not-ours', ['count' => ['apiPath' => '/api/users']]),
            $screen('navgroups-count-other-gate', ['count' => ['apiPath' => '/api/navgroups/other']]),
        ];
    }
}
PHP);
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$dir . '/NavGroups/Plugin.php');
        @rmdir(self::$dir . '/NavGroups');
        @rmdir(self::$dir);
    }

    private function loader(): PluginLoader
    {
        $loader = new PluginLoader(self::$dir, new Router(''), new PermissionRegistry(), new HookManager());
        $loader->load();

        return $loader;
    }

    public function testACountIsThePluginsOwnRouteUnderTheScreensPermission(): void
    {
        $byId = array_column($this->loader()->getFrontendFeatures(), null, 'id');

        self::assertSame('/api/navgroups/waiting', $byId['navgroups-counted']['count']['apiPath'] ?? null);
        self::assertSame('/api/navgroups/waiting', PluginNavigationBridge::toNavItem($byId['navgroups-counted'])['countPath'] ?? null);
        self::assertArrayNotHasKey('countPath', PluginNavigationBridge::toNavItem($byId['navgroups-questions']));
        self::assertArrayNotHasKey('navgroups-count-not-ours', $byId);
        self::assertArrayNotHasKey('navgroups-count-other-gate', $byId);
    }

    public function testTheDeclarationsAreServedAndTheMalformedOnesDropped(): void
    {
        $byId = array_column($this->loader()->getFrontendFeatures(), null, 'id');

        self::assertSame(
            ['label' => ['en' => 'Assessment', 'ar' => 'التقييم'], 'after' => 'overview'],
            $byId['navgroups-questions']['navGroup'] ?? null
        );
        self::assertArrayNotHasKey('nav', $byId['navgroups-questions'], 'nav is served only when false.');
        self::assertFalse($byId['navgroups-question-detail']['nav'] ?? null);
        self::assertArrayNotHasKey('navgroups-bad-nav', $byId, 'A non-boolean nav must drop the screen.');
        self::assertArrayNotHasKey('navgroups-bad-group', $byId, 'An empty group label must drop the screen.');
    }

    public function testTheMenuNamesThePluginGroupAndLeavesTheDetailScreenOut(): void
    {
        $hooks = new HookManager();
        PluginNavigationBridge::subscribe($hooks, $this->loader(), static fn (): string => 'ar');

        $items = array_column($hooks->dispatch('navigation.register', ['items' => []])['items'], null, 'id');

        self::assertSame(['plugin-navgroups-questions', 'plugin-navgroups-counted'], array_keys($items));
        self::assertSame('التقييم', $items['plugin-navgroups-questions']['groupLabel'] ?? null);
        self::assertSame('overview', $items['plugin-navgroups-questions']['groupAfter'] ?? null);
    }
}
