<?php

declare(strict_types=1);

namespace Tests\Integration;

use Database\Migrations\KeepWhereFilesAre;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\MemoryStorage;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Entitlement\TenantEntitlementRepository;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Storage\StoredFiles;
use Whity\Database\Database;
use Whity\Storage\S3\S3Config;
use Whity\Storage\StorageException;
use Whity\Storage\TenantRoutingStorageDriver;
use Whity\Storage\TenantStorageConfigRepository;
use Whity\Storage\TenantStorageResolver;

/**
 * A workspace's files after its storage changed (issue 3473): each opens from
 * where it was written, an older one is looked for, and nobody else's is found.
 */
final class WorkspaceStorageDriverRealEngineTest extends TestCase
{
    private PDO $pdo;
    private MemoryStorage $installation;
    private EncryptedSecretStore $secrets;
    private EntitlementService $entitlements;
    private TenantStorageConfigRepository $configs;
    private TenantRoutingStorageDriver $files;

    /** @var array<string, MemoryStorage> */
    private array $buckets = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 't1', 't1'), (2, 't2', 't2')");
        $this->installation = new MemoryStorage();
        $this->secrets = new EncryptedSecretStore(['v1' => 'storage_test_key_0123456789abcdef0123456789'], 'v1');
        $this->entitlements = new EntitlementService(new TenantEntitlementRepository($this->pdo));
        $this->configs = new TenantStorageConfigRepository($this->pdo);
        $this->files = $this->worker();
        foreach ([1, 2] as $tenant) {
            $this->entitlements->set($tenant, EntitlementRegistry::STORAGE_CUSTOM_BACKEND, 'true', null);
        }
    }

    public function testFilesOpenAfterTheStorageChangedTwice(): void
    {
        $this->files->put('tenants/1/documents/a.pdf', 'A');
        $this->use('first');
        $this->files->put('tenants/1/documents/b.pdf', 'B');
        $this->use('second');
        $this->files->put('tenants/1/documents/c.pdf', 'C');

        self::assertSame(['tenants/1/documents/a.pdf' => 'A'], $this->installation->files);
        self::assertSame(['tenants/1/documents/b.pdf' => 'B'], $this->buckets['first']->files);
        self::assertSame(['tenants/1/documents/c.pdf' => 'C'], $this->buckets['second']->files);
        foreach (['a' => 'A', 'b' => 'B', 'c' => 'C'] as $name => $contents) {
            $this->assertOpens("tenants/1/documents/{$name}.pdf", $contents);
        }
        self::assertSame(
            ['tenants/1/documents/a.pdf', 'tenants/1/documents/b.pdf', 'tenants/1/documents/c.pdf'],
            $this->files->list('tenants/1/documents/'),
        );
        // Straight from where it is: the storage in use now isn't asked about it.
        $asked = $this->buckets['second']->asked;
        $this->files->get('tenants/1/documents/b.pdf');
        self::assertSame($asked, $this->buckets['second']->asked);
    }

    /** What an installation has right after the update: files, and nothing written down about them. */
    public function testOlderFilesAreFoundAndWhereIsWrittenDown(): void
    {
        $this->use('first');
        $this->buckets['first']->files['tenants/1/x/new.txt'] = 'IN FIRST';
        $this->installation->files['tenants/1/x/old.txt'] = 'IN INSTALLATION';
        // In both: the storage in use now has the later one.
        $this->buckets['first']->files['tenants/1/x/both.txt'] = 'LATER';
        $this->installation->files['tenants/1/x/both.txt'] = 'EARLIER';

        self::assertSame([], $this->places(1));
        $this->assertOpens('tenants/1/x/new.txt', 'IN FIRST');
        $this->assertOpens('tenants/1/x/old.txt', 'IN INSTALLATION');
        $this->assertOpens('tenants/1/x/both.txt', 'LATER');
        self::assertSame(['tenants/1/x/both.txt', 'tenants/1/x/new.txt', 'tenants/1/x/old.txt'], array_keys($this->places(1)));
        self::assertSame(0, $this->places(1)['tenants/1/x/old.txt']);
        self::assertFalse($this->files->exists('tenants/1/x/none.txt'));
    }

    /** One storage and no settings of its own: nothing is looked up, and nothing is asked twice. */
    public function testAWorkspaceThatNeverHadItsOwnStorageWorksAsBefore(): void
    {
        $this->installation->files['tenants/1/x/old.txt'] = 'OLD';

        self::assertSame('OLD', $this->files->get('tenants/1/x/old.txt'));
        self::assertSame(1, $this->installation->asked);
        self::assertSame([], $this->places(1));
        $this->expectExceptionMessage('Key not found: tenants/1/x/none.txt');
        $this->files->get('tenants/1/x/none.txt');
    }

    public function testFilesInItsOwnStorageOpenAfterThePlanNoLongerIncludesIt(): void
    {
        $this->use('first');
        $this->files->put('tenants/1/x/a.txt', 'A');
        $this->entitlements->set(1, EntitlementRegistry::STORAGE_CUSTOM_BACKEND, 'false', null);
        $this->files->put('tenants/1/x/b.txt', 'B');

        self::assertSame(['tenants/1/x/b.txt' => 'B'], $this->installation->files);
        $this->assertOpens('tenants/1/x/a.txt', 'A');
    }

    public function testEveryWorkerUsesTheNewSettingsAtOnce(): void
    {
        $other = $this->worker();
        $other->put('tenants/1/x/a.txt', 'A');
        $this->use('first');
        $other->put('tenants/1/x/b.txt', 'B');
        self::assertSame(['tenants/1/x/b.txt' => 'B'], $this->buckets['first']->files);
        $this->configs->retire(1);
        $other->put('tenants/1/x/c.txt', 'C');
        self::assertSame(['tenants/1/x/a.txt', 'tenants/1/x/c.txt'], array_keys($this->installation->files));
    }

    public function testARemovedStorageIsNoLongerAsked(): void
    {
        $this->use('first');
        $this->files->put('tenants/1/x/a.txt', 'A');
        $id = $this->places(1)['tenants/1/x/a.txt'];
        self::assertSame(0, $this->configs->remove(1, $id), 'not while it is in use');
        $this->configs->retire(1);
        self::assertSame(0, $this->configs->remove(2, $id), "another workspace's");
        self::assertSame(1, $this->configs->remove(1, $id));

        $asked = $this->buckets['first']->asked;
        self::assertFalse($this->files->exists('tenants/1/x/a.txt'));
        self::assertSame($asked, $this->buckets['first']->asked);
        self::assertSame([], $this->places(1));
        self::assertSame(['tenants/1/x/a.txt' => 'A'], $this->buckets['first']->files);
    }

    /** The place is written down by workspace, and a workspace only ever looks in its own. */
    public function testTwoWorkspacesWithTheSamePathKeepTheirOwnFiles(): void
    {
        $this->use('shared', 1);
        $this->use('shared', 2);
        $this->files->put('tenants/1/x/same.txt', 'ONE');
        $this->files->put('tenants/2/x/same.txt', 'TWO');
        $this->use('elsewhere', 2);
        $this->files->put('tenants/2/x/same.txt', 'TWO AGAIN');

        $this->assertOpens('tenants/1/x/same.txt', 'ONE');
        $this->assertOpens('tenants/2/x/same.txt', 'TWO AGAIN');
        $this->files->delete('tenants/1/x/same.txt');
        self::assertFalse($this->files->exists('tenants/1/x/same.txt'));
        $this->assertOpens('tenants/2/x/same.txt', 'TWO AGAIN');
        self::assertCount(1, $this->places(2));
        self::assertSame([], $this->places(1));
    }

    public function testAnEarlierStorageThatDoesNotAnswerDoesNotStopNewFilesAndIsNotTakenForEmpty(): void
    {
        $this->use('first');
        $this->files->put('tenants/1/x/a.txt', 'A');
        $this->use('second');
        $this->buckets['first']->down = true;

        $stored = StoredFiles::store($this->files, 1, 'form-uploads', '7', 'NEW', 'text/plain', 'txt');
        $this->assertOpens($stored['storage_key'], 'NEW');
        $this->files->delete($stored['storage_key']);

        foreach (['a.txt', 'nobody-knows.txt'] as $name) {
            foreach (['get', 'exists', 'delete'] as $do) {
                $answer = 'none';
                try {
                    $this->files->{$do}('tenants/1/x/' . $name);
                } catch (StorageException $e) {
                    $answer = $e->getMessage();
                }
                self::assertSame('This storage does not answer', $answer, "{$do} {$name}");
            }
        }
        $this->buckets['first']->down = false;
        $this->assertOpens('tenants/1/x/a.txt', 'A');
    }

    /** An older copy in an earlier storage never comes back after the file was written anew or deleted. */
    public function testADeletedFileStaysDeleted(): void
    {
        $this->files->put('tenants/1/x/a.txt', 'OLD');
        $this->use('first');
        $this->files->put('tenants/1/x/a.txt', 'NEW');
        $this->assertOpens('tenants/1/x/a.txt', 'NEW');

        $this->files->delete('tenants/1/x/a.txt');
        self::assertFalse($this->files->exists('tenants/1/x/a.txt'));
        self::assertSame([], $this->installation->files);
    }

    /** They copied their files to the new bucket themselves, and emptied the old one. */
    public function testAFileTheWorkspaceMovedItselfIsFound(): void
    {
        $this->use('first');
        $this->files->put('tenants/1/x/a.txt', 'A');
        $this->use('second');
        $this->buckets['second']->files = $this->buckets['first']->files;
        $this->buckets['first']->files = [];

        $this->assertOpens('tenants/1/x/a.txt', 'A');
        $asked = $this->buckets['first']->asked;
        $this->files->get('tenants/1/x/a.txt');
        self::assertSame($asked, $this->buckets['first']->asked, 'the new place is written down');
    }

    public function testCopyAndMoveBringAFileToTheStorageInUse(): void
    {
        $this->files->put('tenants/1/x/a.txt', 'A');
        $this->use('first');
        $this->files->copy('tenants/1/x/a.txt', 'tenants/1/x/b.txt');
        $this->files->move('tenants/1/x/a.txt', 'tenants/1/x/c.txt');

        self::assertSame(['tenants/1/x/b.txt' => 'A', 'tenants/1/x/c.txt' => 'A'], $this->buckets['first']->files);
        self::assertSame([], $this->installation->files);
        self::assertSame(['tenants/1/x/b.txt', 'tenants/1/x/c.txt'], array_keys($this->places(1)));
    }

    /** An export reads inside a transaction that may not write: the file opens, and nothing is written down. */
    public function testNothingIsWrittenDownWhileATransactionIsOpen(): void
    {
        $this->installation->files['tenants/1/x/old.txt'] = 'OLD';
        $this->use('first');
        $this->pdo->beginTransaction();
        self::assertSame('OLD', $this->files->get('tenants/1/x/old.txt'));
        $this->pdo->rollBack();
        self::assertSame([], $this->places(1));
    }

    /**
     * An installation from before, with a workspace that has its own storage:
     * the update keeps its settings and touches no file, and every file opens.
     */
    public function testAnUpdateKeepsTheStorageInUseAndEveryFileOpens(): void
    {
        require_once dirname(__DIR__, 2) . '/database/migrations/531_keep_where_files_are.php';
        $database = Database::withFactory(fn (): PDO => $this->pdo);
        $this->use('first');
        KeepWhereFilesAre::down($database);
        $columns = 'id, tenant_id, driver, endpoint, region, bucket, access_key, secret_encrypted, path_style, public_base_url, created_at, updated_at';
        $row = function () use ($columns): mixed {
            $rows = $this->pdo->prepare("SELECT {$columns} FROM tenant_storage_config");
            $rows->execute();

            return $rows->fetch(PDO::FETCH_ASSOC);
        };
        $before = $row();
        $this->buckets['first']->files = ['tenants/1/x/own.txt' => 'OWN'];
        $this->installation->files = ['tenants/1/x/shared.txt' => 'SHARED', 'tenants/2/x/other.txt' => 'OTHER'];

        KeepWhereFilesAre::up($database);
        KeepWhereFilesAre::up($database);

        self::assertIsArray($before);
        self::assertSame($before, $row());
        self::assertSame([0, 0], [$this->installation->asked, $this->buckets['first']->asked]);
        self::assertSame([], $this->places(1));
        $this->assertOpens('tenants/1/x/own.txt', 'OWN');
        $this->assertOpens('tenants/1/x/shared.txt', 'SHARED');
        $this->assertOpens('tenants/2/x/other.txt', 'OTHER');
        $this->use('second');
        $this->assertOpens('tenants/1/x/own.txt', 'OWN');
    }

    private function assertOpens(string $key, string $contents): void
    {
        self::assertTrue($this->files->exists($key), $key);
        self::assertSame($contents, $this->files->get($key));
        self::assertSame(substr($contents, 1), $this->files->readRange($key, 1, 100));
        self::assertSame($contents, stream_get_contents($this->files->getStream($key)));
        self::assertSame(strlen($contents), $this->files->size($key));
        self::assertSame('memory:' . $key, $this->files->temporaryUrl($key));
    }

    private function worker(): TenantRoutingStorageDriver
    {
        return new TenantRoutingStorageDriver($this->installation, new TenantStorageResolver(
            $this->installation,
            $this->configs,
            $this->entitlements,
            $this->secrets,
            connect: fn (S3Config $s3): MemoryStorage => $this->buckets[$s3->bucket] ??= new MemoryStorage(),
        ));
    }

    private function use(string $bucket, int $tenant = 1): void
    {
        $this->buckets[$bucket] ??= new MemoryStorage();
        $this->configs->upsert($tenant, [
            'endpoint' => 'https://s3.example.com', 'region' => 'us-east-1', 'bucket' => $bucket,
            'access_key' => 'AKIAEXAMPLE', 'secret_encrypted' => $this->secrets->encrypt('super-secret'),
        ]);
    }

    /** @return array<string, int> */
    private function places(int $tenant): array
    {
        $places = $this->configs->places()->all($tenant);
        ksort($places);

        return $places;
    }
}
