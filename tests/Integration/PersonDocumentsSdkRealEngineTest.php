<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\Actor;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Audit\AuditPresenter;
use Whity\Core\Document\DocumentArtifactRepository;
use Whity\Core\Document\DocumentArtifactStore;
use Whity\Core\Document\DocumentReaders;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\DocumentVisibilityPolicy;
use Whity\Core\Document\PersonDocuments;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Plugin\HostDocumentFiles;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\ResourceRoleAssignmentRepository;
use Whity\Core\RBAC\ResourceTypeRegistry;
use Whity\Database\Database;
use Whity\Sdk\Documents\DocumentFiles;
use Whity\Sdk\Documents\DocumentsRefused;
use Whity\Sdk\Documents\DocumentTooLarge;
use Whity\Sdk\Documents\ReadableDocument;
use Whity\Sdk\Http\Request;
use Whity\Storage\LocalStorageDriver;

/** SDK 1.284 against the real schema: a plugin reads what a person who let it may see, and nothing else. */
final class PersonDocumentsSdkRealEngineTest extends TestCase
{
    private const OWNER = 11;
    private const COLLEAGUE = 12;
    private const THIRD = 15;

    private PDO $pdo;
    private DocumentArtifactStore $store;
    private PersonDocuments $documents;
    private string $folder;
    private RoleChecker $roles;
    /** @var array<int, bool> people who are suspended, removed or switched off */
    private array $gone = [];
    /** @var list<array{string, array<string, mixed>}> */
    private array $noted = [];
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
        foreach ([self::OWNER => 'Sami Haddad', self::COLLEAGUE => 'Lina Nasser', self::THIRD => 'Omar Aziz'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
        }
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('getEffectivePermissionsForProfile')->willReturnCallback(fn (int $person, int $tenant): array => $this->may["{$tenant}:{$person}"] ?? []);
        $roles->method('isWorkingHere')->willReturnCallback(fn (int $person): bool => !isset($this->gone[$person]));
        $this->roles = $roles;
        $this->folder = sys_get_temp_dir() . '/person-documents-' . bin2hex(random_bytes(4));
        $this->store = new DocumentArtifactStore(new LocalStorageDriver($this->folder));
        $this->documents = $this->reading($this->roles);
        $this->pdo->exec("INSERT INTO plugin_document_readers (tenant_id, profile_id, plugin) VALUES (1, 11, 'drive'), (1, 12, 'drive'), (2, 15, 'drive')");
    }

    private function reading(RoleChecker $roles): PersonDocuments
    {
        $audit = $this->createStub(AuditLoggerInterface::class);
        $audit->method('record')->willReturnCallback(function (string $action, array $options): void {
            $this->noted[] = [$action, $options];
        });

        return new PersonDocuments(
            new DocumentRepository($this->pdo),
            new DocumentArtifactRepository($this->pdo),
            $this->store,
            new DocumentVisibilityPolicy(new RouteRecipientRepository($this->pdo), new ResourceRoleAssignmentRepository($this->pdo, new ResourceTypeRegistry())),
            $roles,
            new DocumentReaders($this->pdo),
            $audit,
            static fn (string $name): string => $name === 'GoogleDrive' ? 'Google Drive' : $name,
        );
    }

    /** As the person themself, signed in. */
    private function switchOn(DocumentFiles $files, int $profileId): void
    {
        AuditContext::actingAs(Actor::person($profileId), static fn () => $files->switchOn(self::asks($profileId)));
    }

    private static function asks(int $profileId, string $kind = Request::ACTOR_PERSON, string $type = 'member'): Request
    {
        $request = new Request('GET', '/api/google-drive/return');
        $request->user = (object) ['profile_id' => $profileId, 'type' => $type];
        $request->setAttribute(Request::ATTR_ACTOR_KIND, $kind);

        return $request;
    }

    protected function tearDown(): void
    {
        AuditContext::reset();
        if (is_dir($this->folder)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->folder);
        }
    }

    private function files(?int $workspace = 1, string $plugin = 'drive'): DocumentFiles
    {
        return new HostDocumentFiles($this->documents, $plugin, 'GoogleDrive', static fn (): ?int => $workspace);
    }

    private function raise(int $tenantId, int $by, string $title): int
    {
        $this->pdo->prepare("INSERT INTO documents (tenant_id, template_name, title, created_by, created_at) VALUES (?, 'Quote', ?, ?, '2026-12-20 09:30:00')")->execute([$tenantId, $title, $by]);

        return (int) $this->pdo->lastInsertId();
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

    /**
     * @param list<ReadableDocument> $documents
     * @return list<string>
     */
    private static function titles(array $documents): array
    {
        return array_map(static fn (ReadableDocument $d): string => $d->title, $documents);
    }

    public function testAPersonsOwnDocumentsAndTheCurrentPdf(): void
    {
        $quote = $this->raise(1, self::OWNER, 'Quote for the bakery');
        $draft = $this->raise(1, self::OWNER, 'Letter');
        $this->printed(1, $quote, '%PDF first');
        $first = $this->files()->find(self::OWNER, $quote);
        $this->printed(1, $quote, '%PDF corrected');

        $now = $this->files()->find(self::OWNER, $quote);
        self::assertNotNull($first);
        self::assertNotNull($now);
        self::assertSame(['Quote for the bakery', '2026-12-20T09:30:00+00:00', false, 14], [$now->title, $now->createdAt->format(DATE_ATOM), $now->withdrawn, $now->bytes]);
        self::assertSame(hash('sha256', '%PDF corrected'), $now->checksum);
        self::assertNotSame($first->checksum, $now->checksum, 'a corrected print can be told from the first');
        self::assertSame('%PDF corrected', $this->files()->pdf(self::OWNER, $quote));

        self::assertNull($this->files()->pdf(self::OWNER, $draft));
        self::assertSame(['', 0], [$this->files()->find(self::OWNER, $draft)?->checksum, $this->files()->find(self::OWNER, $draft)?->bytes]);
        self::assertSame(['Letter', 'Quote for the bakery'], self::titles($this->files()->list(self::OWNER)));
        self::assertSame(['Quote for the bakery'], self::titles($this->files()->list(self::OWNER, ' bakery ')));
        self::assertCount(1, $this->files()->list(self::OWNER, limit: 0), 'the limit stays within its bounds');
    }

    public function testADocumentSomebodyMayNotSeeIsLikeOneThatIsNotThere(): void
    {
        $quote = $this->raise(1, self::OWNER, 'Quote');
        $this->printed(1, $quote, '%PDF');
        self::assertSame([], $this->files()->list(self::COLLEAGUE));
        self::assertNull($this->files()->find(self::COLLEAGUE, $quote));
        self::assertNull($this->files()->pdf(self::COLLEAGUE, $quote));
        self::assertNull($this->files()->pdf(self::COLLEAGUE, 999));

        // Somebody who may see everything here does.
        $this->may['1:12'][] = CorePermissions::DOCUMENTS_READ_ALL;
        self::assertSame(['Quote'], self::titles($this->files()->list(self::COLLEAGUE)));
        self::assertSame('%PDF', $this->files()->pdf(self::COLLEAGUE, $quote));
    }

    public function testWithoutThePermissionNotEvenTheirOwn(): void
    {
        $quote = $this->raise(1, self::OWNER, 'Quote');
        $this->printed(1, $quote, '%PDF');
        $this->may['1:11'] = [];
        self::assertSame([], $this->files()->list(self::OWNER));
        self::assertNull($this->files()->find(self::OWNER, $quote));
        self::assertNull($this->files()->pdf(self::OWNER, $quote));
    }

    public function testAnotherWorkspacesDocumentsAreNeverReached(): void
    {
        $quote = $this->raise(1, self::OWNER, 'Quote');
        $this->printed(1, $quote, '%PDF');
        self::assertSame([], $this->files(2)->list(self::THIRD));
        self::assertNull($this->files(2)->find(self::THIRD, $quote));
        self::assertNull($this->files(2)->pdf(self::THIRD, $quote));
        self::assertNull($this->files(1)->pdf(self::THIRD, $quote), 'and rights in one workspace are none in another');
    }

    public function testSuspendedRemovedOrSwitchedOffTheyGetNothingAlsoFromAJobQueuedBefore(): void
    {
        $quote = $this->raise(1, self::OWNER, 'Quote');
        $this->printed(1, $quote, '%PDF');
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'reader', '', NULL, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO permissions (name, description, created_at) VALUES ('documents:read', 'x', CURRENT_TIMESTAMP) ON CONFLICT (name) DO NOTHING");
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT 901, id, CURRENT_TIMESTAMP FROM permissions WHERE name = 'documents:read'");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (11, 1, 901, 'active', 'staff', CURRENT_TIMESTAMP)");
        $this->documents = $this->reading(new RoleChecker(Database::withFactory(fn (): PDO => $this->pdo), new PermissionRegistry()));
        $files = $this->files();
        // What a job does that was queued while they were still here.
        $job = static function () use ($files, $quote): array {
            RoleChecker::clearCache(); // as the worker does before each job

            return [count($files->list(self::OWNER)), $files->find(self::OWNER, $quote)?->id, $files->pdf(self::OWNER, $quote)];
        };
        self::assertSame([1, $quote, '%PDF'], $job());
        foreach (['UPDATE memberships SET status = %s WHERE profile_id = 11' => "'suspended'", 'UPDATE profiles SET status = %s WHERE id = 11' => "'inactive'"] as $sql => $off) {
            $this->pdo->exec(sprintf($sql, $off));
            self::assertSame([0, null, null], $job(), $off);
            $this->pdo->exec(sprintf($sql, "'active'"));
            self::assertSame([1, $quote, '%PDF'], $job());
        }
        $this->pdo->exec('DELETE FROM memberships WHERE profile_id = 11');
        self::assertSame([0, null, null], $job());
        self::assertCount(3, $this->noted, 'only what was really read is in the log');
    }

    public function testEveryReadIsInTheActivityLogWithoutTheTitle(): void
    {
        $quote = $this->raise(1, self::OWNER, 'Quote for Lina');
        $this->pdo->exec("UPDATE documents SET number = 'Q-7' WHERE id = {$quote}");
        $this->printed(1, $quote, '%PDF secret');
        $this->files()->list(self::OWNER);
        $this->files()->find(self::OWNER, $quote);
        $this->files()->pdf(self::COLLEAGUE, $quote);
        self::assertSame([], $this->noted);
        $this->files()->pdf(self::OWNER, $quote);
        self::assertEquals([['documents.document.read_by_plugin', [
            'tenant_id' => 1, 'actor' => Actor::pluginFor('drive', 'Google Drive', self::OWNER), 'target_type' => 'document', 'target_id' => $quote, 'metadata' => ['number' => 'Q-7'],
        ]]], $this->noted);
        self::assertDoesNotMatchRegularExpression('/Lina|secret/', (string) json_encode($this->noted));
    }

    public function testInTheLogThePluginDidItAndThePersonIsForWhom(): void
    {
        $audit = new AuditLogger($this->pdo);
        AuditContext::setActor(Actor::person(self::OWNER));
        // As in a page the person has open: even then the plugin read it, not they.
        $audit->record('documents.document.read_by_plugin', ['tenant_id' => 1, 'actor' => Actor::pluginFor('drive', 'Google Drive', self::OWNER), 'target_type' => 'document', 'target_id' => 7, 'metadata' => ['number' => 'Q-7', '_plugin' => 'forged', '_plugin_name' => 'Forged']]);
        $audit->record('documents.document.withdrawn', ['tenant_id' => 1, 'metadata' => ['_plugin_name' => 'Forged']]);
        $rows = ($this->pdo->query('SELECT * FROM audit_log ORDER BY id DESC LIMIT 2') ?: self::fail('no answer'))->fetchAll(PDO::FETCH_ASSOC);
        [$other, $row] = $rows;
        self::assertSame(['plugin', null, self::OWNER], [$row['actor_kind'], $row['actor_user_id'], (int) $row['on_behalf_of_profile_id']]);
        self::assertEquals(['number' => 'Q-7', '_plugin' => 'drive', '_plugin_name' => 'Google Drive'], json_decode((string) $row['metadata'], true));
        self::assertSame(['person', '[]'], [$other['actor_kind'], $other['metadata']], 'a caller can\'t name a plugin');

        $shown = (new AuditPresenter($this->pdo))->present([$row])[0];
        self::assertSame(['plugin', 'Google Drive for Sami Haddad', 'Sami Haddad'], [$shown['actor']['kind'], $shown['actor']['name'], $shown['actor']['forPerson']]);
        self::assertSame('Google Drive for Sami Haddad read a finished document', $shown['sentence']);
    }

    public function testNamingAnAdministratorWhoNeverSwitchedItOnGivesNothing(): void
    {
        $quote = $this->raise(1, self::OWNER, 'Quote');
        $this->printed(1, $quote, '%PDF');
        $this->may['1:12'][] = CorePermissions::DOCUMENTS_READ_ALL;
        $files = $this->files();
        $files->switchOff(self::COLLEAGUE);
        self::assertFalse($files->has(self::COLLEAGUE));
        self::assertSame([], $files->list(self::COLLEAGUE), 'not even a title');
        self::assertNull($files->find(self::COLLEAGUE, $quote));
        self::assertNull($files->pdf(self::COLLEAGUE, $quote));

        $this->switchOn($files, self::COLLEAGUE);
        self::assertTrue($files->has(self::COLLEAGUE));
        self::assertSame('%PDF', $files->pdf(self::COLLEAGUE, $quote));
        self::assertSame([], $this->files(plugin: 'other')->list(self::COLLEAGUE), 'one plugin says nothing for another');
        $this->may['2:12'] = $this->may['1:12'];
        self::assertFalse($this->files(2)->has(self::COLLEAGUE), 'nor one workspace for another');
    }

    public function testSwitchedOffBetweenTheListAndTheFileGivesNothing(): void
    {
        $quote = $this->raise(1, self::OWNER, 'Quote');
        $this->printed(1, $quote, '%PDF');
        $files = $this->files();
        self::assertCount(1, $files->list(self::OWNER));
        $files->switchOff(self::OWNER);
        self::assertNull($files->pdf(self::OWNER, $quote));
        self::assertSame([], $this->noted);
    }

    public function testOnlyThePersonThemselfCanSwitchItOn(): void
    {
        $files = $this->files();
        $files->switchOff(self::OWNER);
        $tries = [
            'somebody else is signed in' => [Actor::person(self::COLLEAGUE), self::asks(self::OWNER)],
            'an AI app' => [Actor::agent('claude', self::OWNER), self::asks(self::OWNER, Request::ACTOR_AGENT)],
            'an AI app, said to be a person' => [Actor::agent('claude', self::OWNER), self::asks(self::OWNER)],
            'an API key' => [Actor::person(self::OWNER), self::asks(self::OWNER, type: 'api_key')],
            'the plugin itself' => [Actor::plugin(self::OWNER, 'drive'), self::asks(self::OWNER)],
            'nobody' => [Actor::system(), self::asks(self::OWNER)],
            'staff of another workspace' => [Actor::person(self::THIRD), self::asks(self::THIRD)],
            'a job' => [Actor::person(self::OWNER), self::asks(self::OWNER)],
        ];
        foreach ($tries as $who => [$actor, $request]) {
            AuditContext::setActor($actor);
            AuditContext::setJob($who === 'a job' ? 'drive:work' : null);
            try {
                $files->switchOn($request);
                self::fail("{$who} switched it on");
            } catch (DocumentsRefused) {
                self::assertFalse($files->has(self::OWNER), $who);
            }
        }
        AuditContext::reset();
        $this->switchOn($files, self::OWNER);
        self::assertTrue($files->has(self::OWNER));
    }

    public function testAWithdrawnDocumentGivesNoPdf(): void
    {
        $quote = $this->raise(1, self::OWNER, 'Quote');
        $this->printed(1, $quote, '%PDF');
        $this->pdo->exec("UPDATE documents SET withdrawn_at = '2026-12-21 10:00:00' WHERE id = {$quote}");
        self::assertTrue($this->files()->find(self::OWNER, $quote)?->withdrawn);
        self::assertNull($this->files()->pdf(self::OWNER, $quote));
        self::assertSame([], $this->noted);
    }

    public function testAHugePdfIsRefusedBeforeItIsRead(): void
    {
        $quote = $this->raise(1, self::OWNER, 'Quote');
        $this->printed(1, $quote, '%PDF');
        // The file is taken away: had it been opened, the answer would be another one.
        $this->pdo->exec("UPDATE stored_files SET storage_key = 'tenants/1/documents/none.pdf', byte_size = " . (DocumentFiles::MAX_BYTES + 1));
        try {
            $this->files()->pdf(self::OWNER, $quote);
            self::fail('It should have been refused');
        } catch (DocumentTooLarge $e) {
            self::assertSame(DocumentFiles::MAX_BYTES + 1, $e->bytes);
            self::assertStringContainsString('25 MB', $e->getMessage());
        }
        self::assertSame([], $this->noted);
    }

    public function testItNeedsAWorkspace(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->files(null)->list(self::OWNER);
    }
}
