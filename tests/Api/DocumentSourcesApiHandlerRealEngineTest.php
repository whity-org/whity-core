<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\DocumentEmbedsApiHandler;
use Whity\Api\DocumentSourcesApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Document\DocumentAccessPolicy;
use Whity\Core\Document\DocumentContentFiles;
use Whity\Core\Document\DocumentPeople;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\DocumentSourceFileStore;
use Whity\Core\Document\DocumentVisibilityPolicy;
use Whity\Core\Document\Embed\DocumentEmbedRegistry;
use Whity\Core\Document\Embed\IssuedDocumentRecordProvider;
use Whity\Core\Document\Embed\IssuedDocumentsByMonthChartSource;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\DocumentSourceRepository;
use Whity\Core\Document\DocumentSourceVersionRepository;
use Whity\Core\Ou\OuReachResolver;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\ResourceRoleAssignmentRepository;
use Whity\Core\RBAC\ResourceTypeRegistry;
use Whity\Core\Request;
use Whity\Core\Storage\UnusedFiles;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Sdk\Http\Response;
use Whity\Storage\LocalStorageDriver;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Real-engine tests for {@see DocumentSourcesApiHandler} (editor M2): the
 * block editor's documents. Runs on SQLite by default and on PostgreSQL when
 * PHPUNIT_PG_DSN is set (Tests\Support\SchemaFromMigrations).
 *
 * What matters most here is the draft save. The editor autosaves, so two
 * people (or one person in two tabs) saving the same document is the normal
 * case: a save made against an old version must be refused with 409 and the
 * current version, never quietly overwrite the newer work.
 *
 * M3 adds the files placed in a document (readable exactly when the
 * document is) and the live Record and Chart lookups, which answer for the
 * reader and never reveal a record the reader may not see.
 */
final class DocumentSourcesApiHandlerRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const OTHER_TENANT = 2;

    private const OWNER  = 10; // admin role → read/write/publish (migration 060)
    private const VIEWER = 11; // read only
    private const WRITER = 12; // read + write, no publish
    private const FOREIGN = 20; // a writer in the other tenant

    private const PNG = "\x89PNG\r\n\x1a\n" . 'not really an image, but its signature is';

    private PDO $pdo;
    private DocumentSourcesApiHandler $handler;
    private DocumentEmbedsApiHandler $embeds;
    private string $storageRoot;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        $this->pdo = $this->makeSchema();
        $this->storageRoot = sys_get_temp_dir() . '/docsources-' . bin2hex(random_bytes(6));
        mkdir($this->storageRoot, 0o777, true);
        $roleChecker = new RoleChecker($this->wrap($this->pdo), new PermissionRegistry());
        $resourceRoles = new ResourceRoleAssignmentRepository($this->pdo, new ResourceTypeRegistry());
        $this->handler = new DocumentSourcesApiHandler(
            new DocumentSourceRepository($this->pdo),
            new DocumentAccessPolicy(),
            $roleChecker,
            new OuReachResolver($this->pdo, $resourceRoles),
            new DocumentSourceFileStore(new LocalStorageDriver($this->storageRoot), $this->pdo),
            new DocumentSourceVersionRepository($this->pdo),
            people: new DocumentPeople($this->pdo),
        );

        $documents = new DocumentRepository($this->pdo);
        $visibility = new DocumentVisibilityPolicy(new RouteRecipientRepository($this->pdo), $resourceRoles);
        $registry = new DocumentEmbedRegistry();
        $registry->addRecordProvider(new IssuedDocumentRecordProvider($documents, $visibility));
        $registry->addChartSource(new IssuedDocumentsByMonthChartSource(
            $documents,
            $visibility,
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-10-15 12:00:00', new \DateTimeZone('UTC')),
        ));
        $this->embeds = new DocumentEmbedsApiHandler($registry, $roleChecker);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
        if (is_dir($this->storageRoot)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->storageRoot, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->storageRoot);
        }
    }

    // ── files (M3) ──────────────────────────────────────────────────────────

    public function testAFileUploadedIntoADocumentReadsBackWithItsType(): void
    {
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note', 'title' => 'With a logo']));

        $up = $this->upload(self::WRITER, $id, self::PNG, 'logo.png', 'image/png');
        self::assertSame(201, $up->getStatusCode(), $up->getBody());
        $file = $this->data($up);
        self::assertSame('image/png', $file['content_type']);
        self::assertSame('logo.png', $file['filename']);
        self::assertSame('/api/v1/document-sources/' . $id . '/files/' . $file['id'] . '/content', $file['url']);
        self::assertArrayNotHasKey('storage_key', $file, 'the storage key never leaves the server');

        $read = $this->fileContent(self::WRITER, $id, (int) $file['id']);
        self::assertSame(200, $read->getStatusCode());
        self::assertSame(self::PNG, $read->getBody());
        self::assertSame('image/png', self::header($read, 'Content-Type'));
        self::assertStringStartsWith('inline;', (string) self::header($read, 'Content-Disposition'));
        self::assertSame('nosniff', self::header($read, 'X-Content-Type-Options'));
    }

    public function testACopyOfAFileIsCheckedBeforeEachUse(): void
    {
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note', 'title' => 'Mine']));
        $fileId = (int) $this->data($this->upload(self::WRITER, $id, self::PNG, 'a.png', 'image/png'))['id'];
        $read = $this->fileContent(self::WRITER, $id, $fileId);
        self::assertSame('private, no-cache', self::header($read, 'Cache-Control'));

        $copy = ['If-None-Match' => (string) self::header($read, 'ETag')];
        $params = ['id' => (string) $id, 'fileId' => (string) $fileId];
        $again = $this->handler->fileContent($this->request('GET', '/x', self::WRITER, '', self::TENANT, $copy), $params);
        self::assertSame([304, ''], [$again->getStatusCode(), $again->getBody()]);
        self::assertSame(404, $this->handler->fileContent($this->request('GET', '/x', self::VIEWER, '', self::TENANT, $copy), $params)->getStatusCode());
    }

    public function testAFileIsReadableExactlyWhenItsDocumentIs(): void
    {
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note', 'title' => 'Mine']));
        $fileId = (int) $this->data($this->upload(self::WRITER, $id, self::PNG, 'a.png', 'image/png'))['id'];

        self::assertSame(404, $this->fileContent(self::VIEWER, $id, $fileId)->getStatusCode(), 'a personal document hides its files');
        self::assertSame(404, $this->upload(self::OWNER, $id, self::PNG, 'b.png', 'image/png')->getStatusCode(), 'nor can others add to it');
        self::assertSame(404, $this->fileContent(self::FOREIGN, $id, $fileId, self::OTHER_TENANT)->getStatusCode());

        // A file id is bound to its document: naming it under another one finds nothing.
        $other = $this->idOf($this->create(self::WRITER, ['kind' => 'note', 'title' => 'Other']));
        self::assertSame(404, $this->fileContent(self::WRITER, $other, $fileId)->getStatusCode());
    }

    public function testOnlyCheckedFileTypesAreStored(): void
    {
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note', 'title' => 'Files']));

        $svg = $this->upload(self::WRITER, $id, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'x.svg', 'image/svg+xml');
        self::assertSame(422, $svg->getStatusCode(), 'an SVG served from our origin would be a script');

        $relabelled = $this->upload(self::WRITER, $id, self::PNG, 'x.pdf', 'application/pdf');
        self::assertSame(422, $relabelled->getStatusCode(), 'the bytes and the declared type must agree');

        $pdf = $this->upload(self::WRITER, $id, "%PDF-1.7\n%fake", 'price-list.pdf', 'application/pdf');
        self::assertSame(201, $pdf->getStatusCode(), $pdf->getBody());
        $read = $this->fileContent(self::WRITER, $id, (int) $this->data($pdf)['id']);
        self::assertStringStartsWith('attachment;', (string) self::header($read, 'Content-Disposition'), 'anything but an image downloads');
    }

    // ── live records and charts (M3) ────────────────────────────────────────

    public function testARecordIsShownOnlyToReadersWhoCanSeeIt(): void
    {
        $mine = $this->issue(self::WRITER, 'Receipt R-17', '2026-10-02 09:00:00');

        $res = $this->record(self::WRITER, 'document', (string) $mine);
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        self::assertSame(['type_label' => 'Issued document', 'title' => 'Receipt R-17', 'subtitle' => 'Receipt', 'href' => '/admin/document-library/' . $mine], $this->data($res));

        self::assertSame(404, $this->record(self::VIEWER, 'document', (string) $mine)->getStatusCode(), 'not theirs, not routed, not granted');
        self::assertSame(404, $this->record(self::FOREIGN, 'document', (string) $mine, self::OTHER_TENANT)->getStatusCode());
        self::assertSame(200, $this->record(self::OWNER, 'document', (string) $mine)->getStatusCode(), 'documents:read_all sees it');

        // Missing, malformed and unknown types are all the same 404 as hidden.
        self::assertSame(404, $this->record(self::WRITER, 'document', '99999')->getStatusCode());
        self::assertSame(404, $this->record(self::WRITER, 'document', 'INV-1')->getStatusCode());
        self::assertSame(404, $this->record(self::WRITER, 'invoice', (string) $mine)->getStatusCode());
    }

    public function testAChartCountsOnlyWhatTheReaderCanSee(): void
    {
        $this->issue(self::WRITER, 'A', '2026-08-03 10:00:00');
        $this->issue(self::WRITER, 'B', '2026-10-01 10:00:00');
        $this->issue(self::WRITER, 'C', '2026-10-09 10:00:00');
        $this->issue(self::OWNER, 'D', '2026-10-10 10:00:00');
        $this->issue(self::WRITER, 'Too old', '2026-04-30 23:00:00');

        $writer = $this->data($this->chart(self::WRITER, 'documents-by-month'));
        self::assertSame('Documents', $writer['value_label']);
        self::assertSame('Last 6 months', $writer['subtitle']);
        self::assertSame(
            [['label' => 'May 2026', 'value' => 0], ['label' => 'Jun 2026', 'value' => 0], ['label' => 'Jul 2026', 'value' => 0],
             ['label' => 'Aug 2026', 'value' => 1], ['label' => 'Sep 2026', 'value' => 0], ['label' => 'Oct 2026', 'value' => 2]],
            $writer['points'],
            'six months, oldest first, empty months as zero, only the writer\'s own documents',
        );

        $owner = $this->data($this->chart(self::OWNER, 'documents-by-month'));
        self::assertSame(3, $owner['points'][5]['value'], 'documents:read_all counts the whole tenant');

        $foreign = $this->data($this->chart(self::FOREIGN, 'documents-by-month', self::OTHER_TENANT));
        self::assertSame([0, 0, 0, 0, 0, 0], array_column($foreign['points'], 'value'), 'another tenant counts nothing of ours');

        self::assertSame(404, $this->chart(self::WRITER, 'revenue-by-month')->getStatusCode());
    }

    public function testTheCatalogueListsRecordTypesAndChartSources(): void
    {
        $res = $this->embeds->catalogue($this->request('GET', '/api/document-embeds', self::VIEWER));
        self::assertSame(200, $res->getStatusCode());
        self::assertSame([
            'record_types' => [['key' => 'document', 'label' => 'Issued document']],
            'chart_sources' => [['key' => 'documents-by-month', 'label' => 'Documents issued per month']],
        ], $this->data($res));
    }

    // ── create and read ─────────────────────────────────────────────────────

    public function testCreateStoresTheContractBlocksAndReturnsVersionOne(): void
    {
        $blocks = [
            ['id' => 'b1', 'type' => 'heading', 'level' => 1, 'content' => [['type' => 'text', 'text' => 'Open invoices']]],
            ['id' => 'b2', 'type' => 'callout', 'kind' => 'important', 'content' => [['type' => 'text', 'text' => 'Fiscal fields are required.', 'marks' => [['type' => 'bold']]]]],
            ['id' => 'b3', 'type' => 'plugin', 'plugin' => 'com.example.delivery-tracker', 'blockType' => 'deliveryStatus', 'schemaVersion' => 2, 'data' => ['order' => 'A-17']],
        ];
        $res = $this->create(self::WRITER, ['kind' => 'note', 'title' => 'Payment reminder', 'blocks' => $blocks]);
        self::assertSame(201, $res->getStatusCode(), $res->getBody());
        self::assertSame('"1"', self::etagOf($res));

        $id = $this->idOf($res);
        $shown = $this->show(self::WRITER, $id);
        self::assertSame(200, $shown->getStatusCode());
        $row = $this->data($shown);
        // assertEquals, not assertSame: PostgreSQL's jsonb keeps an object's keys in its own
        // order. Lists keep their order, and the contract never depends on key order.
        self::assertEquals($blocks, $row['blocks'], 'blocks come back as sent');
        self::assertSame('note', $row['kind']);
        self::assertSame('continuous', $row['default_view'], 'notes open continuous (E.7)');
        self::assertSame(1, $row['draft_version']);
        self::assertNull($row['published_version']);
    }

    /** WHIT-2198: the theme sent on create was checked, then dropped. */
    public function testCreateKeepsTheTheme(): void
    {
        $theme = ['ref' => 'whity.standard'];
        $id = $this->idOf($this->create(self::OWNER, ['kind' => 'template', 'title' => 'Tax invoice', 'theme' => $theme]));
        self::assertSame($theme, $this->data($this->show(self::OWNER, $id))['theme']);
    }

    public function testTemplatesOpenInThePageView(): void
    {
        $row = $this->data($this->create(self::OWNER, ['kind' => 'template', 'title' => 'Tax invoice']));
        self::assertSame('page', $row['default_view'], 'templates open in the page view (E.7)');
    }

    public function testListOmitsBlocksAndFiltersByKind(): void
    {
        $this->create(self::WRITER, ['kind' => 'note', 'title' => 'A note', 'blocks' => [['id' => 'x', 'type' => 'paragraph', 'content' => []]]]);
        $this->create(self::WRITER, ['kind' => 'wiki', 'title' => 'A wiki page']);

        $all = $this->list(self::WRITER);
        self::assertCount(2, $all);
        self::assertArrayNotHasKey('blocks', $all[0], 'a list never carries the blocks');

        $notes = $this->list(self::WRITER, 'note');
        self::assertSame(['A note'], array_column($notes, 'title'));

        $bad = $this->handler->list($this->request('GET', '/api/document-sources?kind=poem', self::WRITER));
        self::assertSame(422, $bad->getStatusCode());
    }

    // ── visibility ──────────────────────────────────────────────────────────

    public function testAPersonalDocumentIsSeenOnlyByItsCreatorAndHiddenOnes404(): void
    {
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note', 'title' => 'Mine']));

        self::assertCount(0, $this->list(self::VIEWER), 'another user does not see a personal document');
        self::assertSame(404, $this->show(self::VIEWER, $id)->getStatusCode(), 'hidden, so 404 rather than 403');
        self::assertSame(404, $this->save(self::OWNER, $id, '"1"', ['title' => 'Taken'])->getStatusCode());
    }

    public function testSharingADocumentNeedsPublish(): void
    {
        $denied = $this->create(self::WRITER, ['kind' => 'wiki', 'title' => 'Handbook', 'scope' => 'tenant']);
        self::assertSame(403, $denied->getStatusCode());

        $shared = $this->create(self::OWNER, ['kind' => 'wiki', 'title' => 'Handbook', 'scope' => 'tenant']);
        self::assertSame(201, $shared->getStatusCode(), $shared->getBody());
        self::assertCount(1, $this->list(self::VIEWER), 'a tenant-wide document is visible to readers');
    }

    public function testAnotherTenantCanNeitherSeeNorSaveTheDocument(): void
    {
        $id = $this->idOf($this->create(self::OWNER, ['kind' => 'wiki', 'title' => 'Handbook', 'scope' => 'tenant']));

        self::assertCount(0, $this->list(self::FOREIGN, null, self::OTHER_TENANT));
        self::assertSame(404, $this->show(self::FOREIGN, $id, self::OTHER_TENANT)->getStatusCode());
        self::assertSame(404, $this->save(self::FOREIGN, $id, '"1"', ['title' => 'Hijacked'], self::OTHER_TENANT)->getStatusCode());
        self::assertSame(404, $this->handler->delete($this->request('DELETE', '/api/document-sources/' . $id, self::FOREIGN, '', self::OTHER_TENANT), ['id' => (string) $id])->getStatusCode());

        self::assertSame('Handbook', $this->data($this->show(self::OWNER, $id))['title'], 'the row is untouched');
    }

    // ── saving the draft ────────────────────────────────────────────────────

    public function testASaveNeedsIfMatch(): void
    {
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note']));

        self::assertSame(428, $this->save(self::WRITER, $id, null, ['title' => 'x'])->getStatusCode());
        self::assertSame(428, $this->save(self::WRITER, $id, 'abc', ['title' => 'x'])->getStatusCode());
    }

    public function testASaveBumpsTheVersionAndChangesOnlyWhatWasSent(): void
    {
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note', 'title' => 'Draft', 'blocks' => [['id' => 'a', 'type' => 'paragraph', 'content' => []]]]));

        $res = $this->save(self::WRITER, $id, '"1"', ['title' => 'Payment reminder']);
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        self::assertSame('"2"', self::etagOf($res));
        $row = $this->data($res);
        self::assertSame(2, $row['draft_version']);
        self::assertSame('Payment reminder', $row['title']);
        self::assertSame([['id' => 'a', 'type' => 'paragraph', 'content' => []]], $row['blocks'], 'blocks were not sent, so they are unchanged');
        self::assertSame(self::WRITER, $row['updated_by']);

        $weak = $this->save(self::WRITER, $id, 'W/"2"', ['blocks' => []]);
        self::assertSame(200, $weak->getStatusCode(), 'a weak ETag is accepted too');
        self::assertSame([], $this->data($weak)['blocks']);
    }

    public function testShowAndSaveNameWhoEditedLast(): void
    {
        $id = $this->idOf($this->create(self::OWNER, ['kind' => 'wiki', 'title' => 'Handbook', 'scope' => 'tenant']));
        self::assertSame('owner', $this->data($this->show(self::OWNER, $id))['updated_by_name']);

        $saved = $this->save(self::OWNER, $id, '"1"', ['title' => 'Handbook, edited']);
        self::assertSame('owner', $this->data($saved)['updated_by_name'], 'the status bar follows the save');
    }

    public function testNoNameForADocumentNobodyEdited(): void
    {
        $id = $this->idOf($this->create(self::OWNER, ['kind' => 'wiki', 'title' => 'Handbook', 'scope' => 'tenant']));
        $this->pdo->exec('UPDATE document_sources SET updated_by = NULL WHERE id = ' . $id);

        self::assertNull($this->data($this->show(self::OWNER, $id))['updated_by_name']);
    }

    public function testASaveMadeAgainstAnOldVersionIsRefusedAndOverwritesNothing(): void
    {
        $id = $this->idOf($this->create(self::OWNER, ['kind' => 'wiki', 'title' => 'Handbook', 'scope' => 'tenant']));

        // Two people open version 1; the first saves.
        self::assertSame(200, $this->save(self::OWNER, $id, '"1"', ['title' => 'Handbook, edited by Rana'])->getStatusCode());

        // The second saves against version 1, now stale.
        $stale = $this->save(self::OWNER, $id, '"1"', ['title' => 'Handbook, edited by Omar']);
        self::assertSame(409, $stale->getStatusCode());
        $body = json_decode($stale->getBody(), true);
        self::assertSame(2, $body['details']['draft_version'] ?? null, 'the 409 says which version is current');
        self::assertSame('"2"', self::etagOf($stale));

        self::assertSame('Handbook, edited by Rana', $this->data($this->show(self::OWNER, $id))['title'], 'the newer work survives');
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function badBlocks(): iterable
    {
        yield 'not a list' => [['id' => 'a', 'type' => 'paragraph']];
        yield 'a block without an id' => [[['type' => 'paragraph']]];
        yield 'a block without a type' => [[['id' => 'a']]];
        yield 'an empty id' => [[['id' => '', 'type' => 'paragraph']]];
        yield 'two blocks with one id' => [[['id' => 'a', 'type' => 'paragraph'], ['id' => 'a', 'type' => 'divider']]];
        yield 'a block that is not an object' => [['paragraph']];
        yield 'a string' => ['paragraph'];
    }

    #[DataProvider('badBlocks')]
    public function testBlocksThatBreakTheContractAreRefused(mixed $blocks): void
    {
        self::assertSame(422, $this->create(self::WRITER, ['kind' => 'note', 'blocks' => $blocks])->getStatusCode());

        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note']));
        self::assertSame(422, $this->save(self::WRITER, $id, '"1"', ['blocks' => $blocks])->getStatusCode());
        self::assertSame(1, $this->data($this->show(self::WRITER, $id))['draft_version'], 'a refused save changes nothing');
    }

    /** The editor counts a title the same way before it sends one (WHIT-2315). */
    public function testATitleIsCountedInCharacters(): void
    {
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note', 'title' => 'Before']));
        $version = 1;
        foreach (['a', 'ش', '🎉'] as $one) {
            $refused = $this->save(self::WRITER, $id, '"' . $version . '"', ['title' => str_repeat($one, 256)]);
            self::assertSame(422, $refused->getStatusCode(), $one);
            $details = json_decode($refused->getBody(), true)['details'];
            self::assertSame('text_long', $details['code']);
            self::assertSame(255, $details['max']);
            self::assertSame(200, $this->save(self::WRITER, $id, '"' . $version++ . '"', ['title' => str_repeat($one, 255)])->getStatusCode(), $one);
        }
    }

    public function testASaveWithoutATitleKeepsTheOneItHas(): void
    {
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note', 'title' => 'Before']));
        $blocks = [['id' => 'b1', 'type' => 'paragraph', 'content' => []]];
        self::assertSame(200, $this->save(self::WRITER, $id, '"1"', ['blocks' => $blocks])->getStatusCode());
        self::assertSame('Before', $this->data($this->show(self::WRITER, $id))['title']);

        $many = array_map(static fn (int $n): array => ['id' => "b{$n}", 'type' => 'divider'], range(1, 5001));
        $refused = $this->save(self::WRITER, $id, '"2"', ['blocks' => $many]);
        self::assertSame(422, $refused->getStatusCode());
        $details = json_decode($refused->getBody(), true)['details'];
        self::assertSame('blocks_many', $details['code']);
        self::assertSame(5000, $details['max']);
    }

    public function testOtherFieldsAreValidated(): void
    {
        self::assertSame(422, $this->create(self::WRITER, ['kind' => 'poem'])->getStatusCode());
        self::assertSame(422, $this->create(self::WRITER, ['kind' => 'note', 'lang' => 'fr'])->getStatusCode());
        self::assertSame(422, $this->create(self::WRITER, ['kind' => 'note', 'default_view' => 'slides'])->getStatusCode());
        self::assertSame(422, $this->create(self::WRITER, ['kind' => 'note', 'title' => str_repeat('a', 256)])->getStatusCode());

        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note']));
        self::assertSame(422, $this->save(self::WRITER, $id, '"1"', [])->getStatusCode(), 'a save with nothing in it');
        self::assertSame(422, $this->save(self::WRITER, $id, '"1"', ['full_width' => 'yes'])->getStatusCode());
    }

    // ── who can see it, and use a copy (A31, editor M4c) ────────────────────

    /**
     * Sharing is a publish action whether it happens at create or later: a
     * writer may change a personal document's audience only to another
     * personal one, and the publisher's change takes effect for readers.
     */
    public function testChangingWhoCanSeeADocumentNeedsPublishToShareIt(): void
    {
        $id = $this->idOf($this->create(self::OWNER, ['kind' => 'template', 'title' => 'Invoice']));

        self::assertSame(422, $this->audience(self::OWNER, $id, [])->getStatusCode(), 'nothing to change');
        self::assertSame(422, $this->audience(self::OWNER, $id, ['scope' => 'everyone'])->getStatusCode());

        $shared = $this->audience(self::OWNER, $id, ['scope' => 'tenant', 'required_permission' => 'documents:read']);
        self::assertSame(200, $shared->getStatusCode(), $shared->getBody());
        self::assertSame('tenant', $this->data($shared)['scope']);
        self::assertSame('documents:read', $this->data($shared)['required_permission']);
        self::assertCount(1, $this->list(self::VIEWER), 'readers see it now');
        self::assertSame(1, $this->data($shared)['draft_version'], 'not a draft change');

        $mine = $this->idOf($this->create(self::WRITER, ['kind' => 'template', 'title' => 'Mine']));
        self::assertSame(403, $this->audience(self::WRITER, $mine, ['scope' => 'tenant'])->getStatusCode(), 'sharing needs documents:publish');
        self::assertSame(200, $this->audience(self::WRITER, $mine, ['scope' => 'personal'])->getStatusCode(), 'sending back what it already is changes nothing');
        self::assertSame(404, $this->audience(self::VIEWER, $mine, ['scope' => 'personal'])->getStatusCode(), 'hidden is missing');
        self::assertSame(404, $this->audience(self::FOREIGN, $id, ['scope' => 'personal'], self::OTHER_TENANT)->getStatusCode());
    }

    /**
     * Use a copy: a personal, unpublished draft of the caller's with the
     * original's content, whoever owned the original and whatever its audience.
     */
    public function testUseACopyIsAPersonalDraftWithTheOriginalsContent(): void
    {
        $blocks = [['id' => 'b1', 'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Dear Example Clinic']]]];
        $id = $this->idOf($this->create(self::OWNER, [
            'kind' => 'label', 'title' => 'Shipping labels', 'scope' => 'tenant', 'blocks' => $blocks,
            'page' => ['size' => 'A4', 'marginMm' => 16, 'letterhead' => false, 'labels' => ['columns' => 2, 'rows' => 4, 'size' => ['widthMm' => 99.1, 'heightMm' => 67.7], 'gapMm' => 2.5]],
        ]));

        $res = $this->copy(self::WRITER, $id, ['title' => 'Our shipping labels']);
        self::assertSame(201, $res->getStatusCode(), $res->getBody());
        $copy = $this->data($res);
        self::assertNotSame($id, $copy['id']);
        self::assertSame('Our shipping labels', $copy['title']);
        self::assertSame('label', $copy['kind']);
        self::assertSame('personal', $copy['scope'], 'it does not inherit an audience chosen for another document');
        self::assertSame(self::WRITER, $copy['created_by']);
        self::assertNull($copy['published_version']);
        self::assertEquals($blocks, $copy['blocks']);
        self::assertSame(4, $copy['page']['labels']['rows']);

        self::assertSame('Shipping labels', $this->data($this->copy(self::WRITER, $id, []))['title'], 'the original\'s title by default');
        self::assertSame(404, $this->copy(self::FOREIGN, $id, [], self::OTHER_TENANT)->getStatusCode());
        self::assertSame(422, $this->copy(self::WRITER, $id, ['title' => str_repeat('x', 256)])->getStatusCode());
    }

    /**
     * "Edit before issuing": the copy is a one-off letter made from the
     * template's PUBLISHED version, not its draft, keeping its record type and
     * own fields; a template never published has nothing to copy.
     */
    public function testStartingFromATemplateIsALetterFromThePublishedVersion(): void
    {
        $published = [['id' => 'b1', 'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Published text']]]];
        $id = $this->idOf($this->create(self::OWNER, [
            'kind' => 'template', 'title' => 'Invoice', 'scope' => 'tenant', 'record_type' => 'document',
            'blocks' => $published, 'own_fields' => [['key' => 'note', 'label' => 'Note']],
        ]));
        self::assertSame(409, $this->drafts(self::WRITER, $id)->getStatusCode(), 'nothing published yet');

        (new DocumentSourceVersionRepository($this->pdo))->publish($id, self::TENANT, 1, self::OWNER);
        $this->save(self::OWNER, $id, '"1"', ['blocks' => [['id' => 'b1', 'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'A draft nobody published']]]]]);

        $res = $this->drafts(self::WRITER, $id);
        self::assertSame(201, $res->getStatusCode(), $res->getBody());
        $copy = $this->data($res);
        self::assertSame('letter', $copy['kind']);
        self::assertSame('document', $copy['record_type']);
        self::assertEquals($published, $copy['blocks'], 'the published version, not the draft');
        self::assertSame([['key' => 'note', 'label' => 'Note']], $copy['own_fields']);
        self::assertSame('personal', $copy['scope']);

        self::assertSame(422, $this->drafts(self::WRITER, $this->idOf($this->create(self::WRITER, ['kind' => 'note'])))->getStatusCode());
    }

    public function testDelete(): void
    {
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note']));
        $res = $this->handler->delete($this->request('DELETE', '/api/document-sources/' . $id, self::WRITER), ['id' => (string) $id]);
        self::assertSame(204, $res->getStatusCode());
        self::assertSame(404, $this->show(self::WRITER, $id)->getStatusCode());
    }

    public function testADeletedDocumentTakesItsFilesWithIt(): void
    {
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note']));
        $other = $this->idOf($this->create(self::WRITER, ['kind' => 'note']));
        $this->upload(self::WRITER, $id, self::PNG, 'logo.png', 'image/png');
        $this->upload(self::WRITER, $id, self::PNG . 'receipt', 'receipt.png', 'image/png');
        $this->upload(self::WRITER, $other, self::PNG . 'other', 'other.png', 'image/png');
        $files = $this->pdo->query('SELECT filename, id, storage_key FROM stored_files ORDER BY id');
        self::assertNotFalse($files);
        $files = array_column($files->fetchAll(PDO::FETCH_ASSOC), null, 'filename');
        // An item's picture points at one of the files too.
        $this->pdo->exec('INSERT INTO inv_units (id, tenant_id, code, name) VALUES (1, ' . self::TENANT . ", 'pc', 'Piece')");
        $this->pdo->exec('INSERT INTO inv_items (tenant_id, name, base_unit_id, image_file_id) VALUES (' . self::TENANT . ", 'Bread', 1, " . (int) $files['receipt.png']['id'] . ')');
        $this->pdo->exec('PRAGMA foreign_keys = ON');

        $this->handler->delete($this->request('DELETE', '/api/document-sources/' . $id, self::WRITER), ['id' => (string) $id]);

        $storage = new LocalStorageDriver($this->storageRoot);
        self::assertSame(['logo.png'], $this->setAside(), 'another record or document has the others');
        self::assertTrue($storage->exists((string) $files['logo.png']['storage_key']), 'not at once');

        $this->clean('+29 days');
        self::assertTrue($storage->exists((string) $files['logo.png']['storage_key']));
        self::assertSame(['used_again' => 0, 'deleted' => 1, 'kept' => 0], $this->clean('+31 days'));
        self::assertFalse($storage->exists((string) $files['logo.png']['storage_key']));
        self::assertTrue($storage->exists((string) $files['receipt.png']['storage_key']), 'another record uses it');
        self::assertTrue($storage->exists((string) $files['other.png']['storage_key']), 'another document has it');
        self::assertSame(['receipt.png', 'other.png'], $this->column('SELECT filename FROM stored_files ORDER BY id'));
    }

    public function testFilesStayWhenTheDocumentDoes(): void
    {
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note']));
        $file = $this->data($this->upload(self::WRITER, $id, self::PNG, 'logo.png', 'image/png'));
        $files = new DocumentSourceFileStore(new LocalStorageDriver($this->storageRoot), $this->pdo);

        self::assertFalse($files->deleteWith(self::TENANT, $id, static fn (): bool => false, static fn (): bool => true));
        $this->pdo->beginTransaction();
        self::assertTrue($files->deleteWith(self::TENANT, $id, fn (): bool => (new DocumentSourceRepository($this->pdo))->delete($id, self::TENANT), static fn (): bool => true));
        $this->pdo->rollBack();

        self::assertSame([], $this->setAside());
        self::assertSame(self::PNG, $this->fileContent(self::WRITER, $id, (int) $file['id'])->getBody());
    }

    /** An undone deletion puts the same rows back: within 30 days the files are still there, and then they stay. */
    public function testADeletionTakenBackFindsItsFiles(): void
    {
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note']));
        $file = (int) $this->data($this->upload(self::WRITER, $id, self::PNG, 'logo.png', 'image/png'))['id'];
        $rows = [];
        foreach (['document_sources' => $id, 'document_source_files' => $file] as $table => $row) {
            $stmt = $this->pdo->query("SELECT * FROM {$table} WHERE id = {$row}");
            self::assertNotFalse($stmt);
            $kept = $stmt->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray($kept);
            $rows[$table] = $kept;
        }
        $this->remove(self::WRITER, $id);
        self::assertSame(['logo.png'], $this->setAside());

        foreach ($rows as $table => $row) {
            $columns = array_keys($row);
            $this->pdo->prepare("INSERT INTO {$table} (" . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')
                ->execute(array_map(static fn (mixed $v): mixed => is_bool($v) ? (int) $v : $v, array_values($row)));
        }

        self::assertSame(['used_again' => 1, 'deleted' => 0, 'kept' => 0], $this->clean('+40 days'));
        self::assertSame([], $this->setAside());
        self::assertSame(self::PNG, $this->fileContent(self::WRITER, $id, $file)->getBody());
    }

    public function testACopyHasFilesOfItsOwn(): void
    {
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $id = $this->idOf($this->create(self::OWNER, ['kind' => 'template', 'scope' => 'tenant']));
        $picture = $this->data($this->upload(self::OWNER, $id, self::PNG, 'logo.png', 'image/png'));
        $pdf = $this->data($this->upload(self::OWNER, $id, "%PDF-1.7\nprices", 'prices.pdf', 'application/pdf'));
        $blocks = [
            ['id' => 'a', 'type' => 'image', 'src' => $picture['url']],
            ['id' => 'b', 'type' => 'toggle', 'children' => [['id' => 'c', 'type' => 'file', 'fileId' => (string) $pdf['id'], 'name' => 'prices.pdf']]],
        ];
        self::assertSame(200, $this->save(self::OWNER, $id, '"1"', ['blocks' => $blocks])->getStatusCode());
        self::assertEquals($blocks, $this->data($this->show(self::OWNER, $id))['blocks'], 'its own files stay as they are');

        $copy = $this->data($this->copy(self::WRITER, $id, []));
        $copyId = (int) $copy['id'];
        $src = (string) $copy['blocks'][0]['src'];
        $fileId = (string) $copy['blocks'][1]['children'][0]['fileId'];
        self::assertStringStartsWith("/api/v1/document-sources/{$copyId}/files/", $src);
        self::assertNotSame((string) $pdf['id'], $fileId);
        self::assertCount(2, $this->column('SELECT id FROM stored_files'), 'the bytes are kept once');

        $this->remove(self::OWNER, $id);
        self::assertSame([], $this->setAside());
        $this->clean('+31 days');
        self::assertSame(self::PNG, $this->fileContent(self::WRITER, $copyId, self::fileIn($src))->getBody());
        self::assertSame("%PDF-1.7\nprices", $this->fileContent(self::WRITER, $copyId, (int) $fileId)->getBody());

        // An editor still open with the first address keeps the picture too.
        $saved = $this->data($this->save(self::WRITER, $copyId, '"1"', ['blocks' => $blocks]));
        self::assertSame($src, $saved['blocks'][0]['src']);

        $this->remove(self::WRITER, $copyId);
        self::assertSame(['logo.png', 'prices.pdf'], $this->setAside());
    }

    public function testNobodyGetsAFileTheyCannotOpen(): void
    {
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $private = $this->idOf($this->create(self::OWNER, ['kind' => 'note']));
        $url = (string) $this->data($this->upload(self::OWNER, $private, self::PNG, 'logo.png', 'image/png'))['url'];
        $picture = [['id' => 'a', 'type' => 'image', 'src' => $url]];

        $theirs = $this->data($this->create(self::WRITER, ['kind' => 'note', 'blocks' => $picture]));
        self::assertSame($url, $theirs['blocks'][0]['src'], 'left as it was written');

        // Named in a shared document by a colleague, it isn't taken over when its owner saves that document.
        $shared = $this->idOf($this->create(self::OWNER, ['kind' => 'note', 'scope' => 'tenant']));
        self::assertSame(200, $this->save(self::WRITER, $shared, '"1"', ['blocks' => $picture])->getStatusCode());
        $saved = $this->data($this->save(self::OWNER, $shared, '"2"', ['title' => 'Prices', 'blocks' => $picture]));
        self::assertSame($url, $saved['blocks'][0]['src']);

        self::assertSame(200, $this->save(self::WRITER, $shared, '"3"', ['title' => 'Our prices'])->getStatusCode());
        $this->remove(self::OWNER, $private);
        foreach ([$theirs['id'], $shared] as $id) {
            self::assertSame($url, $this->data($this->show(self::WRITER, (int) $id))['blocks'][0]['src'], 'nor when its document is deleted');
        }
        // Somebody still names it, so the file itself is not deleted.
        self::assertSame(['used_again' => 0, 'deleted' => 0, 'kept' => 1], $this->clean('+31 days'));
    }

    /** Copies from before files were shared name the first document's address. */
    public function testAnOlderCopyKeepsItsPictureWhenTheFirstDocumentGoes(): void
    {
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note']));
        $file = $this->data($this->upload(self::WRITER, $id, self::PNG, 'logo.png', 'image/png'));
        $copy = $this->olderCopy([['id' => 'a', 'type' => 'image', 'src' => $file['url']], ['id' => 'b', 'type' => 'file', 'fileId' => (string) $file['id']]]);
        $this->pdo->exec("INSERT INTO document_source_versions (tenant_id, source_id, version, title, blocks, published_by_profile_id)
            SELECT tenant_id, id, 1, title, blocks, created_by FROM document_sources WHERE id = {$copy}");

        $this->remove(self::WRITER, $id);

        self::assertSame([], $this->setAside());
        $blocks = $this->data($this->show(self::WRITER, $copy))['blocks'];
        self::assertSame(self::PNG, $this->fileContent(self::WRITER, $copy, self::fileIn((string) $blocks[0]['src']))->getBody());
        self::assertSame((string) self::fileIn((string) $blocks[0]['src']), $blocks[1]['fileId']);
        self::assertEquals($blocks, (new DocumentSourceVersionRepository($this->pdo))->find($copy, self::TENANT, 1)['blocks'] ?? null);
    }

    public function testAPictureLostBeforeIsGivenBackWhenItIsCertainWhichItWas(): void
    {
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $copies = $old = [];
        foreach (['certain' => 2, 'not certain' => 1] as $case => $named) {
            $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note']));
            $urls = [];
            foreach (['one', 'two'] as $name) {
                $urls[] = (string) $this->data($this->upload(self::WRITER, $id, self::PNG . $case . $name, "{$name}.png", 'image/png'))['url'];
            }
            $urls = array_slice($urls, 2 - $named);
            $copies[$case] = $this->olderCopy(array_map(static fn (string $url, int $i): array => ['id' => "b{$i}", 'type' => 'image', 'src' => $url], $urls, array_keys($urls)));
            $old[$case] = $urls;
            (new DocumentSourceRepository($this->pdo))->delete($id, self::TENANT);
        }

        self::assertSame(1, (new DocumentContentFiles($this->pdo))->repair());
        self::assertSame(0, (new DocumentContentFiles($this->pdo))->repair(), 'once');

        $blocks = $this->data($this->show(self::WRITER, $copies['certain']))['blocks'];
        foreach (['one', 'two'] as $i => $name) {
            self::assertSame(self::PNG . 'certain' . $name, $this->fileContent(self::WRITER, $copies['certain'], self::fileIn((string) $blocks[$i]['src']))->getBody());
        }
        self::assertSame($old['not certain'], array_column($this->data($this->show(self::WRITER, $copies['not certain']))['blocks'], 'src'));
        $this->clean('+31 days');
        self::assertCount(4, $this->column('SELECT id FROM stored_files'), 'a file nobody set aside is never deleted');
    }

    /** What a plugin keeps is its own, so its name, address or number of a file is enough to keep the file. */
    public function testAFileAPluginMayUseStays(): void
    {
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('CREATE TABLE learnco_lessons (id INTEGER PRIMARY KEY, body TEXT, cover_file INTEGER, attachments JSON)');
        $keep = $documents = [];
        foreach (['name', 'address', 'number', 'list', 'none'] as $how) {
            $id = $this->idOf($this->create(self::WRITER, ['kind' => 'note']));
            $url = (string) $this->data($this->upload(self::WRITER, $id, self::PNG . $how, "{$how}.png", 'image/png'))['url'];
            $file = $this->column("SELECT id FROM stored_files WHERE filename = '{$how}.png'")[0];
            $key = $this->column("SELECT storage_key FROM stored_files WHERE filename = '{$how}.png'")[0];
            $this->pdo->prepare('INSERT INTO learnco_lessons (id, body, cover_file, attachments) VALUES (?, ?, ?, ?)')->execute([
                $id,
                match ($how) {
                    'name' => (string) $key,
                    'address' => (string) json_encode(['picture' => $url]),
                    default => '',
                },
                $how === 'number' ? (int) $file : null,
                $how === 'list' ? (string) json_encode([(int) $file]) : null,
            ]);
            $documents[] = $id;
            $keep[] = "{$how}.png";
        }
        // Only now: SQLite gives the number of a deleted document to the next one.
        foreach ($documents as $id) {
            $this->remove(self::WRITER, $id);
        }
        self::assertSame(['used_again' => 0, 'deleted' => 1, 'kept' => 4], $this->clean('+31 days'));
        self::assertSame(array_slice($keep, 0, 4), $this->column('SELECT filename FROM stored_files ORDER BY id'));
    }

    /** @param list<array<string, mixed>> $blocks */
    private function olderCopy(array $blocks): int
    {
        return (new DocumentSourceRepository($this->pdo))->create(self::TENANT, [
            'kind' => 'note', 'title' => 'Copy', 'lang' => 'en', 'default_view' => 'page', 'blocks' => $blocks, 'created_by' => self::WRITER,
        ]);
    }

    private function remove(int $userId, int $id): void
    {
        self::assertSame(204, $this->handler->delete($this->request('DELETE', '/api/document-sources/' . $id, $userId), ['id' => (string) $id])->getStatusCode());
    }

    /** @return array{used_again: int, deleted: int, kept: int} */
    private function clean(string $when): array
    {
        return (new UnusedFiles($this->pdo, new LocalStorageDriver($this->storageRoot)))->clean(new \DateTimeImmutable($when));
    }

    /** @return list<mixed> */
    private function setAside(): array
    {
        return $this->column('SELECT filename FROM stored_files WHERE unused_since IS NOT NULL ORDER BY id');
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return array_values($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private static function fileIn(string $address): int
    {
        self::assertSame(1, preg_match('#/files/(\d+)/content$#', $address, $m));

        return (int) ($m[1] ?? 0);
    }

    // ── the public name (#1627) ─────────────────────────────────────────────

    /**
     * What kind of document a template makes, for strangers on the public check.
     * Words strangers read, so saving them is a publish action, as numbering is.
     */
    public function testAPublicNameIsSavedTrimmedAndClearedByWhoMayPublish(): void
    {
        $id = $this->idOf($this->create(self::OWNER, ['kind' => 'template', 'title' => 'Handover for Example Bakery']));
        self::assertNull($this->data($this->show(self::OWNER, $id))['public_name'], 'none until somebody writes one');

        $saved = $this->audience(self::OWNER, $id, ['public_name' => "  Handover 
 certificate  "]);
        self::assertSame(200, $saved->getStatusCode(), $saved->getBody());
        self::assertSame('Handover certificate', $this->data($saved)['public_name'], 'one line, trimmed');
        self::assertSame('Handover for Example Bakery', $this->data($saved)['title'], 'the title is untouched');

        self::assertNull($this->data($this->audience(self::OWNER, $id, ['public_name' => '   ']))['public_name'], 'empty clears it');
        $this->audience(self::OWNER, $id, ['public_name' => 'Handover certificate']);
        self::assertNull($this->data($this->audience(self::OWNER, $id, ['public_name' => null]))['public_name'], 'null clears it');
    }

    public function testAPublicNameNeedsPublishAndIsBounded(): void
    {
        $id = $this->idOf($this->create(self::WRITER, ['kind' => 'template', 'title' => 'Mine']));

        self::assertSame(403, $this->audience(self::WRITER, $id, ['public_name' => 'Certificate'])->getStatusCode());
        $owned = $this->idOf($this->create(self::OWNER, ['kind' => 'template', 'title' => 'Ours']));
        self::assertSame(422, $this->audience(self::OWNER, $owned, ['public_name' => str_repeat('a', 121)])->getStatusCode());
        self::assertSame(422, $this->audience(self::OWNER, $owned, ['public_name' => ['Certificate']])->getStatusCode());
        self::assertSame(200, $this->audience(self::OWNER, $owned, ['public_name' => str_repeat('a', 120)])->getStatusCode());
        self::assertNull($this->data($this->show(self::WRITER, $id))['public_name'], 'the refused write changed nothing');
    }

    /** Another workspace can neither name nor see the name of this one's template. */
    public function testAPublicNameStaysInItsTenant(): void
    {
        $id = $this->idOf($this->create(self::OWNER, ['kind' => 'template', 'title' => 'Ours', 'scope' => 'tenant']));
        $this->audience(self::OWNER, $id, ['public_name' => 'Handover certificate']);

        self::assertSame(404, $this->audience(self::FOREIGN, $id, ['public_name' => 'Hijacked'], self::OTHER_TENANT)->getStatusCode());
        self::assertSame('Handover certificate', (new DocumentSourceRepository($this->pdo))->publicName($id, self::TENANT));
        self::assertNull((new DocumentSourceRepository($this->pdo))->publicName($id, self::OTHER_TENANT));
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function upload(int $userId, int $id, string $bytes, string $filename, string $type, int $tenant = self::TENANT): Response
    {
        $boundary = '----WhityDocFile' . bin2hex(random_bytes(6));
        $body = "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"file\"; filename=\"{$filename}\"\r\n"
            . "Content-Type: {$type}\r\n\r\n"
            . $bytes
            . "\r\n--{$boundary}--\r\n";
        $req = $this->request('POST', '/api/document-sources/' . $id . '/files', $userId, $body, $tenant, ['Content-Type' => "multipart/form-data; boundary={$boundary}"]);

        return $this->handler->uploadFile($req, ['id' => (string) $id]);
    }

    private function fileContent(int $userId, int $id, int $fileId, int $tenant = self::TENANT): Response
    {
        $path = '/api/document-sources/' . $id . '/files/' . $fileId . '/content';

        return $this->handler->fileContent($this->request('GET', $path, $userId, '', $tenant), ['id' => (string) $id, 'fileId' => (string) $fileId]);
    }

    private function record(int $userId, string $type, string $id, int $tenant = self::TENANT): Response
    {
        return $this->embeds->record($this->request('GET', "/api/document-embeds/records/{$type}/{$id}", $userId, '', $tenant), ['type' => $type, 'id' => $id]);
    }

    private function chart(int $userId, string $key, int $tenant = self::TENANT): Response
    {
        return $this->embeds->chart($this->request('GET', "/api/document-embeds/charts/{$key}", $userId, '', $tenant), ['key' => $key]);
    }

    /** An issued document raised by $userId, as the issuer would write it. */
    private function issue(int $userId, string $title, string $createdAt, int $tenant = self::TENANT): int
    {
        $this->pdo->prepare('INSERT INTO documents (tenant_id, template_name, title, created_by, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$tenant, 'Receipt', $title, $userId, $createdAt]);

        return (int) $this->pdo->lastInsertId();
    }

    private static function header(Response $res, string $name): ?string
    {
        foreach ($res->getHeaders() as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /** The ETag header, whatever case the response normalised its name to. */
    private static function etagOf(Response $res): ?string
    {
        foreach ($res->getHeaders() as $name => $value) {
            if (strcasecmp($name, 'ETag') === 0) {
                return $value;
            }
        }

        return null;
    }

    /** @param array<string, string> $headers */
    private function request(string $method, string $path, int $userId, string $body = '', int $tenant = self::TENANT, array $headers = []): Request
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenant);
        $req = new Request($method, $path, $headers, $body);
        $req->user = (object) ['profile_id' => $userId, 'active_tenant_id' => $tenant];

        return $req;
    }

    /** @param array<string, mixed> $body */
    private function create(int $userId, array $body, int $tenant = self::TENANT): Response
    {
        return $this->handler->create($this->request('POST', '/api/document-sources', $userId, (string) json_encode($body), $tenant));
    }

    /** @param array<string, mixed> $body */
    private function audience(int $userId, int $id, array $body, int $tenant = self::TENANT): Response
    {
        return $this->handler->updateAudience(
            $this->request('PATCH', '/api/document-sources/' . $id, $userId, (string) json_encode((object) $body), $tenant),
            ['id' => (string) $id],
        );
    }

    /** @param array<string, mixed> $body */
    private function copy(int $userId, int $id, array $body, int $tenant = self::TENANT): Response
    {
        return $this->handler->copy(
            $this->request('POST', '/api/document-sources/' . $id . '/copy', $userId, (string) json_encode((object) $body), $tenant),
            ['id' => (string) $id],
        );
    }

    private function drafts(int $userId, int $id, int $tenant = self::TENANT): Response
    {
        return $this->handler->drafts(
            $this->request('POST', '/api/document-sources/' . $id . '/drafts', $userId, '{}', $tenant),
            ['id' => (string) $id],
        );
    }

    private function show(int $userId, int $id, int $tenant = self::TENANT): Response
    {
        return $this->handler->show($this->request('GET', '/api/document-sources/' . $id, $userId, '', $tenant), ['id' => (string) $id]);
    }

    /** @param array<string, mixed> $body */
    private function save(int $userId, int $id, ?string $ifMatch, array $body, int $tenant = self::TENANT): Response
    {
        $headers = $ifMatch !== null ? ['If-Match' => $ifMatch] : [];

        return $this->handler->saveDraft(
            $this->request('PUT', '/api/document-sources/' . $id . '/draft', $userId, (string) json_encode((object) $body), $tenant, $headers),
            ['id' => (string) $id],
        );
    }

    /** @return list<array<string, mixed>> */
    private function list(int $userId, ?string $kind = null, int $tenant = self::TENANT): array
    {
        $path = '/api/document-sources' . ($kind !== null ? '?kind=' . $kind : '');
        $res = $this->handler->list($this->request('GET', $path, $userId, '', $tenant));
        self::assertSame(200, $res->getStatusCode(), $res->getBody());

        return json_decode($res->getBody(), true)['data'];
    }

    /** @return array<string, mixed> */
    private function data(Response $res): array
    {
        $decoded = json_decode($res->getBody(), true);
        self::assertIsArray($decoded, $res->getBody());

        return $decoded['data'];
    }

    private function idOf(Response $res): int
    {
        self::assertSame(201, $res->getStatusCode(), $res->getBody());

        return (int) $this->data($res)['id'];
    }

    private function makeSchema(): PDO
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'a', 'a'), (2, 'b', 'b')");
        $pdo->exec("INSERT OR IGNORE INTO roles (id, name, description, tenant_id, created_at) VALUES (1, 'admin', '', NULL, datetime('now'))");
        $pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES
            (101, 'viewer', '', 1, datetime('now')),
            (102, 'writer', '', 1, datetime('now')),
            (201, 'writer', '', 2, datetime('now'))");
        $this->grant($pdo, 101, 'documents:read');
        $this->grant($pdo, 102, 'documents:read');
        $this->grant($pdo, 102, 'documents:write');
        $this->grant($pdo, 201, 'documents:read');
        $this->grant($pdo, 201, 'documents:write');
        $pdo->exec("
            INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
                (10, 'owner',   'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
                (11, 'viewer',  'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
                (12, 'writer',  'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
                (20, 'foreign', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
        ");
        $pdo->exec("
            INSERT INTO memberships (id, profile_id, tenant_id, role_id, status, created_at) VALUES
                (1000, 10, 1, 1,   'active', datetime('now')),
                (1001, 11, 1, 101, 'active', datetime('now')),
                (1002, 12, 1, 102, 'active', datetime('now')),
                (2000, 20, 2, 201, 'active', datetime('now'))
        ");

        return $pdo;
    }

    private function grant(PDO $pdo, int $roleId, string $permission): void
    {
        $pdo->prepare('INSERT OR IGNORE INTO permissions (name, description, created_at) VALUES (?, ?, NOW())')
            ->execute([$permission, '']);
        $sel = $pdo->prepare('SELECT id FROM permissions WHERE name = ?');
        $sel->execute([$permission]);
        $pid = (int) $sel->fetchColumn();
        $pdo->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission_id, created_at) VALUES (?, ?, NOW())')
            ->execute([$roleId, $pid]);
    }

    private function wrap(PDO $pdo): Database
    {
        $db = Database::withFactory(static fn (): PDO => $pdo);
        $db->setMaxLifetimeSeconds(86400);
        $db->setPingIntervalSeconds(86400);
        $db->forceConnect();

        return $db;
    }
}
