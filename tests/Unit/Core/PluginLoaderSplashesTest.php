<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;

/**
 * Ready-made splash screens through the real PluginLoader (SDK 1.254,
 * WHIT-1805): a good one is offered, a bad one is dropped with its reason and
 * the plugin keeps loading.
 */
final class PluginLoaderSplashesTest extends TestCase
{
    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/whity_splashes_' . uniqid();
        mkdir(self::$dir . '/SplashDesk', 0755, true);
        file_put_contents(self::$dir . '/SplashDesk/desk.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true));
        file_put_contents(self::$dir . '/SplashDesk/Plugin.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace SplashDesk;

use Whity\Sdk\Contribute\PluginSplashesInterface;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\Splash\Splash;

final class Plugin implements PluginInterface, PluginSplashesInterface
{
    public function getName(): string    { return 'SplashDesk'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array      { return []; }
    public function getPermissions(): array { return []; }
    public function getHooks(): array       { return []; }
    public function getMigrations(): array  { return []; }

    public function getSplashes(): array
    {
        return [
            $this->splash('good'),
            $this->splash('good'),
            $this->splash('Bad Id'),
            $this->splash('script', link: 'javascript:alert(1)'),
            $this->splash('no-picture', picture: __DIR__ . '/Plugin.php'),
            $this->splash('half', heading: ['en' => 'Only English', 'ar' => '']),
            $this->splash('one-language', heading: ['en' => 'Only English']),
            $this->splash('no-text', heading: ['en' => ['Hello'], 'ar' => 5]),
            'not a splash',
        ];
    }

    private function splash(string $id, string $link = '/calendar', string $picture = __DIR__ . '/desk.png', array $heading = ['en' => 'Hello', 'ar' => 'مرحبًا']): Splash
    {
        $both = ['en' => 'Text', 'ar' => 'نص'];

        return new Splash($id, $heading, $both, $both, $both, $link, $picture);
    }
}
PHP);
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$dir . '/SplashDesk/desk.png');
        @unlink(self::$dir . '/SplashDesk/Plugin.php');
        @rmdir(self::$dir . '/SplashDesk');
        @rmdir(self::$dir);
    }

    public function testOnlyACompleteOneIsOffered(): void
    {
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $loader = new PluginLoader(self::$dir, new Router(''), $permissions, new HookManager());
        $loader->load();

        $offered = array_map(static fn (array $one): array => [$one['plugin'], $one['splash']->id], $loader->getPluginSplashes(1));
        self::assertSame([['SplashDesk', 'good']], $offered);
    }
}
