<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Tests\Support\MemoryStorage;
use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Entitlement\TenantEntitlementRepository;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Storage\StoredFiles;
use Whity\Storage\TenantRoutingStorageDriver;
use Whity\Storage\TenantStorageConfigRepository;
use Whity\Storage\TenantStorageResolver;
use Whity\Api\WorkspaceExportsApiHandler;
use Whity\Api\WorkspaceFromPath;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Document\Signing\SigningChallengeRepository;
use Whity\Core\Http\FrontendUrls;
use Whity\Core\Notification\CoreTransports;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Request;
use Whity\Core\Security\GatedApproval;
use Whity\Core\Security\IdentityCheck;
use Whity\Core\Tenant\Export\ExportPlugin;
use Whity\Core\Tenant\Export\ExportPlugins;
use Whity\Core\Tenant\Export\WorkspaceExportJob;
use Whity\Core\Tenant\Export\WorkspaceExportNotifier;
use Whity\Core\Tenant\Export\WorkspaceExports;
use Whity\Core\Tenant\Export\WorkspaceExportsSweepJob;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Sdk\Http\Response;
use Whity\Storage\LocalStorageDriver;
use ZipArchive;

/**
 * "Download everything" (WHIT-1367): asking, making, downloading, removing,
 * on the real schema.
 *
 * Sara and Nour own Northwind; Sara also works at Orbit, which Omar owns.
 * Lina is suspended at Northwind.
 */
final class WorkspaceExportsRealEngineTest extends TestCase
{
    public const GOOD_CODE = '246810';

    private PDO $pdo;
    private string $root;
    private TenantRoutingStorageDriver $storage;
    private MemoryStorage $bucket;
    private TenantStorageConfigRepository $configs;
    private EncryptedSecretStore $secrets;
    private WorkspaceExports $exports;
    private WorkspaceExportNotifier $notifier;
    private WorkspaceExportsApiHandler $api;
    private int $now;
    private int $northwind;
    private int $orbit;
    private int $sara;
    private int $nour;
    private int $omar;
    private int $lina;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        $this->now = time();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->root = sys_get_temp_dir() . '/exports-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        // As in the app: through the places a workspace's files can be in.
        $installation = new LocalStorageDriver($this->root . '/storage');
        $this->bucket = new MemoryStorage();
        $this->configs = new TenantStorageConfigRepository($this->pdo);
        $this->secrets = new EncryptedSecretStore(['v1' => 'storage_test_key_0123456789abcdef0123456789'], 'v1');
        $this->storage = new TenantRoutingStorageDriver($installation, new TenantStorageResolver(
            $installation,
            $this->configs,
            new EntitlementService(new TenantEntitlementRepository($this->pdo)),
            $this->secrets,
            connect: fn (): MemoryStorage => $this->bucket,
        ));
        $this->northwind = $this->tenant('Northwind');
        $this->orbit = $this->tenant('Orbit');
        $this->sara = $this->profile('Sara Haddad', 'sara@northwind.example');
        $this->nour = $this->profile('Nour Khalil', 'nour@northwind.example');
        $this->omar = $this->profile('Omar Nasser', 'omar@orbit.example');
        $this->lina = $this->profile('Lina Odeh', 'lina@example.test');
        $this->join($this->sara, $this->northwind, 'admin');
        $this->join($this->sara, $this->orbit, 'admin');
        $this->join($this->nour, $this->northwind, 'admin');
        $this->join($this->omar, $this->orbit, 'admin');
        $this->join($this->lina, $this->northwind, 'admin', 'suspended');
        $owners = new WorkspaceOwners($this->pdo);
        $owners->add($this->northwind, $this->sara, $this->sara);
        $owners->add($this->northwind, $this->nour, $this->sara);
        $owners->add($this->orbit, $this->omar, $this->omar);

        $this->exports = new WorkspaceExports($this->pdo, fn (): int => $this->now);
        $this->notifier = new WorkspaceExportNotifier(
            $this->pdo,
            new NotificationDispatcher(new NotificationRepository($this->pdo), CoreTransports::make(), new QueueService(new JobRepository($this->pdo))),
            new FrontendUrls(['FRONTEND_URL' => 'https://app.example.test']),
        );
        $identity = new class ($this->pdo) extends IdentityCheck {
            public function __construct(PDO $pdo)
            {
                parent::__construct($pdo, new SigningChallengeRepository($pdo));
            }

            /** @return array{method: string, email_hint: ?string} */
            public function start(int $tenantId, int $profileId, string $purpose, string $what): array
            {
                return ['method' => self::TOTP, 'email_hint' => null];
            }

            public function verify(int $tenantId, int $profileId, string $purpose, ?string $code): ?string
            {
                return $code === WorkspaceExportsRealEngineTest::GOOD_CODE ? self::TOTP : null;
            }
        };
        $this->api = new WorkspaceExportsApiHandler(
            $this->pdo,
            new WorkspaceFromPath($this->pdo),
            $this->exports,
            $this->storage,
            new QueueService(new JobRepository($this->pdo)),
            new GatedApproval($identity),
            new AuditLogger($this->pdo, new NullLogger()),
            $this->notifier,
        );
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testAnOwnerAsksForACopyAndDownloadsTheirWorkspaceOnly(): void
    {
        self::assertSame(['export' => null, 'next_allowed_at' => null], $this->state());
        // WHIT-2052: an entry from before, with login details in it.
        $this->pdo->prepare("INSERT INTO audit_log (tenant_id, action, metadata, created_at) VALUES (?, 'mcp.tools.call', ?, CURRENT_TIMESTAMP)")
            ->execute([$this->northwind, '{"tool":"example","args":{"credentials":"Old-Login","host":"mail.northwind.example"}}']);

        $asked = $this->api->request($this->as($this->sara, 'POST', ['code' => self::GOOD_CODE]), $this->in());
        self::assertSame(202, $asked->getStatusCode(), $asked->getBody());
        self::assertSame('waiting', $this->state()['export']['status']);
        self::assertSame('Sara Haddad', $this->state()['export']['requested_by']['name']);

        $job = $this->queued();
        self::assertSame($this->northwind, $job['tenant_id']);
        self::assertTrue($this->make($job)['complete'] ?? null);
        // The queue may hand a long job out twice; the second does nothing.
        self::assertSame(['skipped' => true], $this->make($job));

        $export = $this->state()['export'];
        self::assertSame('ready', $export['status']);
        self::assertGreaterThan(0, $export['record_count']);

        [$response, $zip] = $this->download($this->nour, $export['id']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame($export['byte_size'], strlen($zip));
        self::assertSame((string) strlen($zip), $response->getHeaders()['content-length']);
        self::assertStringContainsString('northwind-', $response->getHeaders()['content-disposition']);
        $all = $this->unpack($zip);
        self::assertStringContainsString('nour@northwind.example', $all);
        self::assertStringContainsString('mail.northwind.example', $all);
        self::assertStringNotContainsString('Old-Login', $all);
        self::assertStringNotContainsString('omar@orbit.example', $all);
        self::assertStringNotContainsString('Orbit', $all);

        // Asked for by Sara, taken by Nour: each hears of the other's, and nobody gets a link to the file.
        self::assertSame(['workspace.export.asked', 'workspace.export.ready'], $this->told($this->nour));
        self::assertSame(['workspace.export.ready', 'workspace.export.taken'], $this->told($this->sara));
        self::assertSame([], $this->told($this->omar));
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM notifications WHERE CAST(data AS TEXT) LIKE '%/file%' OR CAST(data AS TEXT) LIKE '%.zip%'"));

        // Once more is in the audit log, and no news.
        $this->download($this->nour, $export['id']);
        self::assertCount(2, $this->told($this->sara));
        self::assertSame(1, $this->audited(WorkspaceExportsApiHandler::AUDIT_REQUESTED));
        self::assertSame(2, $this->audited(WorkspaceExportsApiHandler::AUDIT_DOWNLOADED));
    }

    /** Issue 3473: the workspace's plan included its own storage for a while. */
    public function testACopyHoldsTheFilesOfEveryStorageTheWorkspaceUsed(): void
    {
        $file = fn (string $bytes): int => StoredFiles::remember($this->pdo, $this->northwind, StoredFiles::VISIT_FILE, StoredFiles::store($this->storage, $this->northwind, 'visits', '1', $bytes, 'text/plain', 'txt'), $bytes . '.txt', $this->sara);
        $file('kept-in-the-installation');
        $entitlements = new EntitlementService(new TenantEntitlementRepository($this->pdo));
        $entitlements->set($this->northwind, EntitlementRegistry::STORAGE_CUSTOM_BACKEND, 'true', null);
        $this->configs->upsert($this->northwind, [
            'endpoint' => 'https://s3.example.com', 'region' => 'us-east-1', 'bucket' => 'northwind',
            'access_key' => 'AKIAEXAMPLE', 'secret_encrypted' => $this->secrets->encrypt('super-secret'),
        ]);
        $file('kept-in-their-own');
        self::assertCount(1, $this->bucket->files);

        $id = $this->ready();
        $this->configs->retire($this->northwind);
        $all = $this->unpack($this->download($this->sara, $id)[1]);

        self::assertStringContainsString('kept-in-the-installation', $all);
        self::assertStringContainsString('kept-in-their-own', $all);
        self::assertStringNotContainsString('AKIAEXAMPLE', $all);
        self::assertStringNotContainsString('stored_file_places', $all);
    }

    public function testADownloadThatStoppedGoesOnWhereItStopped(): void
    {
        $id = $this->ready();
        [, $whole] = $this->download($this->sara, $id);
        [$response, $rest] = $this->download($this->sara, $id, ['Range' => 'bytes=100-']);

        self::assertSame(206, $response->getStatusCode());
        self::assertSame(substr($whole, 100), $rest);
        self::assertSame('bytes 100-' . (strlen($whole) - 1) . '/' . strlen($whole), $response->getHeaders()['content-range']);
    }

    /**
     * WHIT-2032: the database may end a query of a web request. While a file is
     * on its way nobody can be told, so sending it asks the database nothing,
     * and the length given beforehand makes a file that broke off show.
     */
    public function testSendingTheFileAsksTheDatabaseNothing(): void
    {
        $id = $this->ready();
        $response = $this->api->file($this->as($this->sara, 'GET'), $this->in() + ['id' => (string) $id]);
        self::assertInstanceOf(\Whity\Sdk\Http\StreamedResponse::class, $response);
        $silent = new class () extends \PDOStatement {
            /** @param array<array-key, mixed>|null $params */
            public function execute(?array $params = null): bool
            {
                throw new \LogicException('A query ran while the file was being sent.');
            }
        };
        $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [$silent::class]);

        self::assertSame($response->getHeaders()['content-length'], (string) strlen($this->sent($response)));
    }

    /** Add a file here only when its stream asks the database nothing, as the two do. */
    public function testOnlyTheseAnswersAreSentAfterTheRequestIsDone(): void
    {
        $src = dirname(__DIR__, 2) . '/src';
        $streams = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && preg_match('/new StreamedResponse\(|StreamedResponse::fromFile\(/', (string) file_get_contents($file->getPathname())) === 1) {
                $streams[] = $file->getFilename();
            }
        }
        sort($streams);

        // The audit log's file is written before the answer starts.
        self::assertSame(['AuditLogApiHandler.php', 'WorkspaceExportsApiHandler.php'], $streams);
    }

    public function testOnlyTheOwnersOfThatWorkspaceGetAnywhere(): void
    {
        $id = $this->ready();
        $calls = [
            'show' => fn (int $who, int $where): Response => $this->api->show($this->as($who, 'GET'), $this->in($where)),
            'check' => fn (int $who, int $where): Response => $this->api->identityCheck($this->as($who), $this->in($where)),
            'ask' => fn (int $who, int $where): Response => $this->api->request($this->as($who, 'POST', ['code' => self::GOOD_CODE]), $this->in($where)),
            'file' => fn (int $who, int $where): Response => $this->api->file($this->as($who, 'GET'), $this->in($where) + ['id' => (string) $id]),
        ];
        foreach ($calls as $name => $call) {
            self::assertSame(404, $call($this->omar, $this->northwind)->getStatusCode(), $name . ': not in it');
            self::assertSame(404, $call($this->lina, $this->northwind)->getStatusCode(), $name . ': suspended');
            self::assertSame(404, $call($this->omar, 999999)->getStatusCode(), $name . ': no such workspace');
            self::assertSame(403, $call($this->sara, $this->orbit)->getStatusCode(), $name . ': an admin, not an owner');
        }
        // A copy of one workspace can't be reached through another.
        self::assertSame(404, $calls['file']($this->omar, $this->orbit)->getStatusCode());

        // An owner who was suspended loses it too.
        $this->pdo->prepare("UPDATE memberships SET status = 'suspended' WHERE profile_id = ? AND tenant_id = ?")->execute([$this->nour, $this->northwind]);
        self::assertSame(404, $calls['file']($this->nour, $this->northwind)->getStatusCode());
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM workspace_exports'));
    }

    public function testAWrongCodeAsksForNothing(): void
    {
        $refused = $this->api->request($this->as($this->sara, 'POST', ['code' => '000000']), $this->in());

        self::assertSame(403, $refused->getStatusCode());
        self::assertNull($this->state()['export']);
        self::assertSame([], $this->told($this->nour));
    }

    public function testOneAtATimeAndOneADay(): void
    {
        $ask = fn (): Response => $this->api->request($this->as($this->sara, 'POST', ['code' => self::GOOD_CODE]), $this->in());
        self::assertSame(202, $ask()->getStatusCode());
        $this->assertRefused('export_running', $ask());
        $this->assertRefused('export_running', $this->api->identityCheck($this->as($this->nour), $this->in()));

        // One that failed doesn't count.
        $id = $this->state()['export']['id'];
        self::assertTrue($this->exports->fail($this->northwind, $id, WorkspaceExports::FAILURE_ERROR));
        self::assertSame(202, $ask()->getStatusCode());
        $this->make($this->queued());
        self::assertSame('ready', $this->state()['export']['status']);
        $this->assertRefused('export_too_soon', $ask());
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $this->now + 86400), $this->state()['next_allowed_at']);

        $this->now += 86401;
        self::assertNull($this->state()['next_allowed_at']);
        self::assertSame(202, $ask()->getStatusCode());
    }

    public function testACopyThatCannotBeMadeSaysSoAndLeavesNothing(): void
    {
        $id = $this->exports->request($this->northwind, $this->sara);
        $job = new WorkspaceExportJob(
            $this->pdo,
            fn (): TenantRoutingStorageDriver => $this->storage,
            static fn (int $tenantId): array => throw new \RuntimeException('no plugins today'),
            static fn (int $tenantId): string => 'en',
            $this->notifier,
            $this->root,
        );
        self::assertSame(['failed' => 'error'], $job->handle(['tenant_id' => $this->northwind, 'export_id' => $id]));

        self::assertSame('failed', $this->state()['export']['status']);
        self::assertSame(['workspace.export.failed'], $this->told($this->sara));
        self::assertSame([], $this->told($this->nour));
        self::assertSame([], $this->storedCopies());
    }

    public function testTheFileGoesAfterAWeekAndTheRecordStays(): void
    {
        $id = $this->ready();
        $sweep = new WorkspaceExportsSweepJob($this->exports, fn (): TenantRoutingStorageDriver => $this->storage, $this->notifier);
        self::assertSame(['removed' => 0, 'given_up' => 0], $sweep->handle([]));
        self::assertCount(1, $this->storedCopies());

        $this->now += WorkspaceExports::KEPT_DAYS * 86400 + 60;
        // Gone for the owner at once, whenever the sweep comes by.
        self::assertSame('expired', $this->state()['export']['status']);
        self::assertSame(404, $this->download($this->sara, $id)[0]->getStatusCode());
        self::assertSame(['removed' => 1, 'given_up' => 0], $sweep->handle([]));
        self::assertSame([], $this->storedCopies());
        self::assertSame('expired', $this->state()['export']['status']);
    }

    public function testACopyWhoseWorkerIsGoneIsGivenUp(): void
    {
        $id = $this->exports->request($this->northwind, $this->sara);
        self::assertTrue($this->exports->start($this->northwind, $id));
        $sweep = new WorkspaceExportsSweepJob($this->exports, fn (): TenantRoutingStorageDriver => $this->storage, $this->notifier);
        $this->now += 3600;
        self::assertSame(['removed' => 0, 'given_up' => 0], $sweep->handle([]));

        $this->now += 3 * 3600;
        self::assertSame(['removed' => 0, 'given_up' => 1], $sweep->handle([]));
        self::assertSame('stopped', $this->state()['export']['failure']);
        self::assertSame(['workspace.export.failed'], $this->told($this->sara));
    }

    public function testWhatAStoppedWorkerStoredIsRemoved(): void
    {
        $id = $this->exports->request($this->northwind, $this->sara);
        self::assertTrue($this->exports->start($this->northwind, $id));
        $key = "tenants/{$this->northwind}/exports/half.zip";
        self::assertTrue($this->exports->storingAt($this->northwind, $id, $key));
        $this->storage->put($key, 'half a copy');
        self::assertCount(1, $this->storedCopies());

        $this->now += 4 * 3600;
        $sweep = new WorkspaceExportsSweepJob($this->exports, fn (): TenantRoutingStorageDriver => $this->storage, $this->notifier);
        self::assertSame(['removed' => 0, 'given_up' => 1], $sweep->handle([]));
        self::assertSame([], $this->storedCopies());
        self::assertSame([], $this->exports->leftBehind(), 'and it is not looked for again');
    }

    public function testATableNobodyLoadedOwnsIsNamed(): void
    {
        $this->pdo->exec('CREATE TABLE old_shop_orders (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL)');
        $this->pdo->prepare('INSERT INTO old_shop_orders (id, tenant_id) VALUES (1, ?)')->execute([$this->northwind]);

        $names = static fn (array $plugins): array => array_map(static fn (ExportPlugin $p): string => $p->name, $plugins);
        self::assertSame(['old_shop_orders'], $names((new ExportPlugins($this->pdo))->of($this->northwind, [])));
        self::assertSame([], $names((new ExportPlugins($this->pdo))->of($this->orbit, [])));
    }

    /** A copy of Northwind that is there. */
    private function ready(): int
    {
        $id = $this->exports->request($this->northwind, $this->sara);
        self::assertTrue($this->make(['tenant_id' => $this->northwind, 'export_id' => $id])['complete'] ?? null);

        return $id;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function make(array $payload): array
    {
        return (new WorkspaceExportJob(
            $this->pdo,
            fn (): TenantRoutingStorageDriver => $this->storage,
            fn (int $tenantId): array => (new ExportPlugins($this->pdo))->of($tenantId, []),
            static fn (int $tenantId): string => 'en',
            $this->notifier,
            $this->root,
        ))->handle($payload);
    }

    /** @return array<string, mixed> what the newest export job was given */
    private function queued(): array
    {
        $payload = json_decode((string) $this->value('SELECT payload FROM jobs WHERE name = ? ORDER BY id DESC LIMIT 1', WorkspaceExportJob::NAME), true);
        self::assertIsArray($payload);

        return $payload;
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: Response, 1: string}
     */
    private function download(int $profileId, int $exportId, array $headers = []): array
    {
        $response = $this->api->file($this->as($profileId, 'GET', [], $headers), $this->in() + ['id' => (string) $exportId]);

        return [$response, $response instanceof \Whity\Sdk\Http\StreamedResponse ? $this->sent($response) : ''];
    }

    private function sent(\Whity\Sdk\Http\StreamedResponse $response): string
    {
        $body = '';
        ob_start(static function (string $piece) use (&$body): string {
            $body .= $piece;

            return '';
        });
        try {
            (function (): void {
                ($this->streamer)();
            })->call($response);
        } finally {
            ob_end_clean();
        }

        return $body;
    }

    private function unpack(string $zip): string
    {
        file_put_contents($this->root . '/copy.zip', $zip);
        $archive = new ZipArchive();
        self::assertTrue($archive->open($this->root . '/copy.zip'));
        $all = '';
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $all .= $archive->getNameIndex($i) . "\n" . $archive->getFromIndex($i) . "\n";
        }
        $archive->close();

        return $all;
    }

    /** @return list<string> */
    private function storedCopies(): array
    {
        return glob($this->root . '/storage/tenants/*/exports/*') ?: [];
    }

    /** @return list<string> the kinds of notices a person has, oldest first */
    private function told(int $profileId): array
    {
        $stmt = $this->pdo->prepare('SELECT type FROM notifications WHERE recipient_profile_id = ? ORDER BY id');
        $stmt->execute([$profileId]);

        return array_values($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function audited(string $action): int
    {
        return (int) $this->value('SELECT COUNT(*) FROM audit_log WHERE action = ? AND tenant_id = ?', $action, $this->northwind);
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $response = $this->api->show($this->as($this->sara, 'GET'), $this->in());
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'];
    }

    private function assertRefused(string $code, Response $response): void
    {
        self::assertSame(409, $response->getStatusCode(), $response->getBody());
        self::assertSame($code, json_decode($response->getBody(), true)['details']['code'] ?? null);
    }

    /** @return array<string, string> */
    private function in(?int $tenantId = null): array
    {
        return [WorkspaceFromPath::PARAM => (string) ($tenantId ?? $this->northwind)];
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function as(int $profileId, string $method = 'POST', array $body = [], array $headers = []): Request
    {
        $request = new Request($method, '/api/v1/me/workspaces', $headers + ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }

    private function value(string $sql, mixed ...$params): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($params));

        return $stmt->fetchColumn();
    }

    private function tenant(string $name): int
    {
        return $this->insert('INSERT INTO tenants (name, slug) VALUES (?, ?)', [$name, strtolower($name)]);
    }

    private function join(int $profileId, int $tenantId, string $role, string $status = 'active'): void
    {
        $roleId = (int) $this->value('SELECT id FROM roles WHERE tenant_id IS NULL AND name = ?', $role);
        $this->pdo->prepare(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, is_primary, status, kind, created_at)
             VALUES (?, ?, ?, NULL, true, ?, 'member', NOW())"
        )->execute([$profileId, $tenantId, $roleId, $status]);
        RoleChecker::clearCache();
    }

    private function profile(string $name, string $email): int
    {
        $id = $this->insert(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_secret,
                 two_factor_backup_codes_version, token_epoch, status, created_at, updated_at)
             VALUES (?, '', false, NULL, 0, 0, 'active', NOW(), NOW())",
            [$name]
        );
        $this->pdo->prepare('INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, true, true, NOW())')
            ->execute([$id, $email]);

        return $id;
    }

    /** @param list<mixed> $params */
    private function insert(string $sql, array $params): int
    {
        $stmt = $this->pdo->prepare($sql . ' RETURNING id');
        $stmt->execute($params);
        $id = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $id;
    }
}
