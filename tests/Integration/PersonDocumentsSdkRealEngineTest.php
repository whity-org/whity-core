<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Core\Document\DocumentArtifactRepository;
use Whity\Core\Document\DocumentArtifactStore;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\DocumentVisibilityPolicy;
use Whity\Core\Document\PersonDocuments;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Plugin\HostDocumentFiles;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\ResourceRoleAssignmentRepository;
use Whity\Core\RBAC\ResourceTypeRegistry;
use Whity\Sdk\Documents\DocumentFiles;
use Whity\Sdk\Documents\ReadableDocument;
use Whity\Storage\LocalStorageDriver;

/** SDK 1.285 against the real schema: a plugin reads what the named person may see, and nothing else. */
final class PersonDocumentsSdkRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AWSS = 12;
    private const EMAD = 15;

    private PDO $pdo;
    private DocumentArtifactStore $store;
    private PersonDocuments $documents;
    private string $folder;
    /** @var array<string, list<string>> permissions by "workspace:person" */
    private array $may = [
        '1:11' => [CorePermissions::DOCUMENTS_READ],
        '1:12' => [CorePermissions::DOCUMENTS_READ],
        '2:15' => [CorePermissions::DOCUMENTS_READ, CorePermissions::DOCUMENTS_READ_ALL],
    ];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe')");
        foreach ([self::AMRO => 'Amro Saleh', self::AWSS => 'Awss Haddad', self::EMAD => 'Emad Nasser'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
        }
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('getEffectivePermissionsForProfile')->willReturnCallback(fn (int $person, int $tenant): array => $this->may["{$tenant}:{$person}"] ?? []);
        $this->folder = sys_get_temp_dir() . '/person-documents-' . bin2hex(random_bytes(4));
        $this->store = new DocumentArtifactStore(new LocalStorageDriver($this->folder));
        $this->documents = new PersonDocuments(
            new DocumentRepository($this->pdo),
            new DocumentArtifactRepository($this->pdo),
            $this->store,
            new DocumentVisibilityPolicy(new RouteRecipientRepository($this->pdo), new ResourceRoleAssignmentRepository($this->pdo, new ResourceTypeRegistry())),
            $roles,
        );
    }

    protected function tearDown(): void
    {
        if (is_dir($this->folder)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->folder);
        }
    }

    private function files(?int $workspace = 1): DocumentFiles
    {
        return new HostDocumentFiles($this->documents, static fn (): ?int => $workspace);
    }

    private function raise(int $tenantId, int $by, string $title): int
    {
        $this->pdo->prepare("INSERT INTO documents (tenant_id, template_name, title, created_by, created_at) VALUES (?, 'Quote', ?, ?, '2026-12-20 09:30:00')")->execute([$tenantId, $title, $by]);

        return (int) $this->pdo->query('SELECT MAX(id) FROM documents')->fetchColumn();
    }

    private function printed(int $tenantId, int $documentId, string $bytes): void
    {
        $stored = $this->store->put($tenantId, $documentId, $bytes, 'application/pdf');
        (new DocumentArtifactRepository($this->pdo))->create($tenantId, [
            'document_id' => $documentId,
            'storage_key' => $stored->storageKey,
            'content_type' => $stored->contentType,
            'byte_size' => $stored->byteSize,
            'checksum_sha256' => $stored->checksumSha256,
        ]);
    }

    /** @param list<ReadableDocument> $documents @return list<string> */
    private static function titles(array $documents): array
    {
        return array_map(static fn (ReadableDocument $d): string => $d->title, $documents);
    }

    public function testAPersonsOwnDocumentsAndTheCurrentPdf(): void
    {
        $quote = $this->raise(1, self::AMRO, 'Quote for the bakery');
        $draft = $this->raise(1, self::AMRO, 'Letter');
        $this->printed(1, $quote, '%PDF first');
        $first = $this->files()->find(self::AMRO, $quote);
        $this->printed(1, $quote, '%PDF corrected');

        $now = $this->files()->find(self::AMRO, $quote);
        self::assertNotNull($first);
        self::assertNotNull($now);
        self::assertSame(['Quote for the bakery', '2026-12-20T09:30:00+00:00', false, 14], [$now->title, $now->createdAt->format(DATE_ATOM), $now->withdrawn, $now->bytes]);
        self::assertSame(hash('sha256', '%PDF corrected'), $now->checksum);
        self::assertNotSame($first->checksum, $now->checksum, 'a corrected print can be told from the first');
        self::assertSame('%PDF corrected', $this->files()->pdf(self::AMRO, $quote));

        self::assertNull($this->files()->pdf(self::AMRO, $draft));
        self::assertSame(['', 0], [$this->files()->find(self::AMRO, $draft)?->checksum, $this->files()->find(self::AMRO, $draft)?->bytes]);
        self::assertSame(['Letter', 'Quote for the bakery'], self::titles($this->files()->list(self::AMRO)));
        self::assertSame(['Quote for the bakery'], self::titles($this->files()->list(self::AMRO, ' bakery ')));
        self::assertCount(1, $this->files()->list(self::AMRO, limit: 0), 'the limit stays within its bounds');
    }

    public function testADocumentSomebodyMayNotSeeIsLikeOneThatIsNotThere(): void
    {
        $quote = $this->raise(1, self::AMRO, 'Quote');
        $this->printed(1, $quote, '%PDF');
        self::assertSame([], $this->files()->list(self::AWSS));
        self::assertNull($this->files()->find(self::AWSS, $quote));
        self::assertNull($this->files()->pdf(self::AWSS, $quote));
        self::assertNull($this->files()->pdf(self::AWSS, 999));

        // Somebody who may see everything here does.
        $this->may['1:12'][] = CorePermissions::DOCUMENTS_READ_ALL;
        self::assertSame(['Quote'], self::titles($this->files()->list(self::AWSS)));
        self::assertSame('%PDF', $this->files()->pdf(self::AWSS, $quote));
    }

    public function testWithoutThePermissionNotEvenTheirOwn(): void
    {
        $quote = $this->raise(1, self::AMRO, 'Quote');
        $this->printed(1, $quote, '%PDF');
        $this->may['1:11'] = [];
        self::assertSame([], $this->files()->list(self::AMRO));
        self::assertNull($this->files()->find(self::AMRO, $quote));
        self::assertNull($this->files()->pdf(self::AMRO, $quote));
    }

    public function testAnotherWorkspacesDocumentsAreNeverReached(): void
    {
        $quote = $this->raise(1, self::AMRO, 'Quote');
        $this->printed(1, $quote, '%PDF');
        self::assertSame([], $this->files(2)->list(self::EMAD));
        self::assertNull($this->files(2)->find(self::EMAD, $quote));
        self::assertNull($this->files(2)->pdf(self::EMAD, $quote));
        self::assertNull($this->files(1)->pdf(self::EMAD, $quote), 'and rights in one workspace are none in another');
    }

    public function testItNeedsAWorkspace(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->files(null)->list(self::AMRO);
    }
}
