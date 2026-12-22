<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Whity\Core\Chat\Lists\ChatListRegistry;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;

/**
 * Plugins' chat lists through the real PluginLoader (SDK 1.243, WHIT-1741):
 * a good source is kept, and a plugin whose source is not its own, or whose
 * getter throws, keeps loading and supplies nothing.
 */
final class PluginLoaderChatListsTest extends TestCase
{
    private const PLUGINS = [
        'ListsGood' => "return [new Source('listsgood:class')];",
        'ListsBorrowed' => "return [new Source('listsgood:course')];",
        'ListsThrows' => "throw new \\RuntimeException('boom');",
    ];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_chat_lists_' . uniqid();
        foreach (self::PLUGINS as $name => $body) {
            mkdir($this->dir . '/' . $name, 0755, true);
            file_put_contents($this->dir . "/{$name}/Plugin.php", <<<PHP
<?php

declare(strict_types=1);

namespace {$name};

use Whity\\Sdk\\Chat\\ChatList;
use Whity\\Sdk\\Chat\\ChatListSource;
use Whity\\Sdk\\Contribute\\PluginChatListsInterface;
use Whity\\Sdk\\PluginInterface;

final class Source implements ChatListSource
{
    public function __construct(private readonly string \$type) {}
    public function type(): string { return \$this->type; }
    public function list(string \$id): ?ChatList { return null; }
    public function openIds(): iterable { return []; }
}

final class Plugin implements PluginInterface, PluginChatListsInterface
{
    public function getName(): string { return '{$name}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array { return []; }
    public function getPermissions(): array { return []; }
    public function getHooks(): array { return []; }
    public function getMigrations(): array { return []; }
    public function getChatLists(): array { {$body} }
}
PHP);
        }
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::PLUGINS) as $name) {
            unlink($this->dir . "/{$name}/Plugin.php");
            rmdir($this->dir . '/' . $name);
        }
        rmdir($this->dir);
    }

    public function testAGoodSourceIsKeptAndABadOneIsLeftOut(): void
    {
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $loader = new PluginLoader($this->dir, new Router(''), $permissions, new HookManager());
        $registry = new ChatListRegistry();
        $loader->setChatLists($registry);
        $loader->load();

        self::assertSame(['listsgood:class'], $registry->types(1));
        self::assertContains('ListsBorrowed', array_map(static fn ($p): string => $p->getName(), $loader->getPlugins()), 'it keeps loading');
    }
}
