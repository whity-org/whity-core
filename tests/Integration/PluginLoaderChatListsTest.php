<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Whity\Core\Chat\Lists\ChatListRegistry;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;
use Whity\Sdk\Chat\ChatList;
use Whity\Sdk\Chat\ChatListSource;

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
        'ListsOdd' => "return [new Source('listsodd:class')];",
        'ListsThrows' => "throw new \\RuntimeException('boom');",
    ];

    private const LABELS = [
        'ListsGood' => "return ['section' => ['en' => ' Class chats ', 'ar' => 'محادثات الصفوف']];",
        'ListsOdd' => "return ['section' => ['en' => 'Only English']];",
        'ListsThrows' => "throw new \\RuntimeException('boom');",
    ];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_chat_lists_' . uniqid();
        foreach (self::PLUGINS as $name => $body) {
            mkdir($this->dir . '/' . $name, 0755, true);
            $labels = self::LABELS[$name] ?? null;
            $with = $labels === null ? '' : ', \\Whity\\Sdk\\Contribute\\PluginChatListLabelsInterface';
            $labels = $labels === null ? '' : "public function getChatListLabels(): array { {$labels} }";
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

final class Plugin implements PluginInterface, PluginChatListsInterface{$with}
{
    public function getName(): string { return '{$name}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array { return []; }
    public function getPermissions(): array { return []; }
    public function getHooks(): array { return []; }
    public function getMigrations(): array { return []; }
    public function getChatLists(): array { {$body} }
    {$labels}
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

        self::assertSame(['listsgood:class', 'listsodd:class'], $registry->types(1));
        self::assertSame(['section' => null, 'people' => null], $registry->labels(1), 'the other plugin has no good words, so Whity\'s show');
        self::assertContains('ListsBorrowed', array_map(static fn ($p): string => $p->getName(), $loader->getPlugins()), 'it keeps loading');
    }

    /** Every plugin with lists that is on must say the same; else Whity's own words show. */
    public function testAPluginsWordsShowUnlessAnotherSaysOtherwise(): void
    {
        $source = static fn (string $type): ChatListSource => new class ($type) implements ChatListSource {
            public function __construct(private readonly string $type)
            {
            }

            public function type(): string
            {
                return $this->type;
            }

            public function list(string $id): ?ChatList
            {
                return null;
            }

            public function openIds(): iterable
            {
                return [];
            }
        };
        $class = ['en' => 'Class chats', 'ar' => 'محادثات الصفوف'];
        $coaches = ['en' => 'Your coaches', 'ar' => 'مدربوك'];
        $registry = new ChatListRegistry();
        self::assertSame(['section' => null, 'people' => null], $registry->labels(1));
        $registry->label('One', ['section' => $class, 'people' => $coaches]);
        self::assertSame(['section' => null, 'people' => null], $registry->labels(1), 'no lists, no words');
        $registry->register('One', [$source('one:class'), $source('one:club')]);
        self::assertSame(['section' => $class, 'people' => $coaches], $registry->labels(1));

        $registry->register('Two', [$source('two:class')]);
        self::assertSame(['section' => null, 'people' => null], $registry->labels(1));
        $registry->label('Two', ['section' => $class]);
        self::assertSame(['section' => $class, 'people' => null], $registry->labels(1));
        $registry->label('One', ['section' => $class]);

        foreach ([['title' => $class], ['section' => 'Class chats'], ['section' => ['en' => 'x', 'ar' => ' ']], ['section' => ['en' => str_repeat('x', 41), 'ar' => 'x']], ['section' => ['en' => "a\nb", 'ar' => 'x']]] as $bad) {
            try {
                $registry->label('Two', $bad);
                self::fail('taken: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                self::assertSame(['section' => null, 'people' => null], $registry->labels(1), 'and what it gave before is gone');
            }
        }
    }
}
