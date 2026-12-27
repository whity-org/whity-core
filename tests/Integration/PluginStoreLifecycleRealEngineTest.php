<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\InstallFromStoreApiHandler;
use Whity\Api\PluginsApiHandler;
use Whity\Cli\Commands\MigrationsCommand;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Exception\PluginAlreadyInstalled;
use Whity\Core\Plugin\HostPluginContext;
use Whity\Core\Plugin\PluginDataRemoval;
use Whity\Core\Plugin\PluginRecords;
use Whity\Core\Plugin\PluginStoredData;
use Whity\Core\Plugin\PublicForm\PublicFormKeyRepository;
use Whity\Core\Plugin\PluginTopologyEpoch;
use Whity\Core\Plugin\Trust\PluginTrust;
use Whity\Core\Plugin\Trust\TrustedKeys;
use Whity\Core\Plugin\Workspace\CodePluginActivation;
use Whity\Core\PluginInstaller;
use Whity\Core\PluginLoader;
use Whity\Core\PluginMigrationRunner;
use Whity\Core\PluginRoleSeeder;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\JobRunner;
use Whity\Core\Queue\Jobs\PurgeRemovedPluginsJob;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Router;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\JobInterface;
use Whity\Storage\LocalStorageDriver;
use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageException;
use Whity\Storage\TenantStorageConfigRepository;
use Whity\Database\Database;
use Whity\Sdk\PluginInterface;

/**
 * S7, WHIT-870, on the real schema (SQLite, or Postgres with PHPUNIT_PG_DSN):
 * the 30-day keep (S.7), update approval (S.6), and trust a store can't set
 * (S.4). Operators only throughout (WHIT-869).
 */
final class PluginStoreLifecycleRealEngineTest extends TestCase
{
    private const OPERATOR = 0;
    private const WORKSPACE = 1;
    private const STORE = 'https://store.example.com';

    private PDO $pdo;
    private string $pluginDir;
    private string $workDir;
    private string $plugin;
    private PluginLoader $loader;
    private PluginsApiHandler $plugins;
    private PluginRecords $records;

    /** @var array<int, array<string, mixed>> */
    private array $catalogue = [];
    private ?string $package = null;
    /** What the store answers for a version's /attestation, if anything. */
    private ?string $attestation = null;
    /** Whether the package's class declares the role `acme-sync`. */
    private bool $withRole = false;

    protected function setUp(): void
    {
        TenantContext::reset();
        TenantContext::setTenantId(self::OPERATOR);

        $this->pdo = SchemaFromMigrations::make();
        $this->records = new PluginRecords($this->pdo);
        $this->pluginDir = sys_get_temp_dir() . '/whity_s7_plugins_' . uniqid();
        $this->workDir = sys_get_temp_dir() . '/whity_s7_work_' . uniqid();
        mkdir($this->pluginDir, 0775, true);
        mkdir($this->workDir, 0775, true);

        // A fresh class per test: a class can't be redefined in one PHP process.
        $this->plugin = 'Acme' . str_replace('.', '', uniqid('', true));

        $this->loader = new PluginLoader($this->pluginDir, new Router(''));
        $this->loader->load();
        $this->plugins = new PluginsApiHandler($this->pluginDir, $this->loader, $this->pdo);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        $this->pdo->exec('DROP TABLE IF EXISTS ' . $this->table());
        $this->removeRecursive($this->pluginDir);
        $this->removeRecursive($this->workDir);
    }

    public function testAStoreCannotClaimAMarkInItsCatalogue(): void
    {
        $this->catalogue = [[
            'slug' => 'acme',
            'name' => 'Acme',
            'verified' => true,
            'trust' => 'verified',
            'mark' => 'by_whity',
            'used_by' => 12,
            'price' => ['amount' => '49.000', 'currency' => 'JOD', 'interval' => 'month'],
            'outside_domains' => ['api.example.com', 'not a domain', 'javascript:alert(1)'],
            'support_url' => 'javascript:alert(1)',
            'unknown_field' => 'x',
        ]];

        $_GET = ['store_url' => self::STORE];
        $entry = $this->data($this->store()->browseCatalog(new Request('GET', '/api/plugins/store/catalog')))[0];
        $_GET = [];

        self::assertSame('unverified', $entry['trust']);
        self::assertArrayNotHasKey('verified', $entry);
        self::assertArrayNotHasKey('mark', $entry);
        self::assertArrayNotHasKey('unknown_field', $entry);
        self::assertSame(12, $entry['used_by']);
        self::assertSame('49.000', $entry['price']['amount']);
        self::assertSame(['api.example.com'], $entry['outside_domains']);
        self::assertNull($entry['support_url']);
    }

    public function testInstallingRecordsThePersonAccessAndSourceNotAMark(): void
    {
        $this->installFromStore('1.0.0', ['acme:read']);

        $row = $this->install();
        self::assertSame('store', $row['source']);
        self::assertSame(['acme:read'], PluginRecords::decodeList($row['permissions']));
        self::assertArrayNotHasKey('trust', $row);
        self::assertArrayNotHasKey('verified', $row);

        $listed = $this->mustBeListed();
        self::assertSame('unverified', $listed['trust']);
        self::assertSame(['acme:read'], $listed['install']['permissions']);
    }

    public function testUninstallKeepsEverythingAndHidesThePlugin(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        self::assertSame(1, $this->tableRows());

        $data = $this->data($this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin]));

        self::assertSame(30, $data['kept_days']);
        self::assertDirectoryExists($this->pluginDir . '/' . $this->plugin);
        self::assertSame(1, $this->tableRows(), 'the data stays');
        self::assertNull($this->listed(), 'hidden from Installed');

        $removed = $this->data($this->plugins->removed(new Request('GET', '/x')));
        self::assertSame($this->plugin, $removed[0]['name']);
        self::assertGreaterThan(gmdate('Y-m-d', time() + 29 * 86400), $removed[0]['purge_after']);

        $enable = $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        self::assertSame(409, $enable->getStatusCode(), 'turning on would bypass the removal');
    }

    public function testReinstallRestoresThePluginAsItWas(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        $this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin]);

        $response = $this->plugins->reinstall(new Request('POST', '/x'), ['name' => $this->plugin]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->records->removals());
        self::assertSame('active', $this->mustBeListed()['status']);
        self::assertSame(1, $this->tableRows());
    }

    public function testCoreAccessApprovedInAWorkspaceEndsWhenThePluginIsOffOrUninstalledForEverybody(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->pdo->prepare("INSERT INTO roles (name, description, tenant_id, plugin_key, created_at) VALUES ('acme-sync', '', NULL, ?, NOW())")->execute([$this->plugin]);
        $this->installFromStore('1.0.0', []);
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);

        $this->approveInTheWorkspace();
        self::assertSame(200, $this->plugins->disable(new Request('POST', '/x'), ['name' => $this->plugin])->getStatusCode());
        self::assertSame(0, $this->approvals());
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        self::assertSame(0, $this->approvals(), 'turning it on again asks for a new approval');

        $this->approveInTheWorkspace();
        $this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin]);
        self::assertSame(0, $this->approvals());
        $this->plugins->reinstall(new Request('POST', '/x'), ['name' => $this->plugin]);
        self::assertSame(0, $this->approvals());
    }

    /**
     * No way to update goes through switching off or uninstalling as the
     * operator does it: from a store, after approving what is new, or by
     * uploading over an installed one, which is refused.
     */
    public function testUpdatingKeepsWhatWasApproved(): void
    {
        $this->installWithRole(['acme:read']);
        $this->approveInTheWorkspace();
        $this->approveForEveryWorkspace();

        self::assertSame('updated', $this->update('1.1.0', ['acme:read'])['status']);
        self::assertSame(2, $this->approvals(), 'a store update');
        self::assertSame(['calendar:manage'], $this->givenToTheRole(), 'and the grant behind the one for every workspace');

        self::assertSame('waiting_approval', $this->update('2.0.0', ['acme:read', 'acme:delete'])['status']);
        self::assertSame('updated', $this->data($this->yesToTheUpdateShown())['status']);
        self::assertSame(2, $this->approvals(), 'an update that asked for more');

        try {
            (new PluginInstaller($this->pluginDir, $this->loader))->installFromBytes($this->zip('3.0.0', []));
            self::fail('an upload does not replace an installed plugin');
        } catch (PluginAlreadyInstalled) {
            self::assertSame(2, $this->approvals(), 'an upload over it');
        }

        $this->boot();
        self::assertSame(2, $this->approvals(), 'a start before it is turned on again');
        self::assertSame(['calendar:manage'], $this->givenToTheRole());
    }

    public function testTheOperatorIsToldWhenApprovalsCannotBeTakenBackAndTheNextLoadDoesIt(): void
    {
        $this->installWithRole([]);
        $this->approveInTheWorkspace();
        $this->approveForEveryWorkspace();

        $this->pdo->exec('ALTER TABLE plugin_core_grants RENAME TO plugin_core_grants_away');
        $off = $this->data($this->plugins->disable(new Request('POST', '/x'), ['name' => $this->plugin]));
        $this->pdo->exec('ALTER TABLE plugin_core_grants_away RENAME TO plugin_core_grants');

        self::assertSame('disabled', $off['state']);
        self::assertStringContainsString('could not be taken back yet', $off['warning'] ?? '');
        self::assertSame(2, $this->approvals());

        $this->boot();
        self::assertSame(0, $this->approvals());
        self::assertSame([], $this->givenToTheRole());

        $this->approveInTheWorkspace();
        $this->boot();
        self::assertSame(1, $this->approvals(), 'done once: a new approval stays');
    }

    public function testWhatAnAdministratorTookAwayStaysAwayAfterOffAndOn(): void
    {
        $this->installWithRole(['acme:read', 'acme:write']);
        $plugin = $this->loader->getPluginInstance($this->loader->getPluginMetadata()[0]['id']);
        self::assertNotNull($plugin);
        $seeder = new PluginRoleSeeder($this->pdo);
        $seeder->catalogue($plugin);
        $seeder->seed($plugin, PluginRoleSeeder::SYSTEM_TENANT_ID);
        self::assertSame(['acme:read', 'acme:write'], $this->givenToTheRole());
        $this->pdo->exec("DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = 'acme:write')");
        $this->approveForEveryWorkspace();

        $off = $this->data($this->plugins->disable(new Request('POST', '/x'), ['name' => $this->plugin]));
        self::assertArrayNotHasKey('warning', $off);
        self::assertSame(['acme:read'], $this->givenToTheRole(), 'the approved core permission ends, its own stays');
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        self::assertSame(['acme:read'], $this->givenToTheRole());

        $this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin]);
        // The queue worker does this, with a loader that has no seeder.
        $worker = new PluginLoader($this->pluginDir, new Router(''));
        $worker->load();
        (new PurgeRemovedPluginsJob($this->pdo, static fn (): PluginLoader => $worker))->purge($worker, gmdate('Y-m-d H:i:s', time() + 31 * 86400));
        self::assertSame([], $this->givenToTheRole(), 'removed for good, nothing is left');
    }

    public function testPurgeWaitsThirtyDaysThenRunsDownAndRemovesTheFiles(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        $this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin]);

        // What two people in two workspaces switched on for it, and one switch for another plugin.
        $slug = (string) \Whity\Sdk\PluginNamespace::slug($this->plugin);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (71, 'Northwind', 'northwind-71'), (72, 'Orbit', 'orbit-72')");
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash) VALUES (71, 'A', 'x'), (72, 'B', 'x')");
        foreach (['plugin_document_readers', 'calendar_outside_syncs'] as $table) {
            $this->pdo->exec("INSERT INTO {$table} (tenant_id, profile_id, plugin) VALUES (71, 71, '{$slug}'), (72, 72, '{$slug}'), (71, 71, 'another')");
        }
        $this->pdo->exec("INSERT INTO calendar_events (tenant_id, profile_id, title, starts_at, ends_at, external_ref, kind, status) VALUES
            (71, 71, 'Busy', '2026-12-28 09:00:00', '2026-12-28 10:00:00', '{$slug}:1', 'external', 'paused'),
            (71, 71, 'Busy', '2026-12-28 09:00:00', '2026-12-28 10:00:00', 'another:1', 'external', 'confirmed')");
        $switches = fn (string $table): array => array_map('strval', array_column(($this->pdo->query("SELECT plugin FROM {$table}") ?: self::fail('no answer'))->fetchAll(PDO::FETCH_ASSOC), 'plugin'));

        $job = new PurgeRemovedPluginsJob($this->pdo, fn (): PluginLoader => $this->loader);

        self::assertSame([], $job->purge($this->loader, gmdate('Y-m-d H:i:s', time() + 29 * 86400))['purged']);
        self::assertSame(1, $this->tableRows(), 'kept inside the 30 days');
        self::assertCount(3, $switches('plugin_document_readers'), 'a reinstall finds them again');

        $result = $job->purge($this->loader, gmdate('Y-m-d H:i:s', time() + 31 * 86400));

        self::assertSame([$this->plugin], $result['purged']);
        self::assertFalse($this->tableExists(), "the plugin's down() ran");
        self::assertSame(['another'], $switches('plugin_document_readers'), 'only its own rows go');
        self::assertSame(['another'], $switches('calendar_outside_syncs'));
        self::assertSame(
            ['cancelled', 'confirmed'],
            array_column(($this->pdo->query("SELECT status FROM calendar_events WHERE tenant_id = 71 ORDER BY id") ?: self::fail('no answer'))->fetchAll(PDO::FETCH_ASSOC), 'status')
        );
        self::assertDirectoryDoesNotExist($this->pluginDir . '/' . $this->plugin);
        self::assertSame([], $this->records->removals());
        self::assertNull($this->records->install($this->plugin));
    }

    /** WHIT-2101: "After that the data is deleted" also means what core stored for the plugin. */
    public function testPurgeDeletesTheFilesAndSecretsOfThatPluginOnly(): void
    {
        [$job, $files, $slug, $workspaces] = $this->storedData();
        foreach ($workspaces as $id) {
            $files->put("tenants/{$id}/{$slug}/items/1/a.png", 'x');
            $files->put("tenants/{$id}/{$slug}_tools/a.png", 'another plugin');
            $files->put("tenants/{$id}/documents/1/a.pdf", 'the workspace');
            $this->secret($id, $slug);
            $this->secret($id, $slug . '_tools');
        }

        $job->purge($this->loader, gmdate('Y-m-d H:i:s', time() + 29 * 86400));
        self::assertCount(count($workspaces), $this->secretsOf($slug), 'kept inside the 30 days');

        $result = $job->purge($this->loader, gmdate('Y-m-d H:i:s', time() + 31 * 86400));

        self::assertSame([$this->plugin], $result['purged']);
        self::assertSame([], $this->secretsOf($slug));
        self::assertCount(count($workspaces), $this->secretsOf($slug . '_tools'));
        foreach ($workspaces as $id) {
            self::assertSame(["tenants/{$id}/{$slug}_tools/a.png", "tenants/{$id}/documents/1/a.pdf"], $this->sorted($files->list("tenants/{$id}/")));
        }
    }

    /**
     * A plugin installed later under the same name starts from nothing: it doesn't take
     * over the addresses, switches and waiting work of the one that is gone (WHIT-2120).
     */
    public function testAPurgedPluginLeavesNoAddressSwitchOrJobBehind(): void
    {
        [$job, , $slug, [$one]] = $this->storedData();
        $keys = new PublicFormKeyRepository($this->pdo);
        $mine = $keys->issue($one, $this->plugin, 'contact', 'Site', ['https://example.com'], null);
        $other = $keys->issue($one, $this->plugin . 'x', 'contact', 'Site', ['https://example.com'], null);
        $jobs = new JobRepository($this->pdo);
        $jobs->enqueue($one, $slug . ':send', ['email' => 'sara@example.com']);
        $dead = (int) $jobs->enqueue($one, $slug . ':sync', ['email' => 'omar@example.com']);
        $jobs->deadLetter($dead, 'no');
        $jobs->enqueue($one, $slug . 'x:send', []);
        $jobs->enqueue($one, 'core.work', []);
        $switches = new CodePluginActivation($this->pdo);
        $switches->setEnabled($one, $this->plugin, true);
        $switches->setEnabled($one, $this->plugin . 'x', true);
        $this->pdo->prepare('INSERT INTO plugin_agent_context_grants (plugin_name) VALUES (?)')->execute([$this->plugin]);

        self::assertSame([$this->plugin], $job->purge($this->loader, gmdate('Y-m-d H:i:s', time() + 31 * 86400))['purged']);

        $names = $this->pdo->query('SELECT name FROM jobs');
        self::assertNotFalse($names);
        $names = $names->fetchAll(PDO::FETCH_COLUMN);
        sort($names);
        $left = [
            'address' => $keys->findLive((string) $mine['key']) !== null,
            'jobs' => $names,
            'switch' => (new CodePluginActivation($this->pdo))->isOn($this->plugin, $one),
        ];
        $granted = $this->pdo->query('SELECT COUNT(*) FROM plugin_agent_context_grants');
        self::assertNotFalse($granted);
        $left['granted'] = (int) $granted->fetchColumn();

        self::assertSame(['address' => false, 'jobs' => [$slug . 'x:send', 'core.work'], 'switch' => false, 'granted' => 0], $left);
        self::assertNotNull($keys->findLive((string) $other['key']), "another plugin's address stays");
        self::assertTrue((new CodePluginActivation($this->pdo))->isOn($this->plugin . 'x', $one), "another plugin's switch stays");
    }

    public function testAStorageThatDoesNotAnswerIsTriedAgain(): void
    {
        [$good, $files, $slug, $workspaces] = $this->storedData();
        $files->put("tenants/{$workspaces[0]}/{$slug}/a.png", 'x');
        $later = gmdate('Y-m-d H:i:s', time() + 31 * 86400);
        $broken = new PurgeRemovedPluginsJob($this->pdo, fn (): PluginLoader => $this->loader, stored: new PluginStoredData($this->pdo, static fn () => throw new \RuntimeException('down')));

        self::assertSame([$this->plugin], $broken->purge($this->loader, $later)['failed']);
        self::assertDirectoryExists($this->pluginDir . '/' . $this->plugin);
        self::assertSame([$this->plugin], $good->purge($this->loader, $later)['purged']);
        self::assertSame([], $files->list("tenants/{$workspaces[0]}/"));
    }

    public function testFilesNobodyCanTellApartStay(): void
    {
        [, $files, , $workspaces] = $this->storedData();
        $stored = new PluginStoredData($this->pdo, static fn () => $files);
        $files->put("tenants/{$workspaces[0]}/documents/1/a.pdf", 'the workspace');
        $files->put("tenants/{$workspaces[0]}/acme/a.png", 'x');
        $this->secret($workspaces[0], 'acme');

        self::assertSame(['files' => 0, 'secrets' => 0, 'left' => [$workspaces[0] => ['files' => 1, 'secrets' => 0]]], $stored->remove('Documents', []), "a name core's own folder has");
        self::assertSame(['files' => 0, 'secrets' => 0, 'left' => [$workspaces[0] => ['files' => 1, 'secrets' => 1]]], $stored->remove('Acme', ['acme']), 'another plugin with the same slug stays');
        self::assertSame(['files' => 1, 'secrets' => 1, 'left' => []], $stored->remove('Acme', ['Other', 'Acme_Tools']));
        self::assertSame(["tenants/{$workspaces[0]}/documents/1/a.pdf"], $files->list("tenants/{$workspaces[0]}/"));
    }

    /**
     * A workspace can have a plugin of its own with the same short name. Its files and secrets stay
     * in that workspace, and go in the others. A name that only starts the same holds nothing back.
     */
    public function testAWorkspacesOwnPluginOfTheSameNameKeepsWhatIsThere(): void
    {
        [, $files, $slug, [$one, $two]] = $this->storedData();
        [$three, $four] = [$this->workspace('three'), $this->workspace('four')];
        $this->ownPlugin($one, strtoupper($this->plugin), live: true);
        $this->ownPlugin($two, $this->plugin . '_tools', live: true);
        $this->ownPlugin($three, $this->plugin, live: false); // published once, no longer in use
        foreach ([$one, $two, $three, $four] as $id) {
            $files->put("tenants/{$id}/{$slug}/a.png", 'x');
            $files->put("tenants/{$id}/{$slug}/b.png", 'x');
            $this->secret($id, $slug);
        }
        $log = new class extends \Psr\Log\AbstractLogger {
            /** @var list<array<string, mixed>> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $context;
            }
        };

        $job = new PurgeRemovedPluginsJob($this->pdo, fn (): PluginLoader => $this->loader, null, $log, new PluginStoredData($this->pdo, static fn () => $files));
        self::assertSame([$this->plugin], $job->purge($this->loader, gmdate('Y-m-d H:i:s', time() + 31 * 86400))['purged']);

        self::assertEqualsCanonicalizing([$one, $three], $this->secretsOf($slug));
        self::assertSame([2, 0, 2, 0], array_map(static fn (int $id): int => count($files->list("tenants/{$id}/{$slug}/")), [$one, $two, $three, $four]));
        self::assertSame([
            ['plugin' => $this->plugin, 'tenant_id' => $one, 'files' => 2, 'secrets' => 1],
            ['plugin' => $this->plugin, 'tenant_id' => $three, 'files' => 2, 'secrets' => 1],
        ], $log->lines);
    }

    /** The storage goes down in the middle of a workspace. The next run finishes, and takes nothing else. */
    public function testASecondRunFinishesWhatAFailedStorageLeft(): void
    {
        [$good, $files, $slug, [$one, $two]] = $this->storedData();
        foreach ([$one, $two] as $id) {
            $this->secret($id, $slug);
            foreach (['a', 'b', 'c'] as $name) {
                $files->put("tenants/{$id}/{$slug}/{$name}.png", 'x');
            }
            $files->put("tenants/{$id}/{$slug}_tools/a.png", 'another plugin');
        }
        $deleted = 0;
        $failing = $this->createStub(StorageDriverInterface::class);
        $failing->method('list')->willReturnCallback($files->list(...));
        $failing->method('delete')->willReturnCallback(static function (string $key) use ($files, &$deleted): void {
            if ($deleted === 2) {
                throw new StorageException('down');
            }
            $files->delete($key);
            $deleted++;
        });
        $later = gmdate('Y-m-d H:i:s', time() + 31 * 86400);
        $broken = new PurgeRemovedPluginsJob($this->pdo, fn (): PluginLoader => $this->loader, stored: new PluginStoredData($this->pdo, static fn () => $failing));

        self::assertSame([$this->plugin], $broken->purge($this->loader, $later)['failed']);
        self::assertSame([1, 3], [count($files->list("tenants/{$one}/{$slug}/")), count($files->list("tenants/{$two}/{$slug}/"))]);
        self::assertDirectoryExists($this->pluginDir . '/' . $this->plugin);
        self::assertNotNull($this->records->removal($this->plugin));

        self::assertSame([$this->plugin], $good->purge($this->loader, $later)['purged']);
        self::assertSame([], $this->secretsOf($slug));
        foreach ([$one, $two] as $id) {
            self::assertSame(["tenants/{$id}/{$slug}_tools/a.png"], $files->list("tenants/{$id}/"));
        }
    }

    /** WHIT-2108: at once is the same clean-up without the wait, and only after the plugin's name is given. */
    public function testRemovingAtOnceAsksForTheNameAndLeavesNothing(): void
    {
        [, $files, $slug, [$one]] = $this->storedData();
        $this->plugins->reinstall(new Request('POST', '/x'), ['name' => $this->plugin]);
        $this->plugins->setStoredData(new PluginStoredData($this->pdo, static fn () => $files));
        $files->put("tenants/{$one}/{$slug}/a.png", 'x');
        $this->secret($one, $slug);

        foreach ([[], ['confirm' => strtolower($this->plugin)], ['confirm' => true]] as $wrong) {
            $asked = $this->removeNow($wrong);
            self::assertSame(422, $asked->getStatusCode());
            $details = json_decode($asked->getBody(), true)['details'];
            self::assertSame(['confirm_name', $this->plugin, 1, 1], [$details['reason'], $details['plugin'], $details['deletes']['files'], $details['deletes']['secrets']]);
            self::assertSame([$this->table()], $details['deletes']['tables']);
        }
        self::assertSame('active', $this->mustBeListed()['status'], 'asking changes nothing');
        self::assertSame([1, [$one]], [$this->tableRows(), $this->secretsOf($slug)]);
        self::assertTrue($files->exists("tenants/{$one}/{$slug}/a.png"));

        $done = $this->removeNow(['confirm' => $this->plugin]);

        self::assertSame(200, $done->getStatusCode(), $done->getBody());
        self::assertSame([1, 1], [$this->data($done)['files'], $this->data($done)['secrets']]);
        self::assertFalse($this->tableExists(), "the plugin's down() ran");
        self::assertSame([[], []], [$this->secretsOf($slug), $files->list("tenants/{$one}/")]);
        self::assertDirectoryDoesNotExist($this->pluginDir . '/' . $this->plugin);
        self::assertSame([], $this->records->removals());
    }

    public function testAnUninstalledPluginCanBeRemovedBeforeItsThirtyDaysAreOver(): void
    {
        [, $files] = $this->storedData();
        $this->plugins->setStoredData(new PluginStoredData($this->pdo, static fn () => $files));

        self::assertSame(422, $this->removeNow([])->getStatusCode());
        self::assertSame(200, $this->removeNow(['confirm' => $this->plugin])->getStatusCode());
        self::assertFalse($this->tableExists());
        self::assertSame([], $this->records->removals());
    }

    public function testRemovingAtOnceKeepsEverythingItCouldNotDelete(): void
    {
        $this->installFromStore('1.0.0', [], failingDown: true);
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        $files = new LocalStorageDriver($this->workDir . '/files');
        $this->plugins->setStoredData(new PluginStoredData($this->pdo, static fn () => $files));

        $failed = $this->removeNow(['confirm' => $this->plugin]);

        self::assertSame(409, $failed->getStatusCode());
        self::assertDirectoryExists($this->pluginDir . '/' . $this->plugin);
        self::assertNotNull($this->records->removal($this->plugin), 'off, kept, and can be asked for again');

        $this->plugins->setStoredData(new PluginStoredData($this->pdo, static fn () => throw new \RuntimeException('down')));
        self::assertSame(503, $this->removeNow([])->getStatusCode(), 'what would go is not known');
    }

    /** It can't be undone: a key or an app is refused even with the right name, a person is not. */
    public function testOnlyAPersonRemovesAtOnce(): void
    {
        [, $files] = $this->storedData();
        $this->plugins->setStoredData(new PluginStoredData($this->pdo, static fn () => $files));
        $right = ['confirm' => $this->plugin];
        $refused = [
            'nobody' => $this->removeNow($right, null),
            'an AI app' => $this->removeNow($right, (object) ['profile_id' => 1, 'type' => 'mcp']),
            'an agent' => $this->removeNow($right, (object) ['profile_id' => 1, 'principal_kind' => \Whity\Mcp\Auth\McpPrincipal::KIND_AGENT]),
            'inside an AI app call' => \Whity\Mcp\Auth\McpCallerScope::runAs((object) ['profile_id' => 1], fn () => $this->removeNow($right)),
        ];
        \Whity\Core\ApiKeys\ActiveApiKey::set(new \Whity\Core\ApiKeys\ActiveApiKey(1, self::OPERATOR, 1, 'personal', 'k', [], null));
        try {
            $refused['an API key'] = $this->removeNow($right);
            $refused['an API key that only asks'] = $this->removeNow([]);
        } finally {
            \Whity\Core\ApiKeys\ActiveApiKey::reset();
        }

        foreach ($refused as $who => $response) {
            self::assertSame(403, $response->getStatusCode(), $who);
            self::assertStringContainsString('person_only', $response->getBody(), $who);
        }
        self::assertTrue($this->tableExists(), 'nothing went');
        self::assertNotNull($this->records->removal($this->plugin));
        self::assertSame(200, $this->removeNow($right)->getStatusCode());
        self::assertFalse($this->tableExists());
    }

    public function testRemovingAtOnceSaysHowManyWorkspacesUseIt(): void
    {
        [, $files, , [$one, $two]] = $this->storedData();
        $this->plugins->setStoredData(new PluginStoredData($this->pdo, static fn () => $files));
        $use = new \Whity\Core\Plugin\Workspace\CodePluginActivation($this->pdo);
        $says = fn (): int => json_decode($this->removeNow([])->getBody(), true)['details']['deletes']['workspaces'];

        $use->setAccess($this->plugin, $use::CHOOSE);
        self::assertSame(0, $says());
        $use->setEnabled(self::OPERATOR, $this->plugin, true);
        $use->setEnabled($one, $this->plugin, true);
        $use->setEnabled($two, $this->plugin, false);
        self::assertSame(1, $says(), 'not the system workspace, not the one that turned it off');
        $this->plugins->reinstall(new Request('POST', '/x'), ['name' => $this->plugin]);
        self::assertSame(['workspaces' => 1, 'all' => false], $this->mustBeListed()['used_by']);
        $use->setAccess($this->plugin, $use::ALL);
        self::assertSame((int) $this->rows('SELECT COUNT(*) AS n FROM tenants WHERE id <> 0')[0]['n'], $says());
        $use->setAccess($this->plugin, $use::OPERATOR);
        self::assertSame(0, $says());
    }

    /** Who had it on hears it in the Inbox: removed, back, and in the end that the data is gone. Nobody else does. */
    public function testTheWorkspacesThatHadItOnAreTold(): void
    {
        [$files, $one, $two, $off] = $this->usedInTwoWorkspaces();
        $this->uninstall();
        $this->pdo->prepare("UPDATE plugin_removals SET removed_at = '2026-12-10 22:30:00', purge_after = '2027-01-09 22:30:00' WHERE plugin_name = ?")->execute([$this->plugin]);

        $told = $this->notices();
        self::assertSame([$one['admin'], $one['owner'], $two['admin']], array_column($told, 'to'), 'owners and admins, not a member, not the workspace that turned it off, not the system workspace');
        self::assertSame(["Shop orders was removed from one{$this->plugin}", 'أُزيلت إضافة طلبات المتجر من two' . $this->plugin], [$told[0]['subject'], $told[2]['subject']]);
        self::assertStringNotContainsStringIgnoringCase('export', $told[0]['body']);

        $this->plugins->reinstall(new Request('POST', '/x'), ['name' => $this->plugin]);
        self::assertSame([
            [$one['admin'], "Shop orders is back in one{$this->plugin}, with everything you saved in it."],
            [$one['owner'], "Shop orders is back in one{$this->plugin}, with everything you saved in it."],
            [$two['admin'], "عادت إضافة طلبات المتجر إلى two{$this->plugin} بكل ما حفظته فيها."],
        ], array_map(static fn (array $n): array => [$n['to'], $n['subject']], $this->notices()));

        $this->uninstall();
        $this->notices();
        // Switched on for another one meanwhile: it never had it, so it hears nothing.
        (new \Whity\Core\Plugin\Workspace\CodePluginActivation($this->pdo))->setEnabled($off, $this->plugin, true);
        $slug = strtolower($this->plugin);
        $this->ownPlugin($two['id'], $this->plugin, live: true);
        $files->put("tenants/{$two['id']}/{$slug}/a.png", 'x');
        $job = new PurgeRemovedPluginsJob($this->pdo, fn (): PluginLoader => $this->loader, stored: new PluginStoredData($this->pdo, static fn () => $files));
        self::assertSame([$this->plugin], $job->purge($this->loader, gmdate('Y-m-d H:i:s', time() + 31 * 86400))['purged']);

        $gone = $this->notices();
        self::assertSame([$one['admin'], $one['owner'], $two['admin']], array_column($gone, 'to'));
        self::assertSame(["What Shop orders kept in one{$this->plugin} was deleted", 'حُذف معظم ما حفظته إضافة طلبات المتجر في two' . $this->plugin], [$gone[0]['subject'], $gone[2]['subject']]);
        self::assertStringNotContainsString('A few files stayed', $gone[0]['body']);
        self::assertStringEndsWith('بقيت ملفات قليلة، لأن إضافة أخرى بالاسم نفسه قد تستخدمها.', $gone[2]['body']);
        self::assertSame([], $this->rows("SELECT channel FROM notification_deliveries WHERE channel <> 'in_app'"), 'in the Inbox only');
    }

    /** The same moment is another day in Amman, and Jordan's December is كانون الأول. */
    public function testANoticeHasTheDatesOfItsWorkspace(): void
    {
        [, $one, $two] = $this->usedInTwoWorkspaces();
        $this->records->markRemoved($this->plugin, $this->plugin, '1.0.0', true, null);
        $this->pdo->prepare("UPDATE plugin_removals SET removed_at = '2026-12-10 22:30:00', purge_after = '2027-01-09 22:30:00' WHERE plugin_name = ?")->execute([$this->plugin]);

        \Whity\Core\Plugin\PluginRemovalNotifier::forInstallation($this->pdo)->removed($this->plugin, null);

        $body = array_column($this->notices(), 'body', 'to');
        self::assertSame('Whoever runs this site removed it on 10 December 2026. Its screens are gone, and what you saved in it is kept until 9 January 2027. After that it is deleted for good. If you still need it, ask them before that day.', $body[$one['admin']]);
        self::assertSame('أزالها مشغّل المنصة في 11 كانون الأول 2026. اختفت شاشاتها، ويبقى ما حفظته فيها حتى 10 كانون الثاني 2027. بعد ذلك يُحذف نهائيًا. إن كنت لا تزال تحتاج إليها فتواصل معه قبل ذلك اليوم.', $body[$two['admin']]);
    }

    public function testRemovingAtOnceSendsOneNotice(): void
    {
        [$files, $one] = $this->usedInTwoWorkspaces();
        $this->plugins->setStoredData(new PluginStoredData($this->pdo, static fn () => $files));
        $this->removeNow([]);
        self::assertSame([], $this->notices(), 'asking tells nobody');

        self::assertSame(200, $this->removeNow(['confirm' => $this->plugin])->getStatusCode());

        $told = $this->notices();
        self::assertCount(3, $told);
        self::assertSame([$one['admin'], "Shop orders was removed from one{$this->plugin}, with its data"], [$told[0]['to'], $told[0]['subject']]);
        self::assertStringContainsString("What you saved in it is deleted and can't be brought back.", $told[0]['body']);
        self::assertStringContainsString('حُذف ما حفظته فيها ولا يمكن استعادته.', $told[2]['body']);
    }

    /** The clean-up never touches a workspace's own bucket, so its notice says that those files are still there. */
    #[TestWith([false, 'What Shop orders kept in one{plugin} was deleted, except files in your own storage', 'حُذف ما حفظته إضافة طلبات المتجر في two{plugin}، ما عدا الملفات في مساحة التخزين الخاصة بك'])]
    #[TestWith([true, 'Shop orders was removed from one{plugin}, with its data', 'أُزيلت إضافة طلبات المتجر من two{plugin} مع بياناتها'])]
    public function testAWorkspaceWithItsOwnStorageHearsThatItsFilesThereStay(bool $atOnce, string $english, string $arabic): void
    {
        [$files, $one, $two] = $this->usedInTwoWorkspaces();
        foreach ([$one['id'], $two['id']] as $id) {
            (new TenantStorageConfigRepository($this->pdo))->upsert($id, ['endpoint' => 'https://s3.example.com', 'region' => 'eu', 'bucket' => 'theirs', 'access_key' => 'k', 'secret_encrypted' => 'sealed']);
        }
        $stored = new PluginStoredData($this->pdo, static fn () => $files);
        if ($atOnce) {
            $this->plugins->setStoredData($stored);
            self::assertSame(200, $this->removeNow(['confirm' => $this->plugin])->getStatusCode());
        } else {
            $this->uninstall();
            $this->notices();
            (new PurgeRemovedPluginsJob($this->pdo, fn (): PluginLoader => $this->loader, stored: $stored))->purge($this->loader, gmdate('Y-m-d H:i:s', time() + 31 * 86400));
        }

        $told = $this->notices();
        self::assertSame(str_replace('{plugin}', $this->plugin, [$english, $arabic]), [$told[0]['subject'], $told[2]['subject']]);
        self::assertStringEndsWith(' Files in your own storage are still there; delete them yourselves if you want.', $told[0]['body']);
        self::assertStringEndsWith(' الملفات في مساحة التخزين الخاصة بك ما زالت فيها، ويمكنك حذفها بنفسك إن أردت.', $told[2]['body']);
    }

    /**
     * A known limit: removing at once doesn't stop a job of the plugin that is running. What the
     * job saves after its folder was emptied stays, until a plugin of that name is removed again.
     */
    public function testWhatARunningJobSavesAfterTheCleanUpStays(): void
    {
        [$clean, $files, $slug, [$one]] = $this->storedData();
        $files->put("tenants/{$one}/{$slug}/before.txt", 'x');
        $jobs = new JobRepository($this->pdo);
        $jobs->enqueue($one, $slug . ':sync', []);
        $registry = new JobRegistry();
        $purged = [];
        $registry->register($slug . ':sync', new class (function () use ($clean, $files, $slug, $one, &$purged): void {
            $purged = $clean->purge($this->loader, only: $this->plugin)['purged'];
            $files->put("tenants/{$one}/{$slug}/after.txt", 'x');
            $this->secret($one, $slug);
        }) implements JobInterface {
            public function __construct(private readonly \Closure $work)
            {
            }

            public function handle(array $payload): array
            {
                ($this->work)();

                return [];
            }
        });

        self::assertTrue((new JobRunner($jobs, $registry))->processNext());

        self::assertSame([$this->plugin], $purged, 'a running job does not hold up the clean-up');
        self::assertSame(["tenants/{$one}/{$slug}/after.txt"], $files->list("tenants/{$one}/"));
        self::assertSame([$one], $this->secretsOf($slug));
        self::assertSame([], $this->rows("SELECT id FROM jobs WHERE name = '{$slug}:sync'"), 'and the job is not run again');
    }

    /** What failed is not told as done. Once it works, those who had it on hear it, though nobody heard the beginning. */
    public function testAFailedRemovalTellsNobodyUntilTheDataIsGone(): void
    {
        [$files] = $this->usedInTwoWorkspaces();
        $this->plugins->setStoredData(new PluginStoredData($this->pdo, static fn () => throw new \RuntimeException('down')));
        self::assertSame(409, $this->removeNow(['confirm' => $this->plugin])->getStatusCode());
        self::assertSame([], $this->notices());

        $this->plugins->setStoredData(new PluginStoredData($this->pdo, static fn () => $files));
        self::assertSame(200, $this->removeNow(['confirm' => $this->plugin])->getStatusCode());
        self::assertSame("What Shop orders kept in one{$this->plugin} was deleted", $this->notices()[0]['subject']);
    }

    /** Why the first notice offers no download: the copy of a workspace has nothing of a plugin that is off. */
    public function testTheCopyOfAWorkspaceNamesAnUninstalledPluginsDataAsMissing(): void
    {
        [, $one] = $this->usedInTwoWorkspaces();
        $this->uninstall();
        $table = $this->table();
        $this->pdo->exec("DROP TABLE {$table}");
        $this->pdo->exec("CREATE TABLE {$table} (id INTEGER, tenant_id INTEGER)");
        $this->pdo->exec("INSERT INTO {$table} VALUES (1, {$one['id']})");
        $later = new PluginLoader($this->pluginDir, new Router(''));
        $later->load();

        self::assertNotContains($this->plugin, array_map(static fn ($p): string => $p->getName(), $later->getPlugins()));
        $parts = array_filter((new \Whity\Core\Tenant\Export\ExportPlugins($this->pdo))->of($one['id'], $later->getPlugins()), static fn ($p): bool => $p->name === strtolower($table));
        self::assertCount(1, $parts);
        self::assertNull(array_values($parts)[0]->part);
    }

    private function uninstall(): void
    {
        self::assertSame(200, $this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin])->getStatusCode());
    }

    /**
     * On in two workspaces, the second in Arabic in Amman; off in a third.
     *
     * @return array{LocalStorageDriver, array{id: int, admin: int, owner: int}, array{id: int, admin: int}, int}
     */
    private function usedInTwoWorkspaces(): array
    {
        $this->installFromStore('1.0.0', []);
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        [$one, $two, $off] = [$this->workspace('one'), $this->workspace('two'), $this->workspace('off')];
        $use = new \Whity\Core\Plugin\Workspace\CodePluginActivation($this->pdo);
        $use->setAccess($this->plugin, $use::CHOOSE);
        foreach ([$one, $two, self::OPERATOR] as $id) {
            $use->setEnabled($id, $this->plugin, true);
        }
        $settings = new TenantSettingsRepository($this->pdo);
        $settings->set($two, SettingsRegistry::LOCALE, 'ar-JO');
        $settings->set($two, SettingsRegistry::TIMEZONE, 'Asia/Amman');
        $people = [$this->member($one, 'admin'), $this->member($one, 'user'), $this->member($two, 'admin')];
        $this->member($one, 'user');
        $this->member($off, 'admin');
        $this->pdo->prepare('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (?, ?)')->execute([$one, $people[1]]);

        return [new LocalStorageDriver($this->workDir . '/files'), ['id' => $one, 'admin' => $people[0], 'owner' => $people[1]], ['id' => $two, 'admin' => $people[2]], $off];
    }

    private function member(int $workspace, string $role): int
    {
        $this->pdo->exec("INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_secret, two_factor_backup_codes_version, token_epoch, status, created_at, updated_at) VALUES ('Someone', '', false, NULL, 0, 0, 'active', NOW(), NOW())");
        $id = (int) $this->pdo->lastInsertId();
        $roles = $this->pdo->prepare('SELECT id FROM roles WHERE tenant_id IS NULL AND name = ?');
        $roles->execute([$role]);
        $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, is_primary, status, kind, created_at) VALUES (?, ?, ?, NULL, true, 'active', 'member', NOW())")->execute([$id, $workspace, (int) $roles->fetchColumn()]);

        return $id;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private int $readUpTo = 0;

    /** @return list<array{to: int, subject: string, body: string}> the notices since the last look */
    private function notices(): array
    {
        $new = $this->rows("SELECT id, recipient_profile_id, subject, body FROM notifications WHERE id > {$this->readUpTo} ORDER BY id");
        $this->readUpTo = (int) (end($new)['id'] ?? $this->readUpTo);

        return array_map(static fn (array $n): array => ['to' => (int) $n['recipient_profile_id'], 'subject' => (string) $n['subject'], 'body' => (string) $n['body']], $new);
    }

    /** @param array<string, mixed> $more */
    private function removeNow(array $more, ?object $user = new \stdClass()): Response
    {
        $request = new Request('POST', '/x', [], (string) json_encode(['now' => true] + $more));
        $request->user = $user;

        return $this->plugins->uninstall($request, ['id' => $this->plugin]);
    }

    /** A folder core starts to use must be on the list, or a plugin of that name would take it along. */
    public function testEveryFolderCoreWritesToIsKnown(): void
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                preg_match_all("/StorageKey::build\\([^,]+, '([a-z-]+)|const (?:STORAGE_)?SEGMENT = '([a-z-]+)/", (string) file_get_contents($file->getPathname()), $m);
                $found = [...$found, ...$m[1], ...$m[2]];
            }
        }

        self::assertSame(PluginStoredData::CORE_FOLDERS, $this->sorted(array_values(array_unique(array_filter($found)))));
    }

    /**
     * An uninstalled plugin, the job with a storage of its own, and two workspaces.
     *
     * @return array{PurgeRemovedPluginsJob, LocalStorageDriver, string, array{int, int}}
     */
    private function storedData(): array
    {
        $this->installFromStore('1.0.0', []);
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        $this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin]);
        $workspaces = [$this->workspace('one'), $this->workspace('two')];
        $files = new LocalStorageDriver($this->workDir . '/files');

        return [new PurgeRemovedPluginsJob($this->pdo, fn (): PluginLoader => $this->loader, stored: new PluginStoredData($this->pdo, static fn () => $files)), $files, strtolower($this->plugin), $workspaces];
    }

    private function workspace(string $name): int
    {
        $this->pdo->prepare('INSERT INTO tenants (name, slug) VALUES (?, ?)')->execute([$name . $this->plugin, $name . strtolower($this->plugin)]);

        return (int) $this->pdo->lastInsertId();
    }

    /** A plugin a workspace published for itself. */
    private function ownPlugin(int $workspace, string $name, bool $live): void
    {
        $this->pdo->prepare("INSERT INTO plugin_manifest_versions (tenant_id, plugin_key, version, manifest, hash) VALUES (?, ?, '1.0.0', '{}', ?)")->execute([$workspace, $name, str_repeat('a', 64)]);
        if ($live) {
            $version = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('INSERT INTO tenant_plugins (tenant_id, plugin_key, active_version_id) VALUES (?, ?, ?)')->execute([$workspace, $name, $version]);
        }
    }

    private function secret(int $workspace, string $plugin): void
    {
        $this->pdo->prepare("INSERT INTO plugin_secrets (tenant_id, plugin, secret_key, value, created_at, updated_at) VALUES (?, ?, 'key', 'sealed', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$workspace, $plugin]);
    }

    /** @return list<int> */
    private function secretsOf(string $plugin): array
    {
        $stmt = $this->pdo->prepare('SELECT tenant_id FROM plugin_secrets WHERE plugin = ?');
        $stmt->execute([$plugin]);

        return array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * @param list<string> $all
     * @return list<string>
     */
    private function sorted(array $all): array
    {
        sort($all);

        return $all;
    }

    public function testAFailedDownKeepsTheCodeAndTheRowToTryAgain(): void
    {
        $this->installFromStore('1.0.0', [], failingDown: true);
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        $this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin]);

        $job = new PurgeRemovedPluginsJob($this->pdo, fn (): PluginLoader => $this->loader);
        $result = $job->purge($this->loader, gmdate('Y-m-d H:i:s', time() + 31 * 86400));

        self::assertSame([$this->plugin], $result['failed']);
        self::assertDirectoryExists($this->pluginDir . '/' . $this->plugin);
        self::assertTrue($this->data($this->plugins->removed(new Request('GET', '/x')))[0]['purge_failed']);
    }

    /** WHIT-2087: a down() that keeps records refuses a rollback, and lets the clean-up through. */
    public function testDataAPluginProtectsGoesWithTheCleanUpAndStaysOnARollback(): void
    {
        $this->installKeepingRecords();

        // Going back a version, by the command an operator runs.
        $migrate = new MigrationsCommand(Database::withFactory(fn (): PDO => $this->pdo, 86400, 86400), $this->loader, $this->workDir);
        ob_start();
        try {
            $exit = $migrate->execute(['rollback', '--plugin', $this->plugin]);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertNotSame(0, $exit, $output);
        self::assertStringContainsString('records would be lost', $output);
        self::assertSame(1, $this->tableRows(), 'nothing was lost');

        // The same step by the host's runner, outside the clean-up.
        try {
            (new PluginMigrationRunner($this->pdo))->rollBackForPlugin($this->instance());
            self::fail('a rollback with records is refused');
        } catch (\RuntimeException $refused) {
            self::assertStringContainsString('records would be lost', $refused->getMessage());
        }

        $this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin]);
        $result = $this->purge();

        self::assertSame([$this->plugin], $result['purged']);
        self::assertFalse($this->tableExists(), 'the data is gone');
        self::assertDirectoryDoesNotExist($this->pluginDir . '/' . $this->plugin);
        self::assertFalse(PluginDataRemoval::isFor($this->plugin), 'only while it runs');
    }

    /** WHIT-2087: stopped halfway, the clean-up carries on with what is left. */
    public function testACleanUpThatStoppedHalfwayFinishesOnTheNextRun(): void
    {
        $stop = str_replace('\\', '/', $this->workDir) . '/stop';
        touch($stop);
        $this->installKeepingRecords("if (file_exists('{$stop}')) { throw new \\RuntimeException('stopped'); }");
        $this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin]);

        self::assertSame([$this->plugin], $this->purge()['failed']);
        self::assertSame(['Create' . $this->plugin . 'Items'], $this->appliedSteps(), 'the newer step is undone, the older one is left');
        self::assertSame(1, $this->tableRows());
        self::assertFalse(PluginDataRemoval::isFor($this->plugin), 'a clean-up that failed leaves nothing set');

        unlink($stop);
        self::assertSame([$this->plugin], $this->purge()['purged']);
        self::assertSame([], $this->appliedSteps());
        self::assertFalse($this->tableExists());
    }

    /** WHIT-2087: stopped after the files went and before the row did. */
    public function testACleanUpThatStoppedAfterTheFilesWentIsForgottenOnTheNextRun(): void
    {
        $this->installKeepingRecords();
        $this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin]);
        $row = $this->records->removal($this->plugin);
        self::assertNotNull($row);
        $this->purge();
        $this->records->markRemoved($this->plugin, (string) $row['plugin_key'], '1.0.0', true, null);

        self::assertSame([], $this->appliedSteps());
        $this->freshLoader();

        self::assertSame([$this->plugin], $this->purge()['purged']);
        self::assertSame([], $this->records->removals());
    }

    /** WHIT-2087: without the plugin's code its data can't go, so nothing is forgotten. */
    public function testACleanUpOfAPluginThatCannotBeLoadedFailsAndIsTriedAgain(): void
    {
        $this->installKeepingRecords();
        $this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin]);
        $steps = $this->appliedSteps();
        $entry = $this->pluginDir . '/' . $this->plugin . '/' . $this->plugin . 'Plugin.php';
        rename($entry, $entry . '.away');
        $this->freshLoader();

        $tried = $this->purge();
        self::assertSame([[], [$this->plugin]], [$tried['purged'], $tried['failed']]);
        self::assertStringContainsString('could not be loaded', $tried['reasons'][$this->plugin]);
        self::assertSame($steps, $this->appliedSteps());
        self::assertCount(2, $steps);
        self::assertSame(1, $this->tableRows());
        self::assertFileExists($entry . '.away');
        $told = $this->data($this->plugins->removed(new Request('GET', '/x')))[0];
        self::assertTrue($told['purge_failed'], 'the operator is told');
        self::assertFalse($told['purge_blocked']);
        self::assertSame('2099010105', $this->records->purgeWindow('2099-01-01 05:00:00'), 'tried every hour');
        self::assertSame(0, $this->purgesLogged());

        rename($entry . '.away', $entry);
        $this->freshLoader();

        $done = $this->purge();
        self::assertSame([[$this->plugin], []], [$done['purged'], $done['failed']]);
        self::assertFalse($this->tableExists());
        self::assertSame(1, $this->purgesLogged());
    }

    /** WHIT-2087: the sign is one plugin's, and only the clean-up gives it. */
    public function testABlockedPluginIsNeverRunAndKeepsItsDataUntilItMayRunAgain(): void
    {
        $ran = $this->workDir . '/ran';
        $this->installKeepingRecords("file_put_contents('{$ran}', 'down');");
        $this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin]);
        $steps = $this->appliedSteps();
        // Loading the file at all would leave a mark.
        $entry = $this->pluginDir . '/' . $this->plugin . '/' . $this->plugin . 'Plugin.php';
        $source = (string) file_get_contents($entry);
        file_put_contents($entry, $source . "\nfile_put_contents('{$ran}', 'loaded');\n");

        [$trust, $sign] = $this->trust();
        $list = static fn (int $sequence, array $revoked): string => $sign(PluginTrust::REVOCATIONS, [
            'sequence' => $sequence, 'issued_at' => time(), 'expires_at' => time() + 7 * 86400, 'revoked' => $revoked,
        ]);
        self::assertTrue($trust->applyRevocationList($list(2, [['plugin' => $this->plugin, 'version' => '1.0.0', 'action' => 'kill', 'reason' => 'test']]))['ok']);

        $log = new class () extends \Psr\Log\AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $message . ' ' . ($context['error'] ?? '');
            }
        };
        // The first try is in a worker that loaded the plugin before it was blocked.
        $blocked = ['purged' => [], 'failed' => [$this->plugin], 'reasons' => [$this->plugin => PluginRecords::PURGE_BLOCKED], 'removed' => []];
        self::assertNotNull($this->loader->getPluginInstance((string) $this->records->removals()[0]['plugin_key']));
        $tries = [$this->purge($log)];
        foreach ([1, 2] as $_) {
            $this->loader = new PluginLoader($this->pluginDir, new Router(''));
            $this->loader->setKillSwitch(fn (string $name): bool => (new CodePluginActivation($this->pdo))->isKilled($name));
            $this->loader->load();
            $tries[] = $this->purge($log);
        }
        self::assertSame([$blocked, $blocked, $blocked], $tries);

        self::assertFileDoesNotExist($ran, 'its code never ran');
        self::assertSame($steps, $this->appliedSteps());
        self::assertSame(1, $this->tableRows());
        self::assertFileExists($entry);
        self::assertSame(0, $this->purgesLogged());
        self::assertSame(['[plugins] purge not possible ' . PluginRecords::PURGE_BLOCKED], $log->lines, 'told once');
        self::assertTrue($this->data($this->plugins->removed(new Request('GET', '/x')))[0]['purge_blocked']);
        // Looked at once a day, not every hour.
        self::assertSame('20990101', $this->records->purgeWindow('2099-01-01 05:00:00'));

        // Whity allows it again: the next run finishes.
        self::assertTrue($trust->applyRevocationList($list(3, []))['ok']);
        file_put_contents($entry, $source);
        $this->freshLoader();
        $done = $this->purge($log);
        self::assertSame([[$this->plugin], []], [$done['purged'], $done['failed']]);
        self::assertFalse($this->tableExists());
        self::assertNull($this->records->purgeWindow('2099-01-01 05:00:00'));
    }

    public function testOnlyTheCleanUpSaysDataIsBeingRemoved(): void
    {
        PluginDataRemoval::during('Acme', static function (): void {
            self::assertTrue(PluginDataRemoval::isFor('Acme'));
            self::assertFalse(PluginDataRemoval::isFor('Bakery'));
        });
        self::assertFalse(PluginDataRemoval::isFor('Acme'));

        $callers = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'PluginDataRemoval::during(')) {
                $callers[] = $file->getFilename();
            }
        }
        self::assertSame(['PurgeRemovedPluginsJob.php'], $callers);
    }

    /**
     * WHIT-1308 (#2189): a code package with no signature from Whity is refused
     * before anything in it is unpacked, and the refusal is kept.
     */
    public function testAnUnsignedStorePackageIsRefusedBeforeAnythingIsUnpacked(): void
    {
        $response = $this->installAs('1.0.0', allowUnsigned: false);

        self::assertSame(422, $response->getStatusCode(), $response->getBody());
        self::assertStringContainsString("isn't signed by Whity", $response->getBody());
        self::assertSame([], array_values(array_diff((array) scandir($this->pluginDir), ['.', '..'])));
        self::assertNull($this->records->install($this->plugin));
        self::assertSame(['plugin.store_unsigned.refused'], $this->unsignedAudit());
    }

    /** WHIT-1308: the operator's temporary override lets it in, and says so in the audit log. */
    public function testTheOperatorsOverrideLetsAnUnsignedPackageInAndItIsAudited(): void
    {
        $response = $this->installAs('1.0.0', allowUnsigned: true);

        self::assertSame(201, $response->getStatusCode(), $response->getBody());
        self::assertSame(['plugin.store_unsigned.installed'], $this->unsignedAudit());
        $stmt = $this->pdo->prepare("SELECT metadata FROM audit_log WHERE action = 'plugin.store_unsigned.installed'");
        $stmt->execute();
        $metadata = json_decode((string) $stmt->fetchColumn(), true);
        self::assertIsArray($metadata);
        self::assertSame(hash('sha256', (string) $this->package), $metadata['sha256'] ?? null);
        self::assertSame('install', $metadata['during'] ?? null);
    }

    /** WHIT-1308: a package Whity signed installs with the override off. */
    public function testAPackageWhitySignedInstallsWithoutTheOverride(): void
    {
        [$trust, $sign] = $this->trust();
        $this->package = $this->zip('1.0.0', ['acme:read']);
        $this->attestation = $sign(PluginTrust::ATTESTATION, [
            'plugin' => $this->plugin,
            'version' => '1.0.0',
            'sha256' => hash('sha256', $this->package),
            'issued_at' => time(),
            'expires_at' => time() + 86400,
        ]);

        $response = $this->installAs('1.0.0', allowUnsigned: false, trust: $trust, keepPackage: true);

        self::assertSame(201, $response->getStatusCode(), $response->getBody());
        self::assertSame([], $this->unsignedAudit());
    }

    /**
     * WHIT-1308: a signature that doesn't hold for these bytes (another package,
     * a forged key) is refused even with the override on: the override is for
     * packages Whity hasn't signed yet, not for ones whose signature fails.
     */
    public function testASignatureThatDoesNotHoldIsRefusedEvenWithTheOverride(): void
    {
        [$trust, $sign] = $this->trust();
        $this->package = $this->zip('1.0.0', ['acme:read']);
        $this->attestation = $sign(PluginTrust::ATTESTATION, [
            'plugin' => $this->plugin,
            'version' => '1.0.0',
            'sha256' => hash('sha256', 'some other package'),
            'issued_at' => time(),
            'expires_at' => time() + 86400,
        ]);

        $response = $this->installAs('1.0.0', allowUnsigned: true, trust: $trust, keepPackage: true);

        self::assertSame(422, $response->getStatusCode(), $response->getBody());
        self::assertStringContainsString("doesn't match this package", $response->getBody());
        self::assertSame([], array_values(array_diff((array) scandir($this->pluginDir), ['.', '..'])));
        self::assertSame(['plugin.store_unsigned.refused'], $this->unsignedAudit());
    }

    /** WHIT-1308: an update is new code too; unsigned, it's refused and the installed version stays. */
    public function testAnUnsignedUpdateIsRefusedAndTheInstalledVersionStays(): void
    {
        $this->installFromStore('1.0.0', ['acme:read']);
        $this->catalogue = [['slug' => 'acme', 'name' => 'Acme', 'latest_version' => '1.1.0']];
        $this->package = $this->zip('1.1.0', ['acme:read']);

        $response = $this->store(allowUnsigned: false)->update(new Request('POST', '/x', [], '{}'), ['name' => $this->plugin]);

        self::assertSame(422, $response->getStatusCode(), $response->getBody());
        self::assertSame('1.0.0', $this->install()['version']);
        self::assertStringContainsString("'1.0.0'", $this->liveSource());
    }

    public function testAnUpdateWithNoNewAccessAppliesAndLandsTurnedOff(): void
    {
        $this->installFromStore('1.0.0', ['acme:read']);

        $data = $this->update('1.1.0', ['acme:read']);

        self::assertSame('updated', $data['status']);
        self::assertGreaterThan(0, (new \Whity\Core\Plugin\PluginTopologyEpoch($this->pdo))->current(), 'every other process lets go of the old version');
        self::assertSame('1.1.0', $data['version']);
        self::assertSame('1.1.0', $this->install()['version']);
        self::assertStringContainsString("'1.1.0'", $this->liveSource());
        self::assertFileExists($this->pluginDir . '/' . $this->plugin . '/' . PluginLoader::DIR_DISABLED_SENTINEL);
    }

    /** WHIT-2046: another worker still has the old version in memory. */
    public function testAnUpdateTellsTheOtherWorkersToo(): void
    {
        $this->installFromStore('1.0.0', []);
        $epoch  = new PluginTopologyEpoch($this->pdo);
        $before = $epoch->current();

        $this->update('2.0.0', ['acme:delete']);
        self::assertSame($before, $epoch->current(), 'nothing runs differently while it waits');

        $this->data($this->store()->approveUpdate(new Request('POST', '/x', [], (string) json_encode(
            ['version' => '2.0.0', 'new_permissions' => ['acme:delete'], 'new_domains' => []]
        )), ['name' => $this->plugin]));
        self::assertGreaterThan($before, $epoch->current());
    }

    public function testAnUpdateAskingForANewPermissionWaitsAndTheOldVersionStays(): void
    {
        $this->installFromStore('1.0.0', ['acme:read']);

        $data = $this->update('2.0.0', ['acme:read', 'acme:delete']);

        self::assertSame('waiting_approval', $data['status']);
        self::assertSame(['acme:delete'], $data['new_permissions']);
        self::assertStringContainsString("'1.0.0'", $this->liveSource(), 'old version keeps running');
        self::assertSame('1.0.0', $this->install()['version']);
        self::assertSame('2.0.0', $this->mustBeListed()['install']['update_waiting']['version']);
        self::assertSame(['acme:delete'], $this->mustBeListed()['install']['update_waiting']['new_permissions']);

        $approved = $this->data($this->store()->approveUpdate(new Request('POST', '/x', [], (string) json_encode(
            ['version' => '2.0.0', 'new_permissions' => ['acme:delete'], 'new_domains' => []]
        )), ['name' => $this->plugin]));

        self::assertSame('updated', $approved['status']);
        self::assertStringContainsString("'2.0.0'", $this->liveSource());
        self::assertSame(['acme:read', 'acme:delete'], PluginRecords::decodeList($this->install()['permissions']));
        self::assertNull($this->install()['pending_version']);
    }

    public function testAWaitingUpdateThatWasWithdrawnCannotBeApproved(): void
    {
        [$trust, $sign] = $this->trust();
        $this->installFromStore('1.0.0', []);
        $this->update('2.0.0', ['acme:delete']);
        self::assertTrue($trust->applyRevocationList($sign(PluginTrust::REVOCATIONS, [
            'sequence' => 2,
            'issued_at' => time(),
            'expires_at' => time() + 7 * 86400,
            'revoked' => [['plugin' => $this->plugin, 'version' => '2.0.0', 'reason' => 'unsafe']],
        ]))['ok']);

        $response = $this->store(trust: $trust)->approveUpdate(new Request('POST', '/x'), ['name' => $this->plugin]);

        self::assertSame(422, $response->getStatusCode(), $response->getBody());
        self::assertStringContainsString('withdrawn', $response->getBody());
        self::assertStringContainsString("'1.0.0'", $this->liveSource());
        self::assertSame('1.0.0', $this->install()['version']);
    }

    public function testOnlyTheUpdateThatWasShownIsApproved(): void
    {
        $this->installFromStore('1.0.0', ['acme:read']);
        $shown = $this->update('2.0.0', ['acme:read', 'acme:delete']);
        // Somebody else fetches a newer one before the answer.
        $this->update('2.1.0', ['acme:read', 'acme:delete', 'acme:export'], ['outside_domains' => ['api.example.com']]);
        $approve = fn (array $body): Response => $this->store()->approveUpdate(new Request('POST', '/x', [], (string) json_encode($body)), ['name' => $this->plugin]);

        $now = ['version' => '2.1.0', 'new_permissions' => ['acme:delete', 'acme:export'], 'new_domains' => ['api.example.com']];
        foreach ([
            ['version' => $shown['version'], 'new_permissions' => $shown['new_permissions'], 'new_domains' => $shown['new_domains']],
            ['new_permissions' => ['acme:delete']] + $now,
            ['new_domains' => []] + $now,
            [],
            array_diff_key($now, ['version' => true]),
            array_diff_key($now, ['new_permissions' => true]),
            array_diff_key($now, ['new_domains' => true]),
        ] as $body) {
            $refused = $approve($body);
            self::assertSame(409, $refused->getStatusCode(), $refused->getBody());
            $answer = json_decode($refused->getBody(), true);
            self::assertSame('The update changed. Look at it again.', $answer['error'] ?? null);
            self::assertSame(['code' => 'update_changed'] + $now, $answer['details'] ?? null);
            self::assertStringContainsString("'1.0.0'", $this->liveSource());
            self::assertSame('2.1.0', $this->install()['pending_version']);
        }

        // The one that waits, whatever the order of its lists.
        $approved = $this->data($approve(['new_permissions' => ['acme:export', 'acme:delete']] + $now));
        self::assertSame('updated', $approved['status']);
        self::assertStringContainsString("'2.1.0'", $this->liveSource());
    }

    public function testAnUpdateAskingForANewOutsideDomainWaits(): void
    {
        $this->installFromStore('1.0.0', []);

        $data = $this->update('2.0.0', [], ['outside_domains' => ['api.example.com']]);

        self::assertSame('waiting_approval', $data['status']);
        self::assertSame(['api.example.com'], $data['new_domains']);
    }

    public function testRejectingDropsTheUpdateAndStaysOnTheVersion(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->update('2.0.0', ['acme:delete']);

        $this->store()->rejectUpdate(new Request('POST', '/x'), ['name' => $this->plugin]);

        self::assertNull($this->install()['pending_version']);
        self::assertStringContainsString("'1.0.0'", $this->liveSource());
        self::assertSame(404, $this->store()->approveUpdate(new Request('POST', '/x'), ['name' => $this->plugin])->getStatusCode());
    }

    public function testThePackageDecidesTheVersionAndCannotGoBackwards(): void
    {
        $this->installFromStore('2.0.0', []);
        $this->catalogue = [['slug' => 'acme', 'name' => 'Acme', 'latest_version' => '3.0.0']];
        $this->package = $this->zip('1.0.0', []);

        $response = $this->store()->update(new Request('POST', '/x', [], '{}'), ['name' => $this->plugin]);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString("'2.0.0'", $this->liveSource());
    }

    public function testAnUpdateMustBeTheSamePlugin(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->catalogue = [['slug' => 'acme', 'name' => 'Acme', 'latest_version' => '2.0.0']];
        $this->package = $this->zip('2.0.0', [], name: 'Other' . str_replace('.', '', uniqid('', true)));

        $response = $this->store()->update(new Request('POST', '/x', [], '{}'), ['name' => $this->plugin]);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString("'1.0.0'", $this->liveSource());
    }

    public function testAWorkspaceCannotReinstallUpdateOrSeeTheOperatorsLists(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->update('2.0.0', ['acme:delete']);
        $this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin]);

        TenantContext::reset();
        TenantContext::setTenantId(self::WORKSPACE);
        $params = ['name' => $this->plugin];

        self::assertSame(403, $this->plugins->reinstall(new Request('POST', '/x'), $params)->getStatusCode());
        self::assertSame(403, $this->store()->update(new Request('POST', '/x', [], '{}'), $params)->getStatusCode());
        self::assertSame(403, $this->store()->approveUpdate(new Request('POST', '/x'), $params)->getStatusCode());
        self::assertSame(403, $this->store()->rejectUpdate(new Request('POST', '/x'), $params)->getStatusCode());
        self::assertSame([], $this->data($this->plugins->removed(new Request('GET', '/x'))));
        self::assertSame([], $this->data($this->store()->availableUpdates(new Request('GET', '/x'))));
        self::assertNotNull($this->records->removal($this->plugin), 'nothing changed');
    }

    public function testAWorkspaceDoesNotSeeInstallRecords(): void
    {
        $this->installFromStore('1.0.0', ['acme:read']);

        TenantContext::reset();
        TenantContext::setTenantId(self::WORKSPACE);
        $listed = $this->mustBeListed();

        self::assertSame('unverified', $listed['trust']);
        self::assertArrayNotHasKey('install', $listed);
    }

    public function testNewerVersionsAreListedForTheOperator(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->catalogue = [['slug' => 'acme', 'name' => 'Acme', 'latest_version' => '1.2.0']];

        $updates = $this->data($this->store()->availableUpdates(new Request('GET', '/x')));

        self::assertSame([['plugin' => $this->plugin, 'installed_version' => '1.0.0', 'latest_version' => '1.2.0']], $updates);
    }

    /** A plugin of two steps whose first keeps its records unless the host says they go. */
    private function installKeepingRecords(string $first = ''): void
    {
        \Whity\register_service(\Whity\Sdk\PluginContext::class, new HostPluginContext());
        $table = $this->table();
        $this->installFromStore('1.0.0', [], down: <<<PHP
            {$first}
                    \$ctx = \\Whity\\app(\\Whity\\Sdk\\PluginContext::class)->for(new \\{$this->plugin}\\{$this->plugin}Plugin());
                    \$removing = method_exists(\$ctx, 'removingData') && \$ctx->removingData();
                    if (!\$removing && (int) \$pdo->query('SELECT COUNT(*) FROM {$table}')->fetchColumn() > 0) {
                        throw new \\RuntimeException('records would be lost');
                    }
                    \$pdo->exec('DROP TABLE {$table}');
            PHP, second: true);
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        self::assertSame(1, $this->tableRows());
    }

    /** @return array{purged: list<string>, failed: list<string>, reasons: array<string, string>, removed: array<string, mixed>} */
    private function purge(?\Psr\Log\LoggerInterface $log = null): array
    {
        return (new PurgeRemovedPluginsJob($this->pdo, fn (): PluginLoader => $this->loader, new AuditLogger($this->pdo), $log ?? new \Psr\Log\NullLogger()))
            ->purge($this->loader, gmdate('Y-m-d H:i:s', time() + 31 * 86400));
    }

    /** What a worker started later sees on disk. */
    private function freshLoader(): void
    {
        $this->loader = new PluginLoader($this->pluginDir, new Router(''));
        $this->loader->load();
        $this->plugins = new PluginsApiHandler($this->pluginDir, $this->loader, $this->pdo);
    }

    private function purgesLogged(): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE action = 'plugin.purged'");
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    private function instance(): PluginInterface
    {
        $class = $this->plugin . '\\' . $this->plugin . 'Plugin';
        $plugin = new $class();
        self::assertInstanceOf(PluginInterface::class, $plugin);

        return $plugin;
    }

    /** @return list<string> the plugin's steps still recorded */
    private function appliedSteps(): array
    {
        $prefix = 'plugin:' . $this->plugin . ':';
        $stmt = $this->pdo->prepare('SELECT migration_name FROM core_schema_migrations WHERE migration_name LIKE ? ORDER BY id');
        $stmt->execute([$prefix . '%']);

        /** @var list<string> $names */
        $names = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_map(static fn (string $name): string => substr($name, strlen($prefix)), $names);
    }

    /**
     * An update that waits for a yes, then a newer one whose files could not all
     * be written: the yes must never turn on half a package (WHIT-2116).
     */
    public function testAHalfWrittenUpdateNeverGoesLive(): void
    {
        $this->installFromStore('1.0.0', ['acme:read']);
        $this->update('2.0.0', ['acme:read', 'acme:delete']);

        $this->stageOneThatStopsPartway('3.0.0', ['acme:read', 'acme:delete', 'acme:export']);
        $response = $this->yesToTheUpdateShown();

        self::assertStringNotContainsString("'3.0.0'", $this->liveSource(), 'nobody said yes to 3.0.0');
        self::assertFileExists($this->pluginDir . '/' . $this->plugin . '/' . PluginLoader::DIR_DISABLED_SENTINEL, 'an update lands turned off');
        self::assertFileExists($this->pluginDir . '/' . $this->plugin . '/Migrations/Create' . $this->plugin . 'Items.php', 'all its files are there');
        self::assertSame(200, $response->getStatusCode(), 'the version that was waiting is still the one that was');
        self::assertStringContainsString("'2.0.0'", $this->liveSource());
    }

    public function testAYesToAnUpdateWhoseFilesAreGoneLeavesThePluginOn(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        $this->update('2.0.0', ['acme:delete']);
        $this->removeRecursive($this->pluginDir . '/' . PluginInstaller::PENDING_DIR);

        $response = $this->yesToTheUpdateShown();

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('active', $this->mustBeListed()['status'], 'nothing was replaced, so nothing is turned off');
        self::assertNull($this->mustBeListed()['install']['update_waiting'], 'the page offers it again instead of a yes that leads nowhere');
        self::assertSame('2.0.0', $this->data($this->store()->availableUpdates(new Request('GET', '/x')))[0]['latest_version']);
        self::assertSame('waiting_approval', $this->update('2.0.0', ['acme:delete'])['status']);
        self::assertSame(200, $this->yesToTheUpdateShown()->getStatusCode());
    }

    /** An update that waited where Whity put it before each had its own place (WHIT-2116). */
    public function testAnUpdateWaitingInTheOldPlaceIsOfferedAgain(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->update('2.0.0', ['acme:delete']);
        $waiting = $this->pluginDir . '/' . PluginInstaller::PENDING_DIR . '/';
        self::assertTrue(rename($waiting . $this->plugin . '@' . $this->install()['pending_sha256'], $waiting . $this->plugin));

        $response = $this->yesToTheUpdateShown();

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('update_gone', $response->getBody());
        self::assertNull($this->install()['pending_version']);
        self::assertDirectoryDoesNotExist($waiting . $this->plugin);
        self::assertSame('2.0.0', $this->data($this->store()->availableUpdates(new Request('GET', '/x')))[0]['latest_version']);
    }

    /** The old version was moved away and the new one can't be moved in: the old one is back, and on. */
    public function testASwapThatFailsHalfwayPutsTheOldVersionBackOn(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        // The new version is one file, and a folder that can't be replaced has its place.
        $this->catalogue = [['slug' => 'acme', 'name' => 'Acme', 'latest_version' => '2.0.0']];
        $this->package = str_replace("'1.0.0'", "'2.0.0'", $this->liveSource());
        $blocked = $this->pluginDir . '/' . $this->plugin . '.php.disabled';
        mkdir($blocked);
        file_put_contents($blocked . '/x.txt', 'x');

        $response = $this->store()->update(new Request('POST', '/x', [], '{}'), ['name' => $this->plugin]);

        self::assertSame(409, $response->getStatusCode(), $response->getBody());
        self::assertStringContainsString('could not be applied', $response->getBody());
        self::assertStringContainsString("'1.0.0'", $this->liveSource());
        self::assertFileDoesNotExist($this->pluginDir . '/' . $this->plugin . '/' . PluginLoader::DIR_DISABLED_SENTINEL);
        self::assertSame('active', $this->mustBeListed()['status']);
        self::assertSame('1.0.0', $this->install()['version']);
    }

    public function testARefusedOlderPackageLeavesTheWaitingUpdateAlone(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->update('2.0.0', ['acme:delete']);
        $this->catalogue = [['slug' => 'acme', 'name' => 'Acme', 'latest_version' => '3.0.0']];
        $this->package = $this->zip('0.9.0', []);
        self::assertSame(422, $this->store()->update(new Request('POST', '/x', [], '{}'), ['name' => $this->plugin])->getStatusCode());

        $response = $this->yesToTheUpdateShown();

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertStringContainsString("'2.0.0'", $this->liveSource());
    }

    public function testAPluginDeletedWithAnUpdateWaitingCanBeInstalledAgain(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        $this->update('2.0.0', ['acme:delete']);
        $this->plugins->uninstall(new Request('POST', '/x', [], '{}'), ['id' => $this->plugin]);
        $job = new PurgeRemovedPluginsJob($this->pdo, fn (): PluginLoader => $this->loader);
        self::assertSame([$this->plugin], $job->purge($this->loader, gmdate('Y-m-d H:i:s', time() + 31 * 86400))['purged']);

        $response = $this->installAs('1.0.0', allowUnsigned: true);

        self::assertSame(201, $response->getStatusCode(), $response->getBody());
    }

    public function testTwoUpdatesFetchedAtOnceDoNotGoBackwards(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->update('2.0.0', ['acme:delete']);
        // A newer one went in between this yes being read and applied.
        $this->pdo->prepare('UPDATE plugin_installs SET version = ? WHERE plugin_name = ?')->execute(['3.0.0', $this->plugin]);

        $response = $this->store()->approveUpdate(new Request('POST', '/x'), ['name' => $this->plugin]);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('3.0.0', $this->install()['version']);
        self::assertStringContainsString("'1.0.0'", $this->liveSource());
    }

    /**
     * Stage a package that stops partway: the mark that keeps it turned off can't be written.
     *
     * @param list<string> $permissions
     */
    private function stageOneThatStopsPartway(string $version, array $permissions): void
    {
        $this->catalogue = [['slug' => 'acme', 'name' => 'Acme', 'latest_version' => $version]];
        $this->package = $this->zip($version, $permissions, stops: true);
        $response = $this->store()->update(new Request('POST', '/x', [], '{}'), ['name' => $this->plugin]);
        self::assertGreaterThanOrEqual(400, $response->getStatusCode(), $response->getBody());
    }

    /** @param list<string> $permissions */
    private function installWithRole(array $permissions): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->pdo->prepare("INSERT INTO roles (name, description, tenant_id, plugin_key, created_at) VALUES ('acme-sync', '', NULL, ?, NOW())")->execute([$this->plugin]);
        $this->withRole = true;
        $this->boot();
        $this->installFromStore('1.0.0', $permissions);
        self::assertSame(200, $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin])->getStatusCode());
    }

    /** One start of the host, with a loader that keeps the plugins' roles. */
    private function boot(): void
    {
        $this->loader = new PluginLoader($this->pluginDir, new Router(''), roleSeeder: new PluginRoleSeeder($this->pdo));
        $this->loader->load();
        $this->plugins = new PluginsApiHandler($this->pluginDir, $this->loader, $this->pdo);
    }

    private function approveForEveryWorkspace(): void
    {
        $before = $this->approvals();
        $this->pdo->prepare(
            "INSERT INTO plugin_core_grants (tenant_id, plugin_key, role_id, permission, created_at)
             SELECT 0, ?, id, 'calendar:manage', NOW() FROM roles WHERE name = 'acme-sync'"
        )->execute([$this->plugin]);
        $this->pdo->prepare(
            "INSERT INTO role_permissions (role_id, permission_id, granted_by_plugin, created_at)
             SELECT r.id, p.id, ?, NOW() FROM roles r, permissions p WHERE r.name = 'acme-sync' AND p.name = 'calendar:manage'"
        )->execute([$this->plugin]);
        self::assertSame($before + 1, $this->approvals());
        self::assertContains('calendar:manage', $this->givenToTheRole());
    }

    /** @return list<string> */
    private function givenToTheRole(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT p.name FROM role_permissions rp
               JOIN permissions p ON p.id = rp.permission_id
               JOIN roles r ON r.id = rp.role_id
              WHERE r.name = 'acme-sync' AND rp.granted_by_plugin = ? ORDER BY p.name"
        );
        $stmt->execute([$this->plugin]);

        /** @var list<string> */
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function approveInTheWorkspace(): void
    {
        $this->pdo->prepare(
            "INSERT INTO plugin_core_grants (tenant_id, plugin_key, role_id, permission, created_at)
             SELECT 1, ?, id, 'calendar:write', NOW() FROM roles WHERE name = 'acme-sync'"
        )->execute([$this->plugin]);
        self::assertSame(1, $this->approvals());
    }

    /** @phpstan-impure */
    private function approvals(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM plugin_core_grants WHERE plugin_key = ?');
        $stmt->execute([$this->plugin]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * A class can't be loaded twice in one process, so a server that still holds the old
     * version must not turn it on under the new version's name (WHIT-2123).
     */
    public function testTheOldCodeIsNotTurnedOnUnderTheNewVersionsName(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]);
        $this->plugins->disable(new Request('POST', '/x'), ['name' => $this->plugin]);
        self::assertSame(200, $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin])->getStatusCode(), 'off and on is no new version');
        self::assertFalse($this->loader->holdsReplacedCode());

        // Another length: both versions are written within one second here.
        $this->update('1.10.0', []);

        self::assertTrue($this->loader->holdsReplacedCode(), 'the worker loop starts a fresh one');
        foreach ([$this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin]), $this->plugins->reEnable(new Request('POST', '/x'), ['id' => $this->plugin . '\\' . $this->plugin . 'Plugin'])] as $response) {
            self::assertSame(409, $response->getStatusCode(), $response->getBody());
            self::assertStringContainsString('plugin_new_version_loading', $response->getBody());
        }
        self::assertSame('disabled', $this->mustBeListed()['status']);
    }

    /** A process that never ran the plugin turns the new version on at once. */
    public function testAnUpdateOfAPluginThatWasNeverOnHereCanBeTurnedOn(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->update('1.1.0', []);

        self::assertSame(200, $this->plugins->enable(new Request('POST', '/x'), ['name' => $this->plugin])->getStatusCode());
        self::assertSame('1.1.0', $this->mustBeListed()['version']);
    }

    /** @param list<string> $permissions */
    private function installFromStore(string $version, array $permissions, bool $failingDown = false, ?string $down = null, bool $second = false): void
    {
        $this->catalogue = [['slug' => 'acme', 'name' => 'Acme', 'latest_version' => $version]];
        $this->package = $this->zip($version, $permissions, failingDown: $failingDown, down: $down, second: $second);

        $response = $this->store()->install(new Request('POST', '/x', [], (string) json_encode([
            'store_url' => self::STORE,
            'slug' => 'acme',
            'version' => $version,
        ])));
        self::assertSame(201, $response->getStatusCode(), $response->getBody());
    }

    /**
     * @param list<string> $permissions
     * @param array<string, mixed> $listing
     * @return array<string, mixed>
     */
    private function update(string $version, array $permissions, array $listing = []): array
    {
        $this->catalogue = [['slug' => 'acme', 'name' => 'Acme', 'latest_version' => $version] + $listing];
        $this->package = $this->zip($version, $permissions);

        $response = $this->store()->update(new Request('POST', '/x', [], '{}'), ['name' => $this->plugin]);
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return $this->data($response);
    }

    /**
     * The lifecycle tests above are about what happens once a package is in, so
     * they run with the operator's unsigned-package override on (WHIT-1308).
     */
    private function store(bool $allowUnsigned = true, ?PluginTrust $trust = null): InstallFromStoreApiHandler
    {
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $settings->setGlobal(SettingsRegistry::PLUGINS_STORE_ALLOWED_HOSTS, 'store.example.com');
        $settings->setGlobal(SettingsRegistry::PLUGINS_STORE_ALLOW_UNSIGNED, $allowUnsigned ? 'true' : 'false');

        return new InstallFromStoreApiHandler(
            $this->pluginDir,
            $settings,
            $this->loader,
            new AuditLogger($this->pdo),
            fn (string $url, array $headers): ?string => str_ends_with($url, '/attestation') ? $this->attestation : $this->package,
            fn (string $url): array => ['data' => $this->catalogue],
            $this->records,
            null,
            null,
            $trust,
            epoch: new PluginTopologyEpoch($this->pdo),
        );
    }

    private function installAs(string $version, bool $allowUnsigned, ?PluginTrust $trust = null, bool $keepPackage = false): Response
    {
        $this->catalogue = [['slug' => 'acme', 'name' => 'Acme', 'latest_version' => $version]];
        if (!$keepPackage) {
            $this->package = $this->zip($version, ['acme:read']);
        }

        return $this->store($allowUnsigned, $trust)->install(new Request('POST', '/x', [], (string) json_encode([
            'store_url' => self::STORE,
            'slug' => 'acme',
            'version' => $version,
        ])));
    }

    /**
     * A key of the test's own, with a fresh revocation list signed by it.
     *
     * @return array{0: PluginTrust, 1: \Closure(string, array<string, mixed>): string}
     */
    private function trust(): array
    {
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = base64_encode(sodium_crypto_sign_publickey($pair));
        $trust = new PluginTrust($this->pdo, new TrustedKeys([$public]));
        $sign = static function (string $format, array $body) use ($secret, $public): string {
            $payload = (string) json_encode(['format' => $format] + $body);

            return (string) json_encode([
                'key' => $public,
                'payload' => base64_encode($payload),
                'signature' => base64_encode(sodium_crypto_sign_detached($format . "\n" . $payload, $secret)),
            ]);
        };
        self::assertTrue($trust->applyRevocationList($sign(PluginTrust::REVOCATIONS, [
            'sequence' => 1,
            'issued_at' => time(),
            'expires_at' => time() + 7 * 86400,
            'revoked' => [],
        ]))['ok']);

        return [$trust, $sign];
    }

    /** @return list<string> */
    private function unsignedAudit(): array
    {
        $stmt = $this->pdo->prepare("SELECT action FROM audit_log WHERE action LIKE 'plugin.store_unsigned.%' ORDER BY id");
        $stmt->execute();

        /** @var list<string> */
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /** A yes from the page that showed 2.0.0, which asks for one permission more. */
    private function yesToTheUpdateShown(): Response
    {
        $shown = ['version' => '2.0.0', 'new_permissions' => ['acme:delete'], 'new_domains' => []];

        return $this->store()->approveUpdate(new Request('POST', '/x', [], (string) json_encode($shown)), ['name' => $this->plugin]);
    }

    /** @return array<string, mixed> */
    private function install(): array
    {
        $row = $this->records->install($this->plugin);
        self::assertNotNull($row);

        return $row;
    }

    /** @return array<string, mixed> */
    private function mustBeListed(): array
    {
        $plugin = $this->listed();
        self::assertNotNull($plugin);

        return $plugin;
    }

    /** @return array<string, mixed>|null */
    private function listed(): ?array
    {
        foreach ($this->data($this->plugins->list(new Request('GET', '/api/plugins'))) as $plugin) {
            if ($plugin['id'] === $this->plugin || $plugin['name'] === $this->plugin) {
                return $plugin;
            }
        }

        return null;
    }

    /** @return array<mixed> */
    private function data(Response $response): array
    {
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body, $response->getBody());
        self::assertArrayHasKey('data', $body, $response->getBody());

        return $body['data'];
    }

    private function liveSource(): string
    {
        return (string) file_get_contents($this->pluginDir . '/' . $this->plugin . '/' . $this->plugin . 'Plugin.php');
    }

    private function table(): string
    {
        return strtolower($this->plugin) . '_items';
    }

    private function tableExists(): bool
    {
        try {
            $this->pdo->query('SELECT 1 FROM ' . $this->table());

            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    private function tableRows(): int
    {
        $rows = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->table());
        $rows->execute();

        return (int) $rows->fetchColumn();
    }

    /** @param list<string> $permissions */
    private function zip(string $version, array $permissions, bool $failingDown = false, ?string $name = null, ?string $down = null, bool $second = false, bool $stops = false): string
    {
        $name ??= $this->plugin;
        $table = $this->table();
        $class = $name . 'Plugin';
        $migration = 'Create' . $name . 'Items';
        $permissionList = var_export($permissions, true);
        $roleInterface = $this->withRole ? ', \\Whity\\Sdk\\PluginRolesInterface' : '';
        $roleMethods = $this->withRole
            ? "public function getRoles(): array { return ['acme-sync' => []]; }\n"
                . "    public function getRolePermissions(): array { return ['acme-sync' => {$permissionList}]; }"
            : '';
        $secondClass = 'Note' . $name . 'Items';
        $steps = "\\{$name}\\Migrations\\{$migration}::class" . ($second ? ", \\{$name}\\Migrations\\{$secondClass}::class" : '');
        $down ??= $failingDown
            ? "throw new \\RuntimeException('no');"
            : "\$pdo->exec('DROP TABLE IF EXISTS {$table}');";

        $plugin = <<<PHP
<?php

declare(strict_types=1);

namespace {$name};

use Whity\\Sdk\\PluginDisplayNameInterface;
use Whity\\Sdk\\PluginInterface;

final class {$class} implements PluginInterface, PluginDisplayNameInterface, \\Whity\\Sdk\\Tenant\\PluginTablesInterface{$roleInterface}
{
    public function getOwnedTables(): array { return ['{$table}' => self::SCOPE_GLOBAL]; }
    {$roleMethods}
    public function getDisplayName(): array { return ['en' => 'Shop orders', 'ar' => 'طلبات المتجر']; }
    public function getName(): string { return '{$name}'; }
    public function getVersion(): string { return '{$version}'; }
    public function getRoutes(): array { return []; }
    public function getPermissions(): array { return {$permissionList}; }
    public function getHooks(): array { return []; }
    public function getMigrations(): array { return [{$steps}]; }
}
PHP;
        $migrationSource = <<<PHP
<?php

declare(strict_types=1);

namespace {$name}\\Migrations;

use Whity\\Sdk\\MigrationInterface;

final class {$migration} implements MigrationInterface
{
    public function up(\\PDO \$pdo): void
    {
        \$pdo->exec('CREATE TABLE IF NOT EXISTS {$table} (id INTEGER)');
        \$pdo->exec('INSERT INTO {$table} (id) VALUES (1)');
    }

    public function down(\\PDO \$pdo): void
    {
        {$down}
    }
}
PHP;

        $path = $this->workDir . '/' . uniqid('pkg_') . '.zip';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE));
        $zip->addFromString($name . '/' . $class . '.php', $plugin);
        $zip->addFromString($name . '/Migrations/' . $migration . '.php', $migrationSource);
        if ($second) {
            $zip->addFromString($name . '/Migrations/' . $secondClass . '.php', <<<PHP
<?php

declare(strict_types=1);

namespace {$name}\\Migrations;

use Whity\\Sdk\\MigrationInterface;

final class {$secondClass} implements MigrationInterface
{
    public function up(\\PDO \$pdo): void
    {
        \$pdo->exec('CREATE INDEX IF NOT EXISTS ix_{$table} ON {$table} (id)');
    }

    public function down(\\PDO \$pdo): void
    {
        \$pdo->exec('DROP INDEX IF EXISTS ix_{$table}');
    }
}
PHP);
        }
        if ($stops) {
            $zip->addFromString($name . '/' . PluginLoader::DIR_DISABLED_SENTINEL . '/x.txt', 'x');
        }
        $zip->close();

        return (string) file_get_contents($path);
    }

    private function removeRecursive(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            $this->removeRecursive($path . '/' . $entry);
        }
        @rmdir($path);
    }
}
