<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\InstallFromStoreApiHandler;
use Whity\Api\PluginsApiHandler;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Exception\PluginAlreadyInstalled;
use Whity\Core\Plugin\PluginRecords;
use Whity\Core\Plugin\PluginStoredData;
use Whity\Core\Plugin\Trust\PluginTrust;
use Whity\Core\Plugin\Trust\TrustedKeys;
use Whity\Core\PluginInstaller;
use Whity\Core\PluginLoader;
use Whity\Core\PluginRoleSeeder;
use Whity\Core\Queue\Jobs\PurgeRemovedPluginsJob;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Router;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Storage\LocalStorageDriver;
use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageException;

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
        self::assertSame('updated', $this->data($this->store()->approveUpdate(new Request('POST', '/x'), ['name' => $this->plugin]))['status']);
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

        $job = new PurgeRemovedPluginsJob($this->pdo, fn (): PluginLoader => $this->loader);

        self::assertSame([], $job->purge($this->loader, gmdate('Y-m-d H:i:s', time() + 29 * 86400))['purged']);
        self::assertSame(1, $this->tableRows(), 'kept inside the 30 days');

        $result = $job->purge($this->loader, gmdate('Y-m-d H:i:s', time() + 31 * 86400));

        self::assertSame([$this->plugin], $result['purged']);
        self::assertFalse($this->tableExists(), "the plugin's down() ran");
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

        $approved = $this->data($this->store()->approveUpdate(new Request('POST', '/x'), ['name' => $this->plugin]));

        self::assertSame('updated', $approved['status']);
        self::assertStringContainsString("'2.0.0'", $this->liveSource());
        self::assertSame(['acme:read', 'acme:delete'], PluginRecords::decodeList($this->install()['permissions']));
        self::assertNull($this->install()['pending_version']);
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

    /**
     * An update that waits for a yes, then a newer one whose files could not all
     * be written: the yes must never turn on half a package (WHIT-2116).
     */
    public function testAHalfWrittenUpdateNeverGoesLive(): void
    {
        $this->installFromStore('1.0.0', ['acme:read']);
        $this->update('2.0.0', ['acme:read', 'acme:delete']);

        $this->stageOneThatStopsPartway('3.0.0', ['acme:read', 'acme:delete', 'acme:export']);
        $response = $this->store()->approveUpdate(new Request('POST', '/x'), ['name' => $this->plugin]);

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

        $response = $this->store()->approveUpdate(new Request('POST', '/x'), ['name' => $this->plugin]);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('active', $this->mustBeListed()['status'], 'nothing was replaced, so nothing is turned off');
        self::assertNull($this->mustBeListed()['install']['update_waiting'], 'the page offers it again instead of a yes that leads nowhere');
        self::assertSame('2.0.0', $this->data($this->store()->availableUpdates(new Request('GET', '/x')))[0]['latest_version']);
        self::assertSame('waiting_approval', $this->update('2.0.0', ['acme:delete'])['status']);
        self::assertSame(200, $this->store()->approveUpdate(new Request('POST', '/x'), ['name' => $this->plugin])->getStatusCode());
    }

    /** An update that waited where Whity put it before each had its own place (WHIT-2116). */
    public function testAnUpdateWaitingInTheOldPlaceIsOfferedAgain(): void
    {
        $this->installFromStore('1.0.0', []);
        $this->update('2.0.0', ['acme:delete']);
        $waiting = $this->pluginDir . '/' . PluginInstaller::PENDING_DIR . '/';
        self::assertTrue(rename($waiting . $this->plugin . '@' . $this->install()['pending_sha256'], $waiting . $this->plugin));

        $response = $this->store()->approveUpdate(new Request('POST', '/x'), ['name' => $this->plugin]);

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

        $response = $this->store()->approveUpdate(new Request('POST', '/x'), ['name' => $this->plugin]);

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

    /** @param list<string> $permissions */
    private function installFromStore(string $version, array $permissions, bool $failingDown = false): void
    {
        $this->catalogue = [['slug' => 'acme', 'name' => 'Acme', 'latest_version' => $version]];
        $this->package = $this->zip($version, $permissions, failingDown: $failingDown);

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
    private function zip(string $version, array $permissions, bool $failingDown = false, ?string $name = null, bool $stops = false): string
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
        $down = $failingDown
            ? "throw new \\RuntimeException('no');"
            : "\$pdo->exec('DROP TABLE IF EXISTS {$table}');";

        $plugin = <<<PHP
<?php

declare(strict_types=1);

namespace {$name};

use Whity\\Sdk\\PluginInterface;

final class {$class} implements PluginInterface{$roleInterface}
{
    {$roleMethods}
    public function getName(): string { return '{$name}'; }
    public function getVersion(): string { return '{$version}'; }
    public function getRoutes(): array { return []; }
    public function getPermissions(): array { return {$permissionList}; }
    public function getHooks(): array { return []; }
    public function getMigrations(): array { return [\\{$name}\\Migrations\\{$migration}::class]; }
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
