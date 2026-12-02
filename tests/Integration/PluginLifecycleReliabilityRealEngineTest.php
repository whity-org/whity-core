<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Plugin\PluginRecords;
use Whity\Core\Plugin\PluginTopologyEpoch;
use Whity\Core\Plugin\Store\StoreMarks;
use Whity\Core\Plugin\Workspace\CodePluginActivation;
use Whity\Core\PluginLoader;
use Whity\Core\PluginState;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Api\PluginsApiHandler;

/**
 * Real-engine regression tests for plugin lifecycle reliability & concurrency:
 * - #2519: Multi-worker FrankenPHP topology epoch convergence & .disabled sentinel listing
 * - #2520: Atomic PluginLoader::reEnablePlugin() failure handling & idempotent disable
 * - #2521: Atomic CodePluginActivation::startTrial() & migration/lifecycle locking
 * - #2522: Non-blocking GET /api/v1/plugins & StoreMarks failure backoff
 */
final class PluginLifecycleReliabilityRealEngineTest extends TestCase
{
    private PDO $pdo;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->tempDir = sys_get_temp_dir() . '/whity_plugin_rel_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testTopologyEpochConvergesSecondWorkerAndRespectsDisabledSentinel(): void
    {
        $uniqueSuffix = bin2hex(random_bytes(4));
        $pluginName = 'EpochSync_' . $uniqueSuffix;
        $pluginKey = $pluginName . '\\Plugin';
        $this->writeDirectoryPlugin($pluginName, '/api/epoch-' . $uniqueSuffix . '/ping');

        $router1 = new Router('');
        $loader1 = new PluginLoader($this->tempDir, $router1);
        $loader1->load();

        $router2 = new Router('');
        $loader2 = new PluginLoader($this->tempDir, $router2);
        $loader2->load();

        $epoch = new PluginTopologyEpoch($this->pdo);
        $worker2Epoch = $epoch->current();

        self::assertSame(PluginState::Active, $loader1->getLifecycle($pluginKey)?->getState());
        self::assertSame(PluginState::Active, $loader2->getLifecycle($pluginKey)?->getState());

        // Worker 1 disables the plugin and bumps the shared topology epoch.
        self::assertTrue($loader1->disablePlugin($pluginKey));
        // Worker 1's own fingerprint was updated, so reload() is a no-op on worker 1.
        self::assertFalse($loader1->reload());

        $newEpoch = $epoch->bump();
        self::assertGreaterThan($worker2Epoch, $newEpoch);

        // Worker 2 detects it is behind and reloads, converging to Disabled.
        self::assertTrue($epoch->syncIfStale($loader2, $worker2Epoch));
        self::assertSame($newEpoch, $worker2Epoch);
        $lifecycle2 = $loader2->getLifecycle($pluginKey);
        self::assertSame(PluginState::Disabled, $lifecycle2->getState());

        // Subsequent sync on worker 2 is a no-op until another bump occurs.
        self::assertFalse($epoch->syncIfStale($loader2, $worker2Epoch));

        // Verify PluginsApiHandler::list() respects .disabled sentinel even without a loader.
        $handler = new PluginsApiHandler($this->tempDir, null, $this->pdo);
        $response = $handler->list(new Request('GET', '/api/v1/plugins'));
        self::assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);
        $listed = $body['data'][0] ?? null;
        self::assertIsArray($listed);
        self::assertFalse($listed['enabled']);
        self::assertSame('disabled', $listed['status']);
    }

    public function testReEnableFailsCleanlyWhenMaterializationFailsAndDisableIsIdempotent(): void
    {
        $uniqueSuffix = bin2hex(random_bytes(4));
        $pluginName = 'BrokenDir_' . $uniqueSuffix;
        $pluginKey = $pluginName . '\\Plugin';
        $dir = $this->tempDir . '/' . $pluginName;
        mkdir($dir, 0755, true);

        // Directory plugin whose constructor throws, discovered with .disabled sentinel.
        $code = <<<PHP
<?php
declare(strict_types=1);
namespace {$pluginName};

use Whity\\Sdk\\PluginInterface;

class Plugin implements PluginInterface
{
    public function __construct()
    {
        throw new \\RuntimeException('constructor exploded');
    }
    public function getName(): string { return '{$pluginName}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getDependencies(): array { return []; }
    public function getRoutes(): array { return []; }
    public function getHooks(): array { return []; }
    public function getPermissions(): array { return []; }
    public function getMigrations(): array { return []; }
}
PHP;
        file_put_contents($dir . '/Plugin.php', $code);
        file_put_contents($dir . '/.disabled', 'disabled');

        $loader = new PluginLoader($this->tempDir, new Router(''));
        $loader->load();

        $brokenLifecycle = $loader->getLifecycle($pluginKey);
        self::assertNotNull($brokenLifecycle);
        self::assertSame(PluginState::Disabled, $brokenLifecycle->getState());

        // #2520: disablePlugin() on an already-disabled unloaded directory plugin is idempotent (true).
        self::assertTrue($loader->disablePlugin($pluginKey));

        // #2520: reEnablePlugin() must return false and NEVER transition lifecycle to Active.
        self::assertFalse($loader->reEnablePlugin($pluginKey));
        self::assertSame(PluginState::Disabled, $brokenLifecycle->getState());
        self::assertFileExists($dir . '/.disabled');
    }

    public function testStartTrialIsAtomicAndRejectsSecondStart(): void
    {
        $tenantId = $this->insertTenant();
        $paidPlugin = 'PaidTrialPlugin';
        $now = 2_000_000_000;

        $activation = new CodePluginActivation(
            $this->pdo,
            static fn (): int => $now,
        );

        // Seed paid metadata via a real plugin row in tenant_code_plugins after starting trial via SQL-level race check.
        // Insert an initial disabled row with NULL trial_started_at, then verify two consecutive startTrial calls.
        $stmt = $this->pdo->prepare(
            'INSERT INTO tenant_code_plugins (tenant_id, plugin_name, enabled, trial_started_at, trial_ends_at, changed_at)
             VALUES (:tenant_id, :plugin, :enabled, NULL, NULL, CURRENT_TIMESTAMP)'
        );
        $stmt->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':plugin', $paidPlugin);
        $stmt->bindValue(':enabled', false, PDO::PARAM_BOOL);
        $stmt->execute();

        // Simulate a concurrent winner writing trial_started_at before a stale caller executes the guarded UPSERT.
        $firstStart = '2026-01-01 00:00:00';
        $upd = $this->pdo->prepare(
            'UPDATE tenant_code_plugins SET enabled = :enabled, trial_started_at = :started, trial_ends_at = :ends
              WHERE tenant_id = :tenant_id AND plugin_name = :plugin'
        );
        $upd->bindValue(':enabled', true, PDO::PARAM_BOOL);
        $upd->bindValue(':started', $firstStart);
        $upd->bindValue(':ends', '2026-01-15 00:00:00');
        $upd->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
        $upd->bindValue(':plugin', $paidPlugin);
        $upd->execute();

        // Direct startTrial() returns false because trial_started_at is already non-null.
        self::assertFalse($activation->startTrial($tenantId, $paidPlugin, null, 14));

        // Verify original trial_started_at was never overwritten.
        $check = $this->pdo->prepare(
            'SELECT trial_started_at FROM tenant_code_plugins WHERE tenant_id = :tenant_id AND plugin_name = :plugin'
        );
        $check->execute([':tenant_id' => $tenantId, ':plugin' => $paidPlugin]);
        self::assertSame($firstStart, (string) $check->fetchColumn());
    }

    public function testPluginsListDoesNotBlockOnStoreMarksAndStoreMarksBacksOffOnFailure(): void
    {
        $globals = new GlobalSettingsRepository($this->pdo);
        $records = new PluginRecords($this->pdo);
        $records->recordInstall(
            'StorePlugin',
            'store',
            'store.whity.test',
            'store-plugin',
            '1.0.0',
            hash('sha256', 'pkg'),
            [],
            [],
            null
        );

        $now = 2_000_000_000;
        $fetches = 0;
        $marks = new StoreMarks(
            $globals,
            $records,
            static function () use (&$fetches): ?array {
                $fetches++;

                return null; // Unreachable store
            },
            ['store.whity.test' => ['AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA']],
            static function () use (&$now): int {
                return $now;
            },
        );

        // #2522: GET /api/v1/plugins must NOT trigger synchronous StoreMarks::refresh().
        $handler = new PluginsApiHandler($this->tempDir, null, $this->pdo);
        $handler->setStoreMarks($marks);
        $res = $handler->list(new Request('GET', '/api/v1/plugins'));
        self::assertSame(200, $res->getStatusCode());
        self::assertSame(0, $fetches, 'GET /api/v1/plugins must not synchronously fetch store marks');

        // First background refresh attempts the store and records failure backoff.
        self::assertSame(['checked' => 0, 'failed' => 1], $marks->refresh());
        self::assertSame(1, $fetches);

        // Immediate second refresh within FAILURE_BACKOFF skips the unreachable store.
        $now += 60;
        self::assertSame(['checked' => 0, 'failed' => 0], $marks->refresh());
        self::assertSame(1, $fetches, 'unreachable store must be skipped during failure backoff');

        // After FAILURE_BACKOFF elapses, refresh retries.
        $now += StoreMarks::FAILURE_BACKOFF;
        self::assertSame(['checked' => 0, 'failed' => 1], $marks->refresh());
        self::assertSame(2, $fetches);
    }

    private function insertTenant(): int
    {
        $slug = 'rel-' . bin2hex(random_bytes(4));
        $stmt = $this->pdo->prepare('INSERT INTO tenants (name, slug) VALUES (:name, :slug)');
        $stmt->execute([':name' => 'Reliability Test', ':slug' => $slug]);

        return (int) $this->pdo->lastInsertId();
    }

    private function writeDirectoryPlugin(string $name, string $routePath): void
    {
        $dir = $this->tempDir . '/' . $name;
        mkdir($dir, 0755, true);
        $code = <<<PHP
<?php
declare(strict_types=1);
namespace {$name};

use Whity\\Core\\Request;
use Whity\\Core\\Response;
use Whity\\Sdk\\PluginInterface;

class Plugin implements PluginInterface
{
    public function getName(): string { return '{$name}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getDependencies(): array { return []; }
    public function getRoutes(): array
    {
        return [
            ['method' => 'GET', 'path' => '{$routePath}', 'handler' => static fn (Request \$r): Response => Response::json(['ok' => true])],
        ];
    }
    public function getHooks(): array { return []; }
    public function getPermissions(): array { return []; }
    public function getMigrations(): array { return []; }
}
PHP;
        file_put_contents($dir . '/Plugin.php', $code);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
