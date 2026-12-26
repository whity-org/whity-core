<?php

declare(strict_types=1);

namespace Tests\Api;

use PHPUnit\Framework\TestCase;
use Whity\Api\PluginsApiHandler;
use Whity\Core\PluginLoader;
use Whity\Core\PluginState;
use Whity\Core\Router;
use Whity\Core\Request;
use Whity\Core\Response;

/**
 * Tests for the plugin lifecycle surface exposed via PluginsApiHandler.
 */
class PluginsApiHandlerTest extends TestCase
{
    private string $tempDir;
    private Router $router;

    protected function setUp(): void
    {
        \Whity\Core\Tenant\TenantContext::reset();
        \Whity\Core\Tenant\TenantContext::setTenantId(0);
        $this->tempDir = sys_get_temp_dir() . '/whity_plugins_api_' . uniqid();
        mkdir($this->tempDir, 0755, true);
        $this->router = new Router('');
    }

    protected function tearDown(): void
    {
        \Whity\Core\Tenant\TenantContext::reset();
        $this->removeDirectory($this->tempDir);
    }

    public function testListIncludesLifecycleStateFromLoader(): void
    {
        $this->writeThrowingPlugin('StatusPlugin', '/api/status/run');

        $loader = new PluginLoader($this->tempDir, $this->router);
        $loader->load();

        $match = $this->router->match(new Request('GET', '/api/status/run'));
        $this->assertNotNull($match);
        $handler = $match['handler'];
        for ($i = 0; $i < 3; $i++) {
            $handler(new Request('GET', '/api/status/run'), []);
        }

        $apiHandler = new PluginsApiHandler($this->tempDir, $loader);
        $response = $apiHandler->list(new Request('GET', '/api/plugins'));

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);
        $this->assertIsArray($payload);

        $failed = null;
        foreach ($payload['data'] as $plugin) {
            if (($plugin['consecutive_errors'] ?? 0) === 3) {
                $failed = $plugin;
                break;
            }
        }
        $this->assertNotNull($failed, 'The faulty plugin should appear in the list with its errors');
        $this->assertSame('active', $failed['state'], 'Requests never switch it off.');
        $this->assertIsArray($failed['last_error']);
        $this->assertSame('intentional plugin explosion', $failed['last_error']['message']);
    }

    public function testReEnableTransitionsADisabledPluginBackToActive(): void
    {
        $this->writeThrowingPlugin('ReEnablePlugin', '/api/reenable/run');

        $loader = new PluginLoader($this->tempDir, $this->router);
        $loader->load();

        $key = 'Whity\\Plugins\\ReEnablePlugin';
        $loader->disablePlugin($key);
        $this->assertSame(PluginState::Disabled, $loader->getLifecycle($key)?->getState());

        $apiHandler = new PluginsApiHandler($this->tempDir, $loader);
        $response = $apiHandler->reEnable(new Request('POST', '/api/plugins/x/re-enable'), ['id' => $key]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(PluginState::Active, $loader->getLifecycle($key)?->getState());
    }

    public function testReEnableUnknownPluginReturns404(): void
    {
        $loader = new PluginLoader($this->tempDir, $this->router);
        $loader->load();

        $apiHandler = new PluginsApiHandler($this->tempDir, $loader);
        $response = $apiHandler->reEnable(
            new Request('POST', '/api/plugins/x/re-enable'),
            ['id' => 'Nope\\Missing']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testListStillWorksWithoutLoader(): void
    {
        // Backward-compatible filesystem listing when no loader is wired.
        file_put_contents($this->tempDir . '/SomePlugin.php', "<?php\n");

        $apiHandler = new PluginsApiHandler($this->tempDir);
        $response = $apiHandler->list(new Request('GET', '/api/plugins'));

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);
        $this->assertIsArray($payload['data']);
    }

    public function testListDeduplicatesPluginPresentAsBothEnabledAndDisabled(): void
    {
        // A plugin can transiently exist as BOTH Foo.php and Foo.php.disabled
        // (interrupted enable/disable, or a stale leftover). The listing must
        // return it ONCE — a duplicate id breaks the admin UI's keyed rendering
        // (WC: React "two children with the same key"). The enabled file wins.
        file_put_contents($this->tempDir . '/DupePlugin.php', "<?php\n");
        file_put_contents($this->tempDir . '/DupePlugin.php.disabled', "<?php\n");

        $apiHandler = new PluginsApiHandler($this->tempDir);
        $response = $apiHandler->list(new Request('GET', '/api/plugins'));

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);
        $dupes = array_values(array_filter(
            $payload['data'],
            static fn(array $p): bool => $p['id'] === 'DupePlugin'
        ));
        $this->assertCount(1, $dupes, 'a plugin present as both .php and .php.disabled must be listed once');
        $this->assertTrue($dupes[0]['enabled'], 'the enabled file is authoritative over the stale .disabled');

        // No duplicate ids anywhere in the payload.
        $ids = array_column($payload['data'], 'id');
        $this->assertSame(array_values(array_unique($ids)), $ids, 'plugin ids must be unique');
    }

    /**
     * WHIT-1273 (#2251): the router percent-decodes `{name}`, so `..%2Fx`
     * arrives as `../x`. Enable and disable on disk must refuse it with 400 and
     * leave files outside the plugin folder alone, with or without a loader.
     */
    public function testEnableAndDisableOnDiskRefuseANameThatLeavesThePluginFolder(): void
    {
        $plugins = $this->tempDir . '/plugins';
        mkdir($plugins);
        file_put_contents($this->tempDir . '/Outside.php.disabled', "<?php\n");
        file_put_contents($this->tempDir . '/Victim.php', "<?php\n");

        foreach ([null, new PluginLoader($plugins, $this->router)] as $loader) {
            $apiHandler = new PluginsApiHandler($plugins, $loader);
            foreach (['../Outside', '..\\Outside', 'sub/../../Outside', "Outside\0", '.', '..'] as $name) {
                $enabled = $apiHandler->enable(new Request('POST', '/api/plugins/x/enable'), ['name' => $name]);
                $this->assertContains($enabled->getStatusCode(), [400, 404], "enable {$name}");
            }
            foreach (['../Victim', '..\\Victim', 'sub/../../Victim'] as $name) {
                $disabled = $apiHandler->disable(new Request('POST', '/api/plugins/x/disable'), ['name' => $name]);
                $this->assertContains($disabled->getStatusCode(), [400, 404], "disable {$name}");
            }
        }

        $this->assertSame(400, (new PluginsApiHandler($plugins))->enable(new Request('POST', '/x'), ['name' => '../Outside'])->getStatusCode());
        $this->assertSame(400, (new PluginsApiHandler($plugins))->disable(new Request('POST', '/x'), ['name' => '../Victim'])->getStatusCode());
        $this->assertFileExists($this->tempDir . '/Outside.php.disabled', 'nothing outside the plugin folder is renamed');
        $this->assertFileDoesNotExist($this->tempDir . '/Outside.php');
        $this->assertFileExists($this->tempDir . '/Victim.php');
        $this->assertFileDoesNotExist($this->tempDir . '/Victim.php.disabled');
    }

    public function testEnableAndDisableOnDiskStillRenameABarePlugin(): void
    {
        file_put_contents($this->tempDir . '/Bakery.php.disabled', "<?php\n");
        $apiHandler = new PluginsApiHandler($this->tempDir);

        $this->assertSame(200, $apiHandler->enable(new Request('POST', '/x'), ['name' => 'Bakery'])->getStatusCode());
        $this->assertFileExists($this->tempDir . '/Bakery.php');
        $this->assertSame(200, $apiHandler->enable(new Request('POST', '/x'), ['name' => 'Bakery'])->getStatusCode(), 'already enabled');
        $this->assertSame(200, $apiHandler->disable(new Request('POST', '/x'), ['name' => 'Bakery'])->getStatusCode());
        $this->assertFileExists($this->tempDir . '/Bakery.php.disabled');
        $this->assertSame(404, $apiHandler->disable(new Request('POST', '/x'), ['name' => 'Nobody'])->getStatusCode());
    }

    public function testReEnableWithoutLoaderReturnsServiceUnavailable(): void
    {
        $apiHandler = new PluginsApiHandler($this->tempDir);
        $response = $apiHandler->reEnable(
            new Request('POST', '/api/plugins/x/re-enable'),
            ['id' => 'Whity\\Plugins\\Foo']
        );

        $this->assertSame(503, $response->getStatusCode());
    }

    public function testListReportsMetadataShapeWithStatusAndCounts(): void
    {
        $this->writeMetadataPlugin('MetaApiPlugin', '/api/metaapi/run');

        $loader = new PluginLoader($this->tempDir, $this->router);
        $loader->load();

        $apiHandler = new PluginsApiHandler($this->tempDir, $loader);
        $response = $apiHandler->list(new Request('GET', '/api/plugins'));

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);
        $this->assertIsArray($payload['data']);

        $entry = null;
        foreach ($payload['data'] as $plugin) {
            if (($plugin['name'] ?? null) === 'MetaApiPlugin') {
                $entry = $plugin;
                break;
            }
        }

        $this->assertNotNull($entry, 'Loaded plugin should be listed with metadata');
        // AC #1 contract: name, version, status, routes_count, permissions_count.
        $this->assertSame('MetaApiPlugin', $entry['name']);
        $this->assertSame('4.2.0', $entry['version']);
        $this->assertSame('active', $entry['status']);
        $this->assertSame(1, $entry['routes_count']);
        $this->assertSame(2, $entry['permissions_count']);
    }

    public function testDisableActivePluginUnregistersRoutesAndSetsDisabledStatus(): void
    {
        $this->writeMetadataPlugin('DisableApiPlugin', '/api/disableapi/run');

        $loader = new PluginLoader($this->tempDir, $this->router);
        $loader->load();

        // Route is live before disabling.
        $this->assertNotNull($this->router->match(new Request('GET', '/api/disableapi/run')));

        $apiHandler = new PluginsApiHandler($this->tempDir, $loader);
        $response = $apiHandler->disable(
            new Request('POST', '/api/plugins/DisableApiPlugin/disable'),
            ['name' => 'DisableApiPlugin']
        );

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);
        $this->assertSame('disabled', $payload['data']['state']);

        // AC #2: routes unregistered, lifecycle disabled.
        $this->assertNull(
            $this->router->match(new Request('GET', '/api/disableapi/run')),
            'Disabled plugin route must no longer match'
        );
        $key = 'Whity\\Plugins\\DisableApiPlugin';
        $this->assertSame(PluginState::Disabled, $loader->getLifecycle($key)?->getState());
    }

    public function testEnableReEnablesDisabledPluginViaLoader(): void
    {
        $this->writeMetadataPlugin('EnableApiPlugin', '/api/enableapi/run');

        $loader = new PluginLoader($this->tempDir, $this->router);
        $loader->load();

        $key = 'Whity\\Plugins\\EnableApiPlugin';
        $this->assertTrue($loader->disablePlugin($key));
        $this->assertNull($this->router->match(new Request('GET', '/api/enableapi/run')));

        $apiHandler = new PluginsApiHandler($this->tempDir, $loader);
        $response = $apiHandler->enable(
            new Request('POST', '/api/plugins/EnableApiPlugin/enable'),
            ['name' => 'EnableApiPlugin']
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(PluginState::Active, $loader->getLifecycle($key)?->getState());
        $this->assertNotNull(
            $this->router->match(new Request('GET', '/api/enableapi/run')),
            'Re-enabled plugin route should be live again'
        );
    }

    public function testDisableUnknownPluginViaLoaderReturns404(): void
    {
        $loader = new PluginLoader($this->tempDir, $this->router);
        $loader->load();

        $apiHandler = new PluginsApiHandler($this->tempDir, $loader);
        $response = $apiHandler->disable(
            new Request('POST', '/api/plugins/Ghost/disable'),
            ['name' => 'Ghost']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    // -----------------------------------------------------------------------
    // WC-208: uninstall endpoint
    // -----------------------------------------------------------------------

    public function testUninstallReturnsNotFoundForUnknownPlugin(): void
    {
        $loader = new PluginLoader($this->tempDir, $this->router);
        $loader->load();

        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        \Tests\Support\PersonalSwitchTables::create($pdo);
        $pdo->exec('CREATE TABLE core_schema_migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            migration_name VARCHAR(255) NOT NULL UNIQUE,
            executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            execution_time_ms INTEGER
        )');

        $apiHandler = new PluginsApiHandler($this->tempDir, $loader, $pdo);
        $response = $apiHandler->uninstall(
            new Request('POST', '/api/plugins/Ghost/uninstall'),
            ['id' => 'Ghost']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testDryRunReturnsUninstallPlanWithoutMutating(): void
    {
        $this->writeMetadataPlugin('DryRunPlugin', '/api/dryrun/run');

        $loader = new PluginLoader($this->tempDir, $this->router);
        $loader->load();

        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        \Tests\Support\PersonalSwitchTables::create($pdo);
        $pdo->exec('CREATE TABLE core_schema_migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            migration_name VARCHAR(255) NOT NULL UNIQUE,
            executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            execution_time_ms INTEGER
        )');

        $apiHandler = new PluginsApiHandler($this->tempDir, $loader, $pdo);

        $request = new Request(
            'POST',
            '/api/plugins/DryRunPlugin/uninstall',
            ['Content-Type' => 'application/json'],
            (string) json_encode(['dry_run' => true])
        );

        $response = $apiHandler->uninstall($request, ['id' => 'DryRunPlugin']);

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);
        $data = $payload['data'];
        $this->assertArrayHasKey('plugin', $data);
        $this->assertArrayHasKey('migrations_to_roll_back', $data);
        $this->assertArrayHasKey('will_remove_directory', $data);

        // Must NOT have mutated: plugin file still exists, route still live.
        $this->assertFileExists($this->tempDir . '/DryRunPlugin.php');
        $this->assertNotNull($this->router->match(new Request('GET', '/api/dryrun/run')));
    }

    public function testUninstallDisablesPluginAndRollsBackMigrations(): void
    {
        $this->writeMetadataPlugin('ExecuteUninstallPlugin', '/api/execute-uninstall/run');

        $loader = new PluginLoader($this->tempDir, $this->router);
        $loader->load();

        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        \Tests\Support\PersonalSwitchTables::create($pdo);
        $pdo->exec('CREATE TABLE core_schema_migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            migration_name VARCHAR(255) NOT NULL UNIQUE,
            executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            execution_time_ms INTEGER
        )');

        $apiHandler = new PluginsApiHandler($this->tempDir, $loader, $pdo);

        $request = new Request(
            'POST',
            '/api/plugins/ExecuteUninstallPlugin/uninstall',
            ['Content-Type' => 'application/json'],
            (string) json_encode(['dry_run' => false, 'force' => false, 'now' => true])
        );

        $response = $apiHandler->uninstall($request, ['id' => 'ExecuteUninstallPlugin']);

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);
        $data = $payload['data'];
        $this->assertTrue($data['disabled']);
        $this->assertTrue($data['directory_removed']);
        $this->assertSame([], $data['errors']);

        // File must be gone after uninstall.
        $this->assertFileDoesNotExist($this->tempDir . '/ExecuteUninstallPlugin.php');
    }

    public function testUninstallWithoutLoaderAndWithoutFileReturns404(): void
    {
        // No loader, no file on disk.
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        \Tests\Support\PersonalSwitchTables::create($pdo);
        $pdo->exec('CREATE TABLE core_schema_migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            migration_name VARCHAR(255) NOT NULL UNIQUE,
            executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            execution_time_ms INTEGER
        )');

        $apiHandler = new PluginsApiHandler($this->tempDir, null, $pdo);
        $response = $apiHandler->uninstall(
            new Request('POST', '/api/plugins/NoSuchPlugin/uninstall'),
            ['id' => 'NoSuchPlugin']
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testUninstallRejectsTraversalIdentifier(): void
    {
        // A sentinel file OUTSIDE the plugin dir that traversal would target.
        $outside = $this->tempDir . '/outside_secret.php';
        file_put_contents($outside, "<?php // must survive\n");

        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        \Tests\Support\PersonalSwitchTables::create($pdo);
        $pdo->exec('CREATE TABLE core_schema_migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            migration_name VARCHAR(255) NOT NULL UNIQUE,
            executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            execution_time_ms INTEGER
        )');

        // Plugin dir is a child so "../outside_secret" would escape it.
        $pluginDir = $this->tempDir . '/plugins';
        mkdir($pluginDir, 0755, true);

        $apiHandler = new PluginsApiHandler($pluginDir, null, $pdo);

        foreach (['..\\..\\evil', '../../evil', '..\\outside_secret', '../outside_secret'] as $bad) {
            $response = $apiHandler->uninstall(
                new Request('POST', '/api/plugins/x/uninstall'),
                ['id' => $bad]
            );
            $this->assertSame(400, $response->getStatusCode(), "identifier '{$bad}' must be rejected");
            $payload = json_decode($response->getBody(), true);
            $this->assertSame('Invalid plugin identifier', $payload['error'] ?? null);
            // The raw identifier must not be echoed back.
            $this->assertStringNotContainsString($bad, $response->getBody());
        }

        // Nothing outside the plugin dir was deleted.
        $this->assertFileExists($outside);
    }

    public function testUninstallRejectsDottedIdentifier(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        \Tests\Support\PersonalSwitchTables::create($pdo);
        $pdo->exec('CREATE TABLE core_schema_migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            migration_name VARCHAR(255) NOT NULL UNIQUE,
            executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            execution_time_ms INTEGER
        )');

        $apiHandler = new PluginsApiHandler($this->tempDir, null, $pdo);
        $response = $apiHandler->uninstall(
            new Request('POST', '/api/plugins/x/uninstall'),
            ['id' => 'Some.Dotted.Id']
        );

        $this->assertSame(400, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);
        $this->assertSame('Invalid plugin identifier', $payload['error'] ?? null);
    }

    public function testUninstallRemovesFileNotSiblingDirectoryWhenGateMatchedFile(): void
    {
        // Both a Foo.php file AND a Foo/ directory exist. The reachability gate
        // (hasPluginFile) matches the .php FILE, so ONLY the file must be removed.
        file_put_contents($this->tempDir . '/Foo.php', "<?php // plugin file\n");
        mkdir($this->tempDir . '/Foo', 0755, true);
        file_put_contents($this->tempDir . '/Foo/keep.txt', "must survive\n");

        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        \Tests\Support\PersonalSwitchTables::create($pdo);
        $pdo->exec('CREATE TABLE core_schema_migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            migration_name VARCHAR(255) NOT NULL UNIQUE,
            executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            execution_time_ms INTEGER
        )');

        // No loader: forces the filesystem-fallback path.
        $apiHandler = new PluginsApiHandler($this->tempDir, null, $pdo);
        $response = $apiHandler->uninstall(
            new Request('POST', '/api/plugins/Foo/uninstall', [], (string) json_encode(['now' => true])),
            ['id' => 'Foo']
        );

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);
        $this->assertTrue($payload['data']['directory_removed']);

        // The FILE the gate matched is gone; the sibling directory survives.
        $this->assertFileDoesNotExist($this->tempDir . '/Foo.php');
        $this->assertDirectoryExists($this->tempDir . '/Foo');
        $this->assertFileExists($this->tempDir . '/Foo/keep.txt');
    }

    // -----------------------------------------------------------------------
    // WC-210: worker-local propagation indicator + persisted-signal coherence
    // -----------------------------------------------------------------------

    /**
     * The plugin list carries a typed `meta` block declaring the listing is
     * worker-local and admin changes converge across workers on reload/restart.
     */
    public function testListCarriesWorkerLocalPropagationMeta(): void
    {
        $this->writeMetadataPlugin('MetaIndicatorPlugin', '/api/meta-indicator/run');

        $loader = new PluginLoader($this->tempDir, $this->router);
        $loader->load();

        $apiHandler = new PluginsApiHandler($this->tempDir, $loader);
        $response = $apiHandler->list(new Request('GET', '/api/plugins'));

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);

        $this->assertArrayHasKey('meta', $payload);
        $this->assertTrue($payload['meta']['worker_local']);
        $this->assertIsString($payload['meta']['note']);
        $this->assertStringContainsString('reload', $payload['meta']['note']);
    }

    /**
     * A single-file plugin disabled on disk (Foo.php.disabled) must still appear
     * in the listing with status 'disabled' rather than vanishing.
     */
    public function testDisabledSingleFilePluginStillListedAsDisabled(): void
    {
        // A plugin file that has been persistently disabled on disk.
        file_put_contents($this->tempDir . '/GhostDisabled.php.disabled', "<?php // disabled\n");

        $apiHandler = new PluginsApiHandler($this->tempDir, null);
        $response = $apiHandler->list(new Request('GET', '/api/plugins'));

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);

        $entry = null;
        foreach ($payload['data'] as $plugin) {
            if (($plugin['id'] ?? null) === 'GhostDisabled') {
                $entry = $plugin;
                break;
            }
        }

        $this->assertNotNull($entry, 'A disabled single-file plugin must still be listed');
        $this->assertFalse($entry['enabled']);
        $this->assertSame('disabled', $entry['status']);
    }

    /**
     * WC-208 uninstall still works after the WC-210 disk signal: disabling a
     * single-file plugin now renames Foo.php -> Foo.php.disabled, and the
     * orchestrated uninstall must still locate and remove the renamed file.
     */
    public function testUninstallStillRemovesSingleFilePluginAfterDiskSignal(): void
    {
        $this->writeMetadataPlugin('SignalUninstallPlugin', '/api/signal-uninstall/run');

        $loader = new PluginLoader($this->tempDir, $this->router);
        $loader->load();

        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        \Tests\Support\PersonalSwitchTables::create($pdo);
        $pdo->exec('CREATE TABLE core_schema_migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            migration_name VARCHAR(255) NOT NULL UNIQUE,
            executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            execution_time_ms INTEGER
        )');

        $apiHandler = new PluginsApiHandler($this->tempDir, $loader, $pdo);
        $request = new Request(
            'POST',
            '/api/plugins/SignalUninstallPlugin/uninstall',
            ['Content-Type' => 'application/json'],
            (string) json_encode(['dry_run' => false, 'force' => false, 'now' => true])
        );

        $response = $apiHandler->uninstall($request, ['id' => 'SignalUninstallPlugin']);

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);
        $this->assertTrue($payload['data']['disabled']);
        $this->assertTrue($payload['data']['directory_removed']);

        // Neither the enabled nor the disabled variant may survive.
        $this->assertFileDoesNotExist($this->tempDir . '/SignalUninstallPlugin.php');
        $this->assertFileDoesNotExist($this->tempDir . '/SignalUninstallPlugin.php.disabled');
    }

    /**
     * WC-208 uninstall still works for a directory plugin after WC-210: the
     * disable writes a `.disabled` sentinel into the folder, and the whole
     * directory (sentinel included) must still be removed.
     */
    public function testUninstallStillRemovesDirectoryPluginAfterSentinel(): void
    {
        $subDir = $this->tempDir . '/DirUninstallPlugin';
        mkdir($subDir, 0755, true);
        $code = <<<'PHP'
<?php

namespace DirUninstallPlugin;

use Whity\Sdk\PluginInterface;
use Whity\Core\Request;
use Whity\Core\Response;

class Plugin implements PluginInterface
{
    public function getName(): string { return 'DirUninstallPlugin'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array
    {
        return [['method' => 'GET', 'path' => '/api/dir-uninstall/run', 'handler' => [$this, 'handle'], 'requiredRole' => null]];
    }
    public function getPermissions(): array { return []; }
    public function getHooks(): array { return []; }
    public function getMigrations(): array { return []; }
    public function handle(Request $request): Response { return Response::json(['ok' => true]); }
}
PHP;
        file_put_contents($subDir . '/Plugin.php', $code);

        $loader = new PluginLoader($this->tempDir, $this->router);
        $loader->load();

        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        \Tests\Support\PersonalSwitchTables::create($pdo);
        $pdo->exec('CREATE TABLE core_schema_migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            migration_name VARCHAR(255) NOT NULL UNIQUE,
            executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            execution_time_ms INTEGER
        )');

        $apiHandler = new PluginsApiHandler($this->tempDir, $loader, $pdo);
        $request = new Request(
            'POST',
            '/api/plugins/DirUninstallPlugin/uninstall',
            ['Content-Type' => 'application/json'],
            (string) json_encode(['dry_run' => false, 'now' => true])
        );

        $response = $apiHandler->uninstall($request, ['id' => 'DirUninstallPlugin']);

        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode($response->getBody(), true);
        $this->assertTrue($payload['data']['directory_removed']);
        $this->assertDirectoryDoesNotExist($subDir);
    }

    /**
     * WHIT-437: app.whity.dev listed the folder WhitySocial and its plugin,
     * which declares the name Social, as two plugins.
     */
    public function testAFolderWhosePluginDeclaresAnotherNameIsListedOnceAndAnswersToItsId(): void
    {
        $subDir = $this->tempDir . '/OtherFolder';
        mkdir($subDir, 0755, true);
        file_put_contents($subDir . '/Plugin.php', <<<'PHP'
<?php

namespace OtherFolder;

class Plugin implements \Whity\Sdk\PluginInterface
{
    public function getName(): string { return 'Declared'; }
    public function getVersion(): string { return '1.2.3'; }
    public function getRoutes(): array { return []; }
    public function getPermissions(): array { return []; }
    public function getHooks(): array { return []; }
    public function getMigrations(): array { return []; }
}
PHP);
        $loader = new PluginLoader($this->tempDir, $this->router);
        $loader->load();
        $apiHandler = new PluginsApiHandler($this->tempDir, $loader);
        $listed = static fn (): array => array_map(
            static fn (array $p): array => [$p['id'], $p['name'], $p['version'], $p['status'], $p['state'] ?? null],
            json_decode($apiHandler->list(new Request('GET', '/api/plugins'))->getBody(), true)['data'],
        );

        $this->assertSame([['OtherFolder', 'Declared', '1.2.3', 'active', 'active']], $listed());

        $response = $apiHandler->disable(new Request('POST', '/api/plugins/OtherFolder/disable'), ['name' => 'OtherFolder']);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([['OtherFolder', 'Declared', '1.2.3', 'disabled', 'disabled']], $listed());
    }

    private function writeMetadataPlugin(string $class, string $path): void
    {
        $code = <<<PHP
<?php

namespace Whity\\Plugins;

use Whity\\Sdk\\PluginInterface;
use Whity\\Core\\Request;
use Whity\\Core\\Response;

class {$class} implements PluginInterface
{
    public function getName(): string { return '{$class}'; }
    public function getVersion(): string { return '4.2.0'; }
    public function getRoutes(): array
    {
        return [[
            'method' => 'GET',
            'path' => '{$path}',
            'handler' => [\$this, 'handle'],
            'requiredRole' => null,
        ]];
    }
    public function getPermissions(): array { return ['fixture:read', 'fixture:write']; }
    public function getHooks(): array { return []; }
    public function getMigrations(): array { return []; }
    public function handle(Request \$request): Response
    {
        return Response::json(['ok' => true]);
    }
}
PHP;
        file_put_contents($this->tempDir . '/' . $class . '.php', $code);
    }

    private function writeThrowingPlugin(string $class, string $path): void
    {
        $code = <<<PHP
<?php

namespace Whity\\Plugins;

use Whity\\Sdk\\PluginInterface;
use Whity\\Core\\Request;
use Whity\\Core\\Response;

class {$class} implements PluginInterface
{
    public function getName(): string { return '{$class}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array
    {
        return [[
            'method' => 'GET',
            'path' => '{$path}',
            'handler' => [\$this, 'handle'],
            'requiredRole' => null,
        ]];
    }
    public function getPermissions(): array { return []; }
    public function getHooks(): array { return []; }
    public function getMigrations(): array { return []; }
    public function handle(Request \$request): Response
    {
        throw new \\RuntimeException('intentional plugin explosion');
    }
}
PHP;
        file_put_contents($this->tempDir . '/' . $class . '.php', $code);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = scandir($dir);
        if ($files === false) {
            return;
        }

        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }

            $path = $dir . '/' . $file;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
