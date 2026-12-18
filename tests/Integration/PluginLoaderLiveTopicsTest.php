<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Realtime\PluginLiveTopics;
use Whity\Core\Router;

/**
 * #2862 (SDK 1.223) through the real PluginLoader: a plugin's live topics are
 * kept with their permission, a bad one is left out while the plugin keeps
 * loading, and a block's `liveTopic` is served qualified with its own
 * plugin's namespace, so it can only follow its own plugin's topics.
 */
final class PluginLoaderLiveTopicsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_live_topics_' . uniqid();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/Plugin.php') ?: [] as $path) {
            unlink($path);
            rmdir(dirname($path));
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testTopicsAreKeptWithTheirPermissionAndABadOneIsLeftOut(): void
    {
        [$loader, $topics] = $this->load('LiveExams', "['type' => 'dataStat', 'source' => '/api/live-exams/results', 'label' => 'Passed', 'valueField' => 'passed']");

        self::assertSame('live_exams:read', $topics->permissionFor('liveexams', 'results'));
        self::assertNull($topics->permissionFor('liveexams', 'Bad-Name'), 'not a topic name');
        self::assertNull($topics->permissionFor('liveexams', 'borrowed'), 'gated on a permission that is not the plugin\'s or core\'s');
        self::assertContains('LiveExams', array_map(static fn ($p): string => $p->getName(), $loader->getPlugins()));
    }

    public function testABlocksLiveTopicIsServedQualifiedWithItsOwnPlugin(): void
    {
        $node = $this->served('LiveQualified', "['type' => 'dataStat', 'source' => '/api/live-qualified/results', 'label' => 'Passed', 'valueField' => 'passed', 'liveTopic' => 'results', 'refreshSeconds' => 120]");

        self::assertNotNull($node);
        self::assertSame('livequalified:results', $node['liveTopic']);
        self::assertSame(120, $node['refreshSeconds']);
        self::assertSame('/api/v1/live-qualified/results', $node['source']);
    }

    public function testABlockThatNamesAnotherPluginsTopicDropsTheScreen(): void
    {
        self::assertNull($this->served('LiveBorrower', "['type' => 'dataStat', 'source' => '/api/live-borrower/results', 'label' => 'Passed', 'valueField' => 'passed', 'liveTopic' => 'livequalified:results']"));
    }

    public function testAPollFasterThanOnceAMinuteDropsTheScreen(): void
    {
        self::assertNull($this->served('LiveFast', "['type' => 'dataStat', 'source' => '/api/live-fast/results', 'label' => 'Passed', 'valueField' => 'passed', 'refreshSeconds' => 5]"));
    }

    /** @return array<string, mixed>|null the served block, null when the screen was dropped */
    private function served(string $name, string $block): ?array
    {
        [$loader] = $this->load($name, $block);
        $feature = array_column($loader->getFrontendFeatures(), null, 'id')['board'] ?? null;

        return $feature === null ? null : $feature['blocks'][0];
    }

    /** @return array{PluginLoader, PluginLiveTopics} */
    private function load(string $name, string $block): array
    {
        $slug = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $name));
        $permission = str_replace('-', '_', $slug) . ':read';
        mkdir($this->dir . '/' . $name, 0755, true);
        file_put_contents($this->dir . '/' . $name . '/Plugin.php', <<<PHP
<?php

declare(strict_types=1);

namespace {$name};

use Whity\\Sdk\\Contribute\\PluginLiveTopicsInterface;
use Whity\\Sdk\\PluginFrontendInterface;
use Whity\\Sdk\\PluginInterface;

final class Plugin implements PluginInterface, PluginFrontendInterface, PluginLiveTopicsInterface
{
    public function getName(): string { return '{$name}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getHooks(): array { return []; }
    public function getMigrations(): array { return []; }
    public function getSdkConstraint(): string { return '^1.7'; }
    public function getCoreConstraint(): string { return ''; }
    public function getPluginDependencies(): array { return []; }
    public function getPermissions(): array { return ['{$permission}']; }
    public function getRoutes(): array
    {
        return [['method' => 'GET', 'path' => '/api/{$slug}/results', 'handler' => static fn () => null, 'requiredPermission' => '{$permission}']];
    }
    public function getLiveTopics(): array
    {
        return ['results' => '{$permission}', 'Bad-Name' => '{$permission}', 'borrowed' => 'someone_else:read'];
    }
    public function getFrontendFeatures(): array
    {
        return [['id' => 'board', 'label' => 'Board', 'screen' => 'blocks', 'requiredPermission' => '{$permission}', 'blocks' => [{$block}]]];
    }
}
PHP);

        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $loader = new PluginLoader($this->dir, new Router('/v1'), $permissions, new HookManager());
        $topics = new PluginLiveTopics();
        $loader->setLiveTopics($topics);
        $loader->load();

        return [$loader, $topics];
    }
}
