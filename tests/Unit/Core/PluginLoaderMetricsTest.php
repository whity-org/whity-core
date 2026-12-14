<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Whity\Core\Goals\MetricRegistry;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;

/**
 * Metrics for KPIs through the real PluginLoader (SDK 1.221, WHIT-1511): a
 * good one is registered under the plugin's namespace, and a plugin whose
 * getter throws, or whose metric is gated on someone else's permission, keeps
 * loading without it.
 */
final class PluginLoaderMetricsTest extends TestCase
{
    /** Names no other test's plugins use: the classes are shared by the whole test run. */
    private const PLUGINS = [
        'KpiPlus' => "return [new \Tests\Support\FakeMetric('points_given', 'kpi_plus:read')];",
        'KpiBorrower' => "return [new \Tests\Support\FakeMetric('points_given', 'kpi_plus:read')];",
        'KpiThrower' => "throw new \RuntimeException('boom');",
    ];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_metrics_' . uniqid();
        foreach (self::PLUGINS as $name => $body) {
            $permission = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $name) ?? $name) . ':read';
            mkdir($this->dir . '/' . $name, 0755, true);
            file_put_contents($this->dir . "/{$name}/Plugin.php", <<<PHP
<?php
declare(strict_types=1);
namespace {$name};

use Whity\Sdk\Contribute\WorkspaceMetrics;
use Whity\Sdk\PluginInterface;

final class Plugin implements PluginInterface, WorkspaceMetrics
{
    public function getName(): string    { return '{$name}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array      { return []; }
    public function getPermissions(): array { return ['{$permission}']; }
    public function getHooks(): array       { return []; }
    public function getMigrations(): array  { return []; }
    public function getWorkspaceMetrics(): array { {$body} }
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

    public function testAGoodMetricIsTakenAndTheOthersAreLeftOut(): void
    {
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $loader = new PluginLoader($this->dir, new Router(''), $permissions, new HookManager());
        $metrics = new MetricRegistry();
        $loader->setMetrics($metrics);
        $loader->load();

        $names = array_map(static fn ($plugin): string => $plugin->getName(), $loader->getPlugins());
        self::assertContains('KpiBorrower', $names, 'a plugin with a refused metric still loads');
        self::assertContains('KpiThrower', $names);
        self::assertSame(['kpiplus.points_given'], array_keys($metrics->availableIn(1)));
    }
}
