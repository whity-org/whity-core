<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Report\Feed\FeedDatasetRegistry;
use Whity\Core\Router;

/**
 * Data feed datasets through the real PluginLoader (SDK 1.203, WHIT-1554): a
 * good one is registered under the plugin's namespace, and a plugin whose
 * getter throws, or whose dataset is gated on someone else's permission, keeps
 * loading without it.
 */
final class PluginLoaderFeedDatasetsTest extends TestCase
{
    private const PLUGINS = [
        'LoyaltyPlus' => "return [new \Tests\Support\FakeRewardsDataset()];",
        'Borrower' => "return [new \Tests\Support\FakeRewardsDataset('loyalty_plus:read')];",
        'Thrower' => "throw new \RuntimeException('boom');",
    ];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_feed_datasets_' . uniqid();
        foreach (self::PLUGINS as $name => $body) {
            $permission = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $name) ?? $name) . ':read';
            mkdir($this->dir . '/' . $name, 0755, true);
            file_put_contents($this->dir . "/{$name}/Plugin.php", <<<PHP
<?php
declare(strict_types=1);
namespace {$name};

use Whity\Sdk\Contribute\FeedDatasets;
use Whity\Sdk\PluginInterface;

final class Plugin implements PluginInterface, FeedDatasets
{
    public function getName(): string    { return '{$name}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array      { return []; }
    public function getPermissions(): array { return ['{$permission}']; }
    public function getHooks(): array       { return []; }
    public function getMigrations(): array  { return []; }
    public function getFeedDatasets(): array { {$body} }
}
PHP);
        }
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::PLUGINS) as $name) {
            @unlink($this->dir . "/{$name}/Plugin.php");
            @rmdir($this->dir . "/{$name}");
        }
        @rmdir($this->dir);
    }

    public function testAGoodDatasetIsTakenAndTheOthersAreLeftOut(): void
    {
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $loader = new PluginLoader($this->dir, new Router(''), $permissions, new HookManager());
        $feed = new FeedDatasetRegistry();
        $loader->setFeedDatasets($feed);
        $loader->load();

        $names = array_map(static fn ($plugin): string => $plugin->getName(), $loader->getPlugins());
        self::assertContains('Borrower', $names, 'a plugin with a refused dataset still loads');
        self::assertContains('Thrower', $names);
        self::assertSame(['loyaltyplus_Rewards'], array_map(static fn ($d): string => $d->entitySet(), $feed->all()));
    }
}
