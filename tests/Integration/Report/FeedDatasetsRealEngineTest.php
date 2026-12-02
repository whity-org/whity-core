<?php

declare(strict_types=1);

namespace Tests\Integration\Report;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ODataFeedHandler;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\Payments;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedCursor;
use Whity\Core\Report\Feed\FeedDatasetRegistry;
use Whity\Core\Report\Feed\FeedFilter;
use Whity\Core\Report\Feed\FeedQuery;
use Whity\Core\Report\Feed\FeedQueryException;
use Whity\Core\Report\Feed\Keys\FeedAccess;
use Whity\Core\Report\Feed\Keys\FeedGate;
use Whity\Core\Report\Feed\Keys\FeedKeys;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Report\FeedDataset;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\SequenceCounters;
use Whity\Sdk\Contribute\WorkspaceEInvoicing;

/**
 * The data feed's first datasets against the real schema (WHIT-1469, design
 * section 43): money in its currency's decimals, keyset paging with a signed
 * cursor, filters pushed down, deletions answered for 90 days, the service
 * document and `$metadata` filtered by permission, and nothing of another
 * workspace's.
 *
 * Example Bakery is workspace 1, in dinars (3 decimals).
 */
final class FeedDatasetsRealEngineTest extends TestCase
{
    private const AMRO = 11;

    private PDO $pdo;
    private Invoices $invoices;
    private Payments $payments;
    private FeedDatasetRegistry $feed;
    /** @var list<string> */
    private array $granted = [];
    private ?string $secret = null;
    private bool $feedOn = true;
    private int $rowsCounted = 0;
    private ArraySharedStore $store;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier, owner_profile_id) VALUES
             (41, 1, 'Example Cafe', true, false, 11), (44, 1, 'Example Hotel', true, false, NULL), (90, 2, 'Other Cafe', true, false, NULL)"
        );
        $this->pdo->exec(
            "INSERT INTO organizational_units (id, tenant_id, parent_id, name, slug, description, created_at) VALUES
             (10, 1, NULL, 'Amman', 'amman', '', CURRENT_TIMESTAMP), (20, 2, NULL, 'Irbid', 'irbid', '', CURRENT_TIMESTAMP)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);

        $db = new AccountingDb($this->pdo);
        $books = new AccountingWorkspace($db, static fn (int $t): string => 'JOD');
        $periods = new Periods($db, $books);
        $ledger = new Ledger($db, $books, $periods, new SequenceCounters($this->pdo));
        $invDb = new InventoryDb($this->pdo);
        $invWorkspace = new InventoryWorkspace($invDb);
        $units = new UnitCatalog($invDb, $invWorkspace);
        $this->invoices = new Invoices(
            $db,
            $books,
            $ledger,
            new Taxes($db, $books),
            new ItemService($invDb, $invWorkspace, $units, static fn (int $t): string => 'JOD'),
            $units,
            new SequenceCounters($this->pdo),
            static fn (int $t): array => [],
            null,
            static fn (): ?WorkspaceEInvoicing => null,
        );
        $this->payments = new Payments($db, $books, $ledger, $this->invoices, new SequenceCounters($this->pdo));
        $this->feed = FeedDatasetRegistry::core($this->pdo);
        $this->granted = [CorePermissions::INVOICES_READ, CorePermissions::PAYMENTS_READ, CorePermissions::CONTACTS_READ, CorePermissions::ACCOUNTING_READ, CorePermissions::FEED_USE];
        $this->store = new ArraySharedStore();
        $this->pdo->exec("INSERT OR IGNORE INTO roles (id, name, description, tenant_id, created_at) VALUES (1, 'admin', '', NULL, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (11, 1, 1, 'active', 'member', CURRENT_TIMESTAMP)");
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAnInvoiceReadsInItsCurrencysDecimals(): void
    {
        $invoice = $this->issued(41, 100000);
        $rows = $this->rows('Invoices');

        self::assertCount(1, $rows);
        $row = $rows[0];
        self::assertSame($invoice['id'], $row['id']);
        self::assertSame('invoice', $row['kind']);
        self::assertSame('issued', $row['status']);
        self::assertSame('Example Cafe', $row['customer_name']);
        self::assertSame('JOD', $row['currency']);
        self::assertSame('100.000', $row['net']);
        self::assertSame('16.000', $row['tax']);
        self::assertSame('116.000', $row['total']);
        self::assertSame('116.000', $row['balance']);
        self::assertSame(false, $row['deleted']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $row['issue_date']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z$/', (string) $row['updated_at']);

        $lines = $this->rows('InvoiceLines');
        self::assertCount(1, $lines);
        self::assertSame('1.000', $lines[0]['quantity']);
        self::assertSame('100.000', $lines[0]['unit_price']);
        self::assertSame('16.00', $lines[0]['tax_rate_percent']);

        $this->payments->receive(1, self::AMRO, ['contact_id' => 41, 'amount' => '50.000', 'method' => 'cash', 'invoice_id' => $invoice['id']]);
        $payment = $this->rows('Payments')[0];
        self::assertSame('in', $payment['direction']);
        self::assertSame('50.000', $payment['amount']);
        self::assertSame('50.000', $payment['allocated']);
        self::assertSame('66.000', $this->rows('Invoices')[0]['balance']);

        $contact = array_values(array_filter($this->rows('Contacts'), static fn (array $c): bool => $c['id'] === 41))[0];
        self::assertSame('Amro Saleh', $contact['owner_name'], 'a person by name, never by id');
        self::assertTrue($contact['is_customer']);

        self::assertSame(['Amman'], array_column($this->rows('Branches'), 'name'));
        self::assertNotSame([], $this->rows('Accounts'), 'the chart opened with the first invoice');
    }

    public function testPagesFollowTheKeyWithASignedCursor(): void
    {
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->issued(41, 1000 * ($i + 1))['id'];
        }
        $dataset = $this->dataset('Invoices');
        $seen = [];
        $query = new FeedQuery([], false, 2);
        $pages = 0;
        do {
            $page = $dataset->page(1, self::AMRO, $this->can(), static fn (int $ou): bool => true, $query);
            $seen = [...$seen, ...array_column($page->rows, 'id')];
            $query = $query->withAfter($page->next);
            $pages++;
        } while ($page->next !== null && $pages < 10);

        self::assertSame($ids, $seen);
        self::assertSame(3, $pages);

        $cursor = new FeedCursor(str_repeat('k', 40));
        $token = $cursor->sign(1, 'Invoices', 'q', ['k' => 3, 'u' => null], null);
        self::assertSame(['after' => ['k' => 3, 'u' => null], 'remaining' => null], $cursor->open($token, 1, 'Invoices', 'q'));
        foreach ([
            'another workspace' => fn () => $cursor->open($token, 2, 'Invoices', 'q'),
            'another dataset' => fn () => $cursor->open($token, 1, 'Payments', 'q'),
            'another query' => fn () => $cursor->open($token, 1, 'Invoices', 'other'),
            'an edited cursor' => fn () => $cursor->open(str_replace('.', 'x.', $token), 1, 'Invoices', 'q'),
            'another key' => fn () => (new FeedCursor(str_repeat('j', 40)))->open($token, 1, 'Invoices', 'q'),
        ] as $what => $attempt) {
            try {
                $attempt();
                self::fail('A cursor opened for ' . $what);
            } catch (FeedQueryException $e) {
                self::assertSame(400, $e->status);
            }
        }
    }

    public function testFiltersArePushedDownAndCountedByTheSamePredicate(): void
    {
        $this->issued(41, 1000);
        $this->issued(44, 2000);
        $this->invoices->create(1, self::AMRO, ['contact_id' => 41, 'lines' => [['description' => 'Cake', 'unit_price_minor' => 500]]]);
        $dataset = $this->dataset('Invoices');

        $drafts = new FeedQuery([new FeedFilter('status', 'eq', 'draft')]);
        self::assertSame(['draft'], array_column($dataset->page(1, self::AMRO, $this->can(), static fn (int $o): bool => true, $drafts)->rows, 'status'));
        self::assertSame(1, $dataset->count(1, self::AMRO, $this->can(), static fn (int $o): bool => true, $drafts));

        $hotel = new FeedQuery([new FeedFilter('customer_id', 'eq', 44), new FeedFilter('kind', 'eq', 'invoice')]);
        self::assertSame(['Example Hotel'], array_column($dataset->page(1, self::AMRO, $this->can(), static fn (int $o): bool => true, $hotel)->rows, 'customer_name'));

        $future = new FeedQuery([new FeedFilter('updated_at', 'gt', '2999-01-01 00:00:00')]);
        self::assertSame(0, $dataset->count(1, self::AMRO, $this->can(), static fn (int $o): bool => true, $future));
        self::assertSame(3, $dataset->total(1, self::AMRO, $this->can(), static fn (int $o): bool => true));

        $selected = new FeedQuery([], false, 5000, null, null, ['id', 'total']);
        foreach ($dataset->page(1, self::AMRO, $this->can(), static fn (int $o): bool => true, $selected)->rows as $row) {
            self::assertSame(['id', 'total'], array_keys($row));
        }
    }

    public function testDeletedRowsAreAnsweredSoARefreshSeesThem(): void
    {
        $draft = $this->invoices->create(1, self::AMRO, ['contact_id' => 41, 'lines' => [['description' => 'Cake', 'unit_price_minor' => 500]]])['invoice'];
        $before = array_column($this->rows('InvoiceLines'), 'id');
        $this->invoices->update(1, $draft['id'], ['lines' => [['description' => 'Bread', 'unit_price_minor' => 700]]]);

        $lines = $this->rows('InvoiceLines');
        $gone = array_values(array_filter($lines, static fn (array $l): bool => $l['deleted'] === true));
        self::assertSame($before, array_column($gone, 'id'));
        self::assertNull($gone[0]['description']);
        self::assertNotNull($gone[0]['updated_at']);
        self::assertSame(['Bread'], array_column(array_filter($lines, static fn (array $l): bool => $l['deleted'] === false), 'description'));

        $dataset = $this->dataset('InvoiceLines');
        $live = new FeedQuery([new FeedFilter('deleted', 'eq', false)]);
        self::assertSame(1, $dataset->count(1, self::AMRO, $this->can(), static fn (int $o): bool => true, $live));
        $byChange = new FeedQuery([new FeedFilter('updated_at', 'ge', '2000-01-01 00:00:00')], true);
        self::assertSame(2, $dataset->count(1, self::AMRO, $this->can(), static fn (int $o): bool => true, $byChange));
        $byDate = new FeedQuery([new FeedFilter('currency', 'eq', 'JOD')]);
        self::assertSame(1, $dataset->count(1, self::AMRO, $this->can(), static fn (int $o): bool => true, $byDate), 'a deleted row has no currency left to match');

        (new ContactRepository($this->pdo))->delete(1, 44);
        $contacts = $this->rows('Contacts');
        self::assertContains(44, array_column(array_filter($contacts, static fn (array $c): bool => $c['deleted'] === true), 'id'));

        // Past 90 days a deletion is no longer answered.
        $this->pdo->exec("UPDATE feed_deletions SET deleted_at = '2000-01-01 00:00:00' WHERE tenant_id = 1");
        self::assertSame([], array_filter($this->rows('Contacts'), static fn (array $c): bool => $c['deleted'] === true));
    }

    public function testABranchFilterNeedsThePermissionThere(): void
    {
        $dataset = $this->dataset('InvoiceLines');
        $query = new FeedQuery([new FeedFilter('branch_id', 'eq', 20)]);
        $atWorkspaceOnly = static fn (string $permission, ?int $ou = null): bool => $ou === null;
        try {
            $dataset->page(1, self::AMRO, $atWorkspaceOnly, static fn (int $o): bool => false, $query);
            self::fail('Filtered on a branch the caller holds nothing in');
        } catch (FeedQueryException $e) {
            self::assertSame(400, $e->status);
        }
        self::assertSame([], $dataset->page(1, self::AMRO, $this->can(), static fn (int $o): bool => true, $query)->rows);
    }

    public function testAnotherWorkspaceSeesNothing(): void
    {
        $this->issued(41, 1000);
        $this->payments->receive(1, self::AMRO, ['contact_id' => 41, 'amount' => '1.000', 'method' => 'cash']);
        foreach ($this->feed->all() as $dataset) {
            $rows = $dataset->page(2, self::AMRO, $this->can(), static fn (int $o): bool => true, new FeedQuery())->rows;
            foreach ($rows as $row) {
                self::assertNotContains($row['id'], [41, 44, 10], $dataset->entitySet() . ' answered a row of workspace 1 to workspace 2');
            }
            if (in_array($dataset->entitySet(), ['Invoices', 'InvoiceLines', 'Payments', 'Accounts'], true)) {
                self::assertSame([], $rows, $dataset->entitySet() . ' is empty in workspace 2');
            }
        }
    }

    public function testTheHandlerListsOnlyWhatTheCallerMayReadAndPages(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->issued(41, 1000);
        }
        $this->granted = [CorePermissions::INVOICES_READ, CorePermissions::FEED_USE];
        $handler = $this->handler();

        $service = json_decode($handler->service($this->request('/odata/v1/'))->getBody(), true);
        self::assertSame(['Invoices', 'InvoiceLines'], array_column($service['value'], 'name'));
        self::assertSame('https://localhost/odata/v1/$metadata', $service['@odata.context']);

        $metadata = $handler->metadata($this->request('/odata/v1/$metadata'))->getBody();
        $xml = new \DOMDocument();
        self::assertTrue($xml->loadXML($metadata));
        self::assertStringContainsString('Capabilities.FilterRestrictions', $metadata);
        self::assertStringContainsString('Qualifier="ar"', $metadata);
        self::assertStringNotContainsString('Payments', $metadata, 'a dataset the caller cannot read is not described');

        self::assertSame(404, $handler->entitySet($this->request('/odata/v1/Payments'), ['set' => 'Payments'])->getStatusCode());

        $first = $handler->entitySet($this->request('/odata/v1/Invoices?$top=2&$count=true&$select=id,total'), ['set' => 'Invoices']);
        self::assertSame(200, $first->getStatusCode());
        $body = json_decode($first->getBody(), true);
        self::assertSame(3, $body['@odata.count']);
        self::assertCount(2, $body['value']);
        self::assertSame(1.16, $body['value'][0]['total'], 'a decimal is a JSON number unless IEEE754Compatible');
        self::assertArrayNotHasKey('@odata.nextLink', $body, '$top=2 asked for two rows only');

        $paged = json_decode($handler->entitySet($this->request('/odata/v1/Invoices?$orderby=updated_at'), ['set' => 'Invoices'])->getBody(), true);
        self::assertCount(3, $paged['value']);

        foreach ([
            '/odata/v1/Invoices?$skip=2' => 501,
            '/odata/v1/Invoices?$filter=total%20gt%201' => 501,
            "/odata/v1/Invoices?\$filter=status%20eq%20'paid'%20or%20status%20eq%20'draft'" => 501,
            '/odata/v1/Invoices?$filter=nothing%20eq%201' => 400,
            '/odata/v1/Invoices?$orderby=total' => 501,
            '/odata/v1/Invoices?$skiptoken=forged.token' => 400,
        ] as $path => $status) {
            $response = $handler->entitySet($this->request($path), ['set' => 'Invoices']);
            self::assertSame($status, $response->getStatusCode(), $path);
            self::assertIsString(json_decode($response->getBody(), true)['error']['message'] ?? null);
        }

        self::assertSame('3', $handler->count($this->request('/odata/v1/Invoices/$count'), ['set' => 'Invoices'])->getBody());

        $strings = $this->request('/odata/v1/Invoices?$top=1', ['Accept' => 'application/json;IEEE754Compatible=true']);
        self::assertSame('1.160', json_decode($handler->entitySet($strings, ['set' => 'Invoices'])->getBody(), true)['value'][0]['total']);
    }

    public function testTheHandlerFollowsItsOwnNextLink(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->issued(41, 1000);
        }
        $handler = $this->handler(pageSize: 2);
        $ids = [];
        $path = "/odata/v1/Invoices?\$filter=status%20eq%20'issued'";
        for ($guard = 0; $guard < 5 && $path !== null; $guard++) {
            $body = json_decode($handler->entitySet($this->request($path), ['set' => 'Invoices'])->getBody(), true);
            $ids = [...$ids, ...array_column($body['value'], 'id')];
            $next = $body['@odata.nextLink'] ?? null;
            $path = $next === null ? null : (string) substr($next, strlen('https://localhost'));
        }
        self::assertCount(3, $ids);
        self::assertSame($ids, array_values(array_unique($ids)));
    }

    public function testTheFeedCanBeTurnedOffAndNeedsAKey(): void
    {
        $this->secret = null;
        $off = $this->handler(enabled: false);
        self::assertSame(404, $off->service($this->request('/odata/v1/'))->getStatusCode());
        self::assertFalse(ODataFeedHandler::enabledFromEnv(['FEED_ENABLED' => 'false']));
        self::assertTrue(ODataFeedHandler::enabledFromEnv([]));

        $handler = $this->handler();
        $anonymous = new Request('GET', '/odata/v1/', ['Host' => 'localhost', 'X-Forwarded-Proto' => 'https']);
        $refused = $handler->service($anonymous);
        self::assertSame(401, $refused->getStatusCode());
        self::assertStringStartsWith('Basic', (string) ($refused->getHeaders()['www-authenticate'] ?? ''));

        $this->feedOn = false;
        self::assertSame(403, $handler->service($this->request('/odata/v1/'))->getStatusCode(), 'the workspace turned its feed off');
    }

    // ── helpers ────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function issued(int $contactId, int $priceMinor): array
    {
        $draft = $this->invoices->create(1, self::AMRO, [
            'contact_id' => $contactId,
            'lines' => [['description' => 'Catering', 'unit_price_minor' => $priceMinor, 'ou_id' => 10]],
        ])['invoice'];

        return $this->invoices->issue(1, $draft['id'], self::AMRO);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $set): array
    {
        return $this->dataset($set)->page(1, self::AMRO, $this->can(), static fn (int $o): bool => true, new FeedQuery())->rows;
    }

    private function dataset(string $set): FeedDataset
    {
        $dataset = $this->feed->get($set);
        self::assertNotNull($dataset);

        return $dataset;
    }

    /** @return callable(string, int|null=): bool */
    private function can(): callable
    {
        $granted = $this->granted;

        return static fn (string $permission, ?int $ou = null): bool => in_array($permission, $granted, true);
    }

    private function handler(int $pageSize = FeedDataset::MAX_PAGE, bool $enabled = true): ODataFeedHandler
    {
        return new ODataFeedHandler(
            $this->feed,
            new FeedCursor(str_repeat('k', 40)),
            $this->gate($enabled),
            static fn (int $tenant, int $profile): callable => static fn (int $o): bool => true,
            $pageSize,
        );
    }

    private function gate(bool $enabled = true): FeedGate
    {
        $this->secret ??= $this->keys()->create(1, self::AMRO, 'Finance Power BI', null, FeedKeys::EXPIRY_1_YEAR)['secret'];

        return new FeedGate(
            $this->pdo,
            $this->keys(),
            new FeedAccess($this->store, str_repeat('p', 32)),
            fn (int $profile, int $tenant): callable => $this->can(),
            fn (int $tenant): bool => $this->feedOn,
            static fn (int $tenant): string => '2026-12-02',
            static fn (int $tenant): ?array => null,
            function (int $tenant, int $rows): void {
                $this->rowsCounted += $rows;
            },
            null,
            $enabled,
        );
    }

    private function keys(): FeedKeys
    {
        return new FeedKeys($this->pdo);
    }

    /** @param array<string, string> $headers */
    private function request(string $path, array $headers = []): Request
    {
        return new Request('GET', $path, $headers + [
            'Host' => 'localhost',
            'X-Forwarded-Proto' => 'https',
            'Authorization' => 'Basic ' . base64_encode('key:' . (string) $this->secret),
        ]);
    }
}
