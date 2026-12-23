<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Whity\Api\EasyModeApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;

/**
 * SDK 1.252 (WHIT-1820) through the real PluginLoader: what a plugin adds to
 * easy mode is kept part by part, a bad part is left out while the plugin keeps
 * loading, and a person gets only what they hold the permission for.
 */
final class PluginLoaderEasyModeTest extends TestCase
{
    private const GOOD = <<<'PHP'
[
    'actions' => [
        ['id' => 'courses', 'label' => ['en' => 'Open my courses', 'ar' => 'فتح دوراتي'], 'line' => ['en' => 'Lessons', 'ar' => 'الدروس'], 'icon' => 'book', 'permission' => 'easy_school:read', 'screen' => 'easy-courses', 'path' => '/today/'],
        ['id' => 'marks', 'label' => ['en' => 'Give marks', 'ar' => 'وضع العلامات'], 'permission' => 'easy_school:mark', 'screen' => 'easy-courses'],
    ],
    'next' => ['source' => '/api/easy-school/next', 'permission' => 'easy_school:read'],
    'startsEasy' => ['Teacher'],
]
PHP;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_easy_mode_' . uniqid();
        TenantContext::setTenantId(1);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        foreach (glob($this->dir . '/*/Plugin.php') ?: [] as $path) {
            unlink($path);
            rmdir(dirname($path));
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testAGoodDeclarationIsKeptWithItsAddresses(): void
    {
        $parts = $this->load('EasyGood', self::GOOD)->getEasyModes();

        self::assertCount(1, $parts);
        self::assertSame(['/admin/x/easy-courses/today', '/admin/x/easy-courses'], array_column($parts[0]['actions'], 'href'));
        self::assertSame(['source' => '/api/v1/easy-school/next', 'permission' => 'easy_school:read'], $parts[0]['next']);
        self::assertSame(['Teacher'], $parts[0]['startsEasy']);
        self::assertFalse($parts[0]['own']);
    }

    public function testABadPartIsLeftOutAloneAndThePluginKeepsLoading(): void
    {
        $loader = $this->load('EasyBad', <<<'PHP'
[
    'actions' => [
        ['id' => 'no-arabic', 'label' => ['en' => 'Courses'], 'permission' => 'easy_school:read', 'screen' => 'easy-courses'],
        ['id' => 'borrowed', 'label' => ['en' => 'Users', 'ar' => 'الناس'], 'permission' => 'users:read', 'screen' => 'easy-courses'],
        ['id' => 'elsewhere', 'label' => ['en' => 'Users', 'ar' => 'الناس'], 'permission' => 'easy_school:read', 'screen' => 'users'],
        ['id' => 'climbs', 'label' => ['en' => 'Users', 'ar' => 'الناس'], 'permission' => 'easy_school:read', 'screen' => 'easy-courses', 'path' => '../../users'],
        ['id' => 'fine', 'label' => ['en' => 'Courses', 'ar' => 'الدورات'], 'permission' => 'easy_school:read', 'screen' => 'easy-courses'],
        ['id' => 'fine', 'label' => ['en' => 'Again', 'ar' => 'مرة أخرى'], 'permission' => 'easy_school:read', 'screen' => 'easy-courses'],
    ],
    'next' => ['source' => '/api/easy-school/next', 'permission' => 'easy_school:mark'],
    'startsEasy' => ['Teacher', 'admin'],
    'own' => 'yes',
]
PHP);

        $part = $loader->getEasyModes()[0];
        self::assertSame(['fine'], array_column($part['actions'], 'id'));
        self::assertNull($part['next'], 'the route needs another permission than it says');
        self::assertSame(['Teacher'], $part['startsEasy']);
        self::assertFalse($part['own']);
        self::assertContains('EasyBad', array_map(static fn ($p): string => $p->getName(), $loader->getPlugins()));
    }

    public function testAPersonGetsWhatTheyMayUseInTheirLanguage(): void
    {
        $loader = $this->load('EasyApi', self::GOOD);
        $roles = $this->createMock(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(static fn (int $profile, string $permission): bool => $permission === 'easy_school:read');
        $handler = new EasyModeApiHandler($roles, $loader, static fn (): string => 'ar');

        $request = new Request('GET', '/api/me/easy-mode');
        self::assertSame(401, $handler->show($request)->getStatusCode());

        $request->user = (object) ['profile_id' => 7];
        $body = json_decode($handler->show($request)->getBody(), true);
        self::assertSame(['actions' => [[
            'key' => 'EasyApi:courses', 'plugin' => 'EasyApi', 'label' => 'فتح دوراتي', 'line' => 'الدروس', 'icon' => 'book', 'href' => '/admin/x/easy-courses/today',
        ]], 'next' => [['plugin' => 'EasyApi', 'source' => '/api/v1/easy-school/next']]], $body['data']);
    }

    private function load(string $name, string $easyMode): PluginLoader
    {
        mkdir($this->dir . '/' . $name, 0755, true);
        file_put_contents($this->dir . '/' . $name . '/Plugin.php', <<<PHP
<?php

declare(strict_types=1);

namespace {$name};

use Whity\\Sdk\\Contribute\\PluginEasyModeInterface;
use Whity\\Sdk\\PluginFrontendInterface;
use Whity\\Sdk\\PluginInterface;
use Whity\\Sdk\\PluginRolesInterface;

final class Plugin implements PluginInterface, PluginFrontendInterface, PluginRolesInterface, PluginEasyModeInterface
{
    public function getName(): string { return '{$name}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getHooks(): array { return []; }
    public function getMigrations(): array { return []; }
    public function getSdkConstraint(): string { return '^1.7'; }
    public function getCoreConstraint(): string { return ''; }
    public function getPluginDependencies(): array { return []; }
    public function getPermissions(): array { return ['easy_school:read', 'easy_school:mark']; }
    public function getRoles(): array { return ['Teacher' => ['description' => 'Teaches']]; }
    public function getRolePermissions(): array { return []; }
    public function getRoutes(): array
    {
        return [['method' => 'GET', 'path' => '/api/easy-school/next', 'handler' => static fn () => null, 'requiredPermission' => 'easy_school:read']];
    }
    public function getFrontendFeatures(): array
    {
        return [['id' => 'easy-courses', 'label' => 'Courses', 'screen' => 'custom', 'requiredPermission' => 'easy_school:read']];
    }
    public function getEasyMode(): array { return {$easyMode}; }
}
PHP);
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $loader = new PluginLoader($this->dir, new Router('/v1'), $permissions, new HookManager());
        $loader->load();

        return $loader;
    }
}
