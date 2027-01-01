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
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\BranchedReports;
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

    private bool $pluginOn = false;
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

    public function testTheF3DatasetsAnswerTheirRows(): void
    {
        $this->issued(41, 100000);
        $this->seedCrm(self::AMRO);
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier) VALUES (45, 1, 'Example Mill', false, true)");
        $bill = $this->invoices->create(1, self::AMRO, ['kind' => 'purchase', 'contact_id' => 45, 'lines' => [['description' => 'Flour', 'unit_price_minor' => 9000, 'ou_id' => 10]]])['invoice'];
        $replaced = array_column($this->rows('BillLines'), 'id');
        $this->invoices->update(1, $bill['id'], ['lines' => [['description' => 'Sugar', 'unit_price_minor' => 4000, 'ou_id' => 10]]]);
        $this->granted = array_merge($this->granted, [
            CorePermissions::BILLS_READ, CorePermissions::DEALS_READ, CorePermissions::LEADS_READ, CorePermissions::CALENDAR_READ,
            CorePermissions::QUOTES_READ, CorePermissions::INVENTORY_READ, CorePermissions::PURCHASES_READ, CorePermissions::USERS_READ,
        ]);

        $bills = $this->rows('Bills');
        self::assertCount(1, $bills);
        self::assertSame('bill', $bills[0]['kind']);
        self::assertSame('Example Mill', $bills[0]['supplier_name']);
        self::assertSame('4.000', $bills[0]['net']);
        $billLines = $this->rows('BillLines');
        self::assertSame(['Sugar'], array_column(array_filter($billLines, static fn (array $r): bool => !$r['deleted']), 'description'));
        self::assertSame($replaced, array_column(array_filter($billLines, static fn (array $r): bool => $r['deleted']), 'id'), 'the replaced lines are answered as deleted');
        self::assertSame([], array_values(array_filter($this->rows('InvoiceLines'), static fn (array $r): bool => in_array($r['id'], $replaced, true))), 'a bill line is never an invoice line');

        $journal = $this->rows('JournalLines');
        self::assertNotSame([], $journal, 'issuing the invoice posted to the ledger');
        self::assertSame('JOD', $journal[0]['currency']);
        $debits = array_sum(array_map('floatval', array_column($journal, 'debit')));
        self::assertEqualsWithDelta($debits, array_sum(array_map('floatval', array_column($journal, 'credit'))), 0.0001, 'the ledger balances');

        $deal = $this->rows('Deals')[0];
        self::assertSame('Feed deal', $deal['title']);
        self::assertSame('Sales', $deal['pipeline_name']);
        self::assertSame('Proposal', $deal['stage_name']);
        self::assertSame('1000.000', $deal['value']);
        self::assertSame('50.00', $deal['chance_percent'], 'the stage\'s chance when the deal has none');
        self::assertSame('500.000', $deal['weighted_value']);
        self::assertSame('Amro Saleh', $deal['owner_name']);
        self::assertSame(['Proposal'], array_column($this->rows('DealMoves'), 'to_stage_name'));
        self::assertSame(['Feed lead'], array_column($this->rows('Leads'), 'lead_name'));
        self::assertArrayNotHasKey('email', $this->rows('Leads')[0], 'a lead\'s contact details stay out of the feed');
        self::assertSame(['Sales'], array_column($this->rows('Pipelines'), 'name'));
        self::assertSame(['50.00'], array_column($this->rows('Stages'), 'chance_percent'));

        $activities = $this->rows('Activities');
        self::assertSame([[7106, false], [7107, true]], array_map(static fn (array $r): array => [$r['id'], $r['deleted']], $activities), 'a deleted activity is answered as deleted');

        $booking = $this->rows('Bookings')[0];
        self::assertSame('Cut', $booking['service_name']);
        self::assertSame('Amro Saleh', $booking['staff_name']);
        self::assertFalse($booking['attended'], 'a no-show');
        self::assertSame('5.000', $booking['price']);
        self::assertArrayNotHasKey('customer_email', $booking);

        self::assertSame(['Q-1'], array_column($this->rows('Quotes'), 'quote_number'));
        $item = $this->rows('Items')[0];
        self::assertSame(['LOAF', 'Loaf', '0.250'], [$item['sku'], $item['item_name'], $item['sale_price']]);
        $this->pdo->exec("UPDATE inv_items SET purchase_price_minor = 120, tax_category = 'zero'");
        self::assertSame('zero', $this->rows('Items')[0]['tax_category'], 'as an import of items takes it');
        self::assertSame('0.120', $this->rows('Items')[0]['purchase_price']);
        $everything = $this->granted;
        $this->granted = [CorePermissions::INVENTORY_READ];
        $clerk = $this->rows('Items')[0];
        self::assertArrayHasKey('purchase_price', $clerk);
        self::assertNull($clerk['purchase_price'], 'a buying price needs purchases:read');
        self::assertSame('0.250', $clerk['sale_price']);
        $this->granted = $everything;
        self::assertSame([[11, 'Amro Saleh']], array_map(static fn (array $r): array => [$r['id'], $r['name']], $this->rows('Staff')));
    }

    public function testSomeoneWhoSeesOnlyTheirOwnDealsReadsOnlyThose(): void
    {
        $this->seedCrm(12);
        $this->pdo->exec(
            "INSERT INTO crm_deals (id, tenant_id, number, title, pipeline_id, stage_id, value_minor, currency, owner_profile_id)
             VALUES (7120, 1, 'D-2', 'My deal', 7101, 7102, 5000, 'JOD', 11)"
        );
        $this->pdo->exec("INSERT INTO crm_leads (id, tenant_id, name, currency, owner_profile_id) VALUES (7121, 1, 'My lead', 'JOD', 11)");
        $this->granted = [CorePermissions::DEALS_READ, CorePermissions::LEADS_READ];
        self::assertCount(2, $this->rows('Deals'), 'everyone sees every deal by default');

        $this->pdo->exec("INSERT INTO tenant_settings (tenant_id, setting_key, value) VALUES (1, 'crm.own_deals_only', 'true')");
        self::assertSame(['My deal'], array_column($this->rows('Deals'), 'title'));
        self::assertSame(1, $this->dataset('Deals')->count(1, self::AMRO, $this->can(), static fn (int $o): bool => true, new FeedQuery()));
        self::assertSame(['My lead'], array_column($this->rows('Leads'), 'lead_name'));
        self::assertSame([], $this->rows('DealMoves'), 'the moves of someone else\'s deal');
        // A deleted row is only its key and when it went (as in F1), whoever reads.
        self::assertSame([], array_values(array_filter($this->rows('Activities'), static fn (array $r): bool => !$r['deleted'])),'the activities of someone else\'s deal');

        $this->granted[] = CorePermissions::DEALS_MANAGE;
        self::assertCount(2, $this->rows('Deals'), 'deals:manage sees everyone\'s');
        self::assertCount(2, $this->rows('Leads'));
    }

    public function testF3FiltersArePushedDownOrRefused(): void
    {
        $this->seedCrm(self::AMRO);
        $this->granted = [CorePermissions::DEALS_READ, CorePermissions::FEED_USE];
        $handler = $this->handler();

        $open = json_decode($handler->entitySet($this->request("/odata/v1/Deals?\$filter=status%20eq%20'open'%20and%20pipeline_id%20eq%207101"), ['set' => 'Deals'])->getBody(), true);
        self::assertSame([7104], array_column($open['value'], 'id'));
        $none = json_decode($handler->entitySet($this->request("/odata/v1/Deals?\$filter=status%20eq%20'won'"), ['set' => 'Deals'])->getBody(), true);
        self::assertSame([], $none['value']);
        self::assertSame(501, $handler->entitySet($this->request("/odata/v1/Deals?\$filter=title%20eq%20'x'"), ['set' => 'Deals'])->getStatusCode());
        self::assertSame(404, $handler->entitySet($this->request('/odata/v1/Bookings'), ['set' => 'Bookings'])->getStatusCode(), 'calendar:read is not held');
    }

    public function testAReportIsInTheFeedFlattenedAndNeedsItsDates(): void
    {
        $reports = new class () implements \Whity\Sdk\Contribute\WorkspaceReports {
            public ?\Whity\Sdk\Accounting\ReportQuery $asked = null;

            public function keys(): array
            {
                return ['sales_by_month'];
            }

            public function label(string $key, string $language): string
            {
                return $language === 'ar' ? 'المبيعات حسب الشهر' : 'Sales by month';
            }

            public function permission(string $key): string
            {
                return CorePermissions::INVOICES_READ;
            }

            public function queryKeys(string $key): array
            {
                return ['from', 'to', 'ou_id'];
            }

            public function sheet(string $key, \Whity\Sdk\Accounting\ReportQuery $query, string $language): \Whity\Sdk\Accounting\ReportSheet
            {
                $this->asked = $query;

                return new \Whity\Sdk\Accounting\ReportSheet('Sales', [
                    ['key' => 'month', 'label' => 'Month', 'type' => 'text'],
                    ['key' => 'total', 'label' => 'Total', 'type' => 'amount'],
                ], [
                    ['month' => 'January', 'total' => '116.000'],
                    ['month' => 'February', 'total' => '58.000'],
                ], 'JOD');
            }
        };
        self::assertSame([], $this->feed->registerReports($reports, 'Report', new BranchedReports(new BranchAccess($this->pdo, static fn (): array => [null]))));
        $this->granted = [CorePermissions::INVOICES_READ, CorePermissions::FEED_USE];
        $handler = $this->handler();

        $service = json_decode($handler->service($this->request('/odata/v1/'))->getBody(), true);
        self::assertContains('ReportSalesByMonth', array_column($service['value'], 'name'));

        $missing = $handler->entitySet($this->request('/odata/v1/ReportSalesByMonth'), ['set' => 'ReportSalesByMonth']);
        self::assertSame(400, $missing->getStatusCode());
        self::assertStringContainsString('from and to', (string) json_decode($missing->getBody(), true)['error']['message']);

        $body = json_decode($handler->entitySet($this->request('/odata/v1/ReportSalesByMonth?from=2026-01-01&to=2026-12-31&$filter=figure%20eq%20%27total%27'), ['set' => 'ReportSalesByMonth'])->getBody(), true);
        self::assertSame([[1, 'January', 116.0, 'JOD', '2026-01-01'], [2, 'February', 58.0, 'JOD', '2026-01-01']], array_map(
            static fn (array $r): array => [$r['line'], $r['row_label'], $r['amount'], $r['currency'], $r['from']],
            $body['value']
        ));
        self::assertSame('2026-12-31', $reports->asked?->to);
        self::assertArrayHasKey('@odata.context', $body);

        $byFilter = $handler->entitySet($this->request('/odata/v1/ReportSalesByMonth?$filter=from%20eq%202026-01-01%20and%20to%20eq%202026-03-31'), ['set' => 'ReportSalesByMonth']);
        self::assertSame(200, $byFilter->getStatusCode());
        self::assertCount(4, json_decode($byFilter->getBody(), true)['value'], 'one row per cell');
        self::assertSame(501, $handler->entitySet($this->request('/odata/v1/ReportSalesByMonth?$filter=from%20ge%202026-01-01%20and%20to%20eq%202026-03-31'), ['set' => 'ReportSalesByMonth'])->getStatusCode());
        self::assertSame(400, $handler->entitySet($this->request('/odata/v1/ReportSalesByMonth?from=2026-01-01&to=2025-01-01'), ['set' => 'ReportSalesByMonth'])->getStatusCode());
    }

    public function testAPluginDatasetIsReadWhileThePluginIsOn(): void
    {
        $rewards = new \Tests\Support\FakeRewardsDataset();
        $first = $rewards->add(1, 'Free coffee', '2026-12-01 09:00:00');
        $rewards->add(1, 'Free cake', '2026-12-02 09:00:00', '3.000');
        $rewards->add(2, 'Other bakery\'s coffee', '2026-12-01 09:00:00');
        $this->pluginOn = true;
        $bad = new class () implements \Whity\Sdk\Feed\Dataset {
            public function name(): string
            {
                return 'Secrets';
            }

            public function label(): array
            {
                return ['en' => 'Secrets', 'ar' => 'أسرار'];
            }

            public function permission(): string
            {
                return 'someone_else:read';
            }

            public function fields(): array
            {
                return [];
            }

            public function rows(\Whity\Sdk\Feed\Request $request): array
            {
                return [];
            }

            public function count(\Whity\Sdk\Feed\Request $request): int
            {
                return 0;
            }
        };
        $refused = $this->feed->registerPlugin(
            'loyalty_plus',
            [$rewards, $bad],
            ['loyalty_plus:read'],
            static fn (string $p): bool => in_array($p, CorePermissions::all(), true),
            function (int $tenantId): bool {
                return $this->pluginOn && $tenantId === 1;
            },
        );
        self::assertCount(1, $refused, 'a dataset gated on another plugin\'s permission is left out');
        self::assertNull($this->feed->get('loyalty_plus_Secrets'));

        $this->granted = [CorePermissions::FEED_USE, 'loyalty_plus:read'];
        $handler = $this->handler(pageSize: 1);
        self::assertSame(['loyalty_plus_Rewards'], array_column(json_decode($handler->service($this->request('/odata/v1/'))->getBody(), true)['value'], 'name'));
        self::assertStringContainsString('Name="loyalty_plus_Rewards"', $handler->metadata($this->request('/odata/v1/$metadata'))->getBody());

        $page = json_decode($handler->entitySet($this->request('/odata/v1/loyalty_plus_Rewards?$count=true'), ['set' => 'loyalty_plus_Rewards'])->getBody(), true);
        self::assertSame(2, $page['@odata.count'], 'only this workspace\'s rows');
        self::assertSame([['id' => $first, 'reward_name' => 'Free coffee', 'contact_id' => 41, 'value' => 1.5, 'currency' => 'JOD', 'handed_at' => '2026-12-01T09:00:00Z', 'updated_at' => '2026-12-01T09:00:00Z', 'deleted' => false]], $page['value']);
        self::assertArrayHasKey('@odata.nextLink', $page);
        $next = json_decode($handler->entitySet($this->request((string) substr($page['@odata.nextLink'], strlen('https://localhost'))), ['set' => 'loyalty_plus_Rewards'])->getBody(), true);
        self::assertSame(['Free cake'], array_column($next['value'], 'reward_name'));

        $changed = json_decode($handler->entitySet($this->request('/odata/v1/loyalty_plus_Rewards?$filter=updated_at%20gt%202026-12-01T12:00:00Z'), ['set' => 'loyalty_plus_Rewards'])->getBody(), true);
        self::assertSame(['Free cake'], array_column($changed['value'], 'reward_name'));
        self::assertSame(501, $handler->entitySet($this->request('/odata/v1/loyalty_plus_Rewards?$filter=value%20gt%201'), ['set' => 'loyalty_plus_Rewards'])->getStatusCode());

        $this->pluginOn = false;
        self::assertSame([], json_decode($handler->service($this->request('/odata/v1/'))->getBody(), true)['value'], 'off in the workspace: not listed');
        self::assertSame(404, $handler->entitySet($this->request('/odata/v1/loyalty_plus_Rewards'), ['set' => 'loyalty_plus_Rewards'])->getStatusCode());
    }

    // ── helpers ────────────────────────────────────────────────────────

    /** A pipeline, a deal owned by someone, its move, a lead, activities, a booking, a quote and an item, in workspace 1. */
    private function seedCrm(int $ownerId): void
    {
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec("INSERT INTO crm_pipelines (id, tenant_id, name, is_default, currency) VALUES (7101, 1, 'Sales', true, 'JOD')");
        $this->pdo->exec("INSERT INTO crm_stages (id, tenant_id, pipeline_id, name, probability_bp) VALUES (7102, 1, 7101, 'Proposal', 5000)");
        $this->pdo->exec("INSERT INTO crm_leads (id, tenant_id, name, email, currency, owner_profile_id) VALUES (7103, 1, 'Feed lead', 'lead@example.com', 'JOD', {$ownerId})");
        $this->pdo->exec(
            "INSERT INTO crm_deals (id, tenant_id, number, title, pipeline_id, stage_id, value_minor, currency, owner_profile_id, contact_id, lead_id)
             VALUES (7104, 1, 'D-1', 'Feed deal', 7101, 7102, 1000000, 'JOD', {$ownerId}, 41, 7103)"
        );
        $this->pdo->exec("INSERT INTO crm_deal_moves (id, tenant_id, deal_id, to_pipeline_id, to_stage_id, to_status, value_minor, currency) VALUES (7105, 1, 7104, 7101, 7102, 'open', 1000000, 'JOD')");
        $this->pdo->exec("INSERT INTO crm_activities (id, tenant_id, kind, deal_id, subject, occurred_at) VALUES (7106, 1, 'call', 7104, 'Feed call', CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO crm_activities (id, tenant_id, kind, deal_id, subject, occurred_at, deleted_at) VALUES (7107, 1, 'note', 7104, 'Feed note', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        \Whity\Core\Report\Feed\FeedDeletions::record($this->pdo, 1, \Whity\Core\Report\Feed\FeedDeletions::ACTIVITIES, [7107]);
        $this->pdo->exec("INSERT INTO calendar_services (id, tenant_id, name, duration_minutes, price_minor, currency) VALUES (7108, 1, '{\"en\":\"Cut\",\"ar\":\"قص\"}', 30, 5000, 'JOD')");
        $this->pdo->exec(
            "INSERT INTO calendar_bookings (id, tenant_id, service_id, profile_id, customer_name, customer_email, starts_at, ends_at, blocks_from, blocks_until, status, source, price_minor, currency, contact_id, attendance)
             VALUES (7109, 1, 7108, 11, 'Example Cafe', 'cafe@example.com', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, 'confirmed', 'staff', 5000, 'JOD', 41, 'no_show')"
        );
        $this->pdo->exec(
            "INSERT INTO sales_quotes (id, tenant_id, number, status, contact_id, valid_until, currency, total_minor, deal_id)
             VALUES (7110, 1, 'Q-1', 'sent', 41, '2027-01-31', 'JOD', 5000, 7104)"
        );
        $this->pdo->exec("INSERT INTO inv_units (id, tenant_id, code, name) VALUES (7111, 1, 'feedpc', 'Piece')");
        $this->pdo->exec("INSERT INTO inv_items (id, tenant_id, name, base_unit_id, sale_price_minor, currency) VALUES (7112, 1, 'Loaf', 7111, 250, 'JOD')");
        $this->pdo->exec("INSERT INTO inv_variants (id, tenant_id, item_id, sku) VALUES (7113, 1, 7112, 'LOAF')");
    }

    /** @return array<string, mixed> */
    private function issued(int $contactId, int $priceMinor): array
    {
        $draft = $this->invoices->create(1, self::AMRO, [
            'contact_id' => $contactId,
            'lines' => [['description' => 'Catering', 'unit_price_minor' => $priceMinor, 'ou_id' => 10]],
        ])['invoice'];

        return $this->invoices->issue(1, $draft['id'], self::AMRO);
    }

    /**
     * @phpstan-impure what they may see changes between reads
     * @return list<array<string, mixed>>
     */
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
