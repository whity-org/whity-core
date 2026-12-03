<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;

/**
 * Chat commands through the real PluginLoader (SDK 1.191, WHIT-1503): a command
 * runs only a POST route the plugin registered under the command's own
 * permission, never takes one of Whity's names, and a bad one is dropped alone.
 */
final class PluginLoaderChatCommandsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_chat_commands_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/Plugin.php') ?: [] as $file) {
            unlink($file);
            rmdir(dirname($file));
        }
        rmdir($this->dir);
    }

    public function testOnlyCommandsBackedByThePluginsOwnGatedRouteSurvive(): void
    {
        $words = "'description' => ['en' => 'How many are left', 'ar' => 'كم بقي منها']";
        $this->plugin('CommandsBakery', "[
            ['name' => 'stock', {$words}, 'hint' => ['en' => ' product ', 'ar' => 'المنتج'], 'permission' => 'bakery:read', 'route' => '/api/commandsbakery/stock'],
            ['name' => 'stock', {$words}, 'permission' => 'bakery:read', 'route' => '/api/commandsbakery/stock'],
            ['name' => 'remind', {$words}, 'permission' => 'bakery:read', 'route' => '/api/commandsbakery/stock'],
            ['name' => 'Ovens!', {$words}, 'permission' => 'bakery:read', 'route' => '/api/commandsbakery/stock'],
            ['name' => 'no-arabic', 'description' => ['en' => 'Only English'], 'permission' => 'bakery:read', 'route' => '/api/commandsbakery/stock'],
            ['name' => 'not-mine', {$words}, 'permission' => 'users:read', 'route' => '/api/commandsbakery/stock'],
            ['name' => 'core-route', {$words}, 'permission' => 'bakery:read', 'route' => '/api/users'],
            ['name' => 'other-gate', {$words}, 'permission' => 'bakery:write', 'route' => '/api/commandsbakery/stock'],
            ['name' => 'a-get', {$words}, 'permission' => 'bakery:read', 'route' => '/api/commandsbakery/list'],
            ['name' => 'extra', {$words}, 'permission' => 'bakery:read', 'route' => '/api/commandsbakery/stock', 'icon' => 'box'],
            'nonsense',
            ['name' => 'ovens', {$words}, 'permission' => 'bakery:read', 'route' => '/api/commandsbakery/stock'],
        ]");
        $this->plugin('CommandsBroken', "throw new \\RuntimeException('no')");

        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $loader = new PluginLoader($this->dir, new Router(''), $permissions, new HookManager());
        $loader->load();

        self::assertContains('CommandsBakery', array_map(static fn ($p): string => $p->getName(), $loader->getPlugins()));
        $commands = $loader->getChatCommands();
        self::assertSame(['stock', 'ovens'], array_column($commands, 'name'));
        self::assertSame([
            'plugin' => 'CommandsBakery',
            'name' => 'stock',
            'description' => ['en' => 'How many are left', 'ar' => 'كم بقي منها'],
            'hint' => ['en' => 'product', 'ar' => 'المنتج'],
            'permission' => 'bakery:read',
            'route' => '/api/commandsbakery/stock',
        ], $commands[0]);
        self::assertNull($commands[1]['hint']);
    }

    private function plugin(string $name, string $commands): void
    {
        $slug = strtolower($name);
        mkdir($this->dir . '/' . $name, 0755, true);
        file_put_contents($this->dir . "/{$name}/Plugin.php", <<<PHP
<?php
declare(strict_types=1);
namespace {$name};

use Whity\Sdk\Contribute\PluginChatCommandsInterface;
use Whity\Sdk\Http\Response;
use Whity\Sdk\PluginInterface;

final class Plugin implements PluginInterface, PluginChatCommandsInterface
{
    public function getName(): string    { return '{$name}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array
    {
        \$answer = static fn (): Response => Response::json(['data' => ['text' => '14 left']]);

        return [
            ['method' => 'POST', 'path' => '/api/{$slug}/stock', 'handler' => \$answer, 'requiredPermission' => 'bakery:read'],
            ['method' => 'GET', 'path' => '/api/{$slug}/list', 'handler' => \$answer, 'requiredPermission' => 'bakery:read'],
        ];
    }
    public function getPermissions(): array { return ['bakery:read', 'bakery:write']; }
    public function getHooks(): array       { return []; }
    public function getMigrations(): array  { return []; }
    public function getChatCommands(): array { return {$commands}; }
}
PHP);
    }
}
