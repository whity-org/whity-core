<?php

declare(strict_types=1);

namespace Tests\Integration\Sales;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\Payments;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\LocationService;
use Whity\Core\Inventory\ReasonCatalog;
use Whity\Core\Inventory\Reservations;
use Whity\Core\Inventory\StockLedger;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Sales\HostSalesOrders;
use Whity\Core\Sales\QuoteConversions;
use Whity\Core\Sales\Quotes;
use Whity\Core\Sales\SalesOrders;
use Whity\Core\Sales\SalesRejectedException;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Database\SequenceCounters;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Sales\SalesOrderRefused;

/**
 * Sales orders against the real schema (WHIT-1584, design 31 §3.8): an
 * accepted quote or a direct order becomes an order with lines, the goods are
 * reserved at the place they ship from, delivered in parts with delivery
 * notes, invoiced in parts through core accounting, and the status follows.
 *
 * Example Bakery (tenant 1) sells birthday cakes from the Central kitchen to
 * Example Café, with decorating as a service line.
 */
final class SalesOrdersRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AWSS = 12;

    private PDO $pdo;
    private SalesOrders $orders;
    private StockLedger $ledger;
    private Invoices $invoices;
    private Quotes $quotes;
    private Payments $payments;
    /** What time it is; a test may move it. */
    private \DateTimeImmutable $now;
    private InventoryWorkspace $workspace;
    private int $cake;
    private int $kitchen;
    /** @var list<string> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
                    (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier) VALUES
             (41, 1, 'Example Café', true, false), (42, 1, 'Jordan Flour Mills', false, true), (43, 2, 'Other Café', true, false)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);

        $db = new InventoryDb($this->pdo);
        $this->workspace = new InventoryWorkspace($db);
        $units = new UnitCatalog($db, $this->workspace);
        $hooks = new HookManager();
        foreach ([Events::SALES_ORDER_CREATED, Events::SALES_ORDER_DELIVERED, Events::SALES_ORDER_INVOICED, Events::SALES_ORDER_CANCELLED] as $event) {
            $hooks->listen($event, function (array $data) use ($event): array {
                $this->events[] = $event;

                return $data;
            });
        }
        $items = new ItemService($db, $this->workspace, $units, static fn (int $t): string => 'USD', null, $hooks);
        $this->ledger = new StockLedger($db, $this->workspace, $items, $units, $hooks, new ReasonCatalog($db, $this->workspace));
        $sequences = new SequenceCounters($this->pdo);
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->now = new \DateTimeImmutable('2026-12-10');
        $clock = fn (int $tenantId): \DateTimeImmutable => $this->now;
        $this->orders = new SalesOrders($db, $this->workspace, $items, $units, $this->ledger, new Reservations($db), $sequences, static fn (int $t): string => 'USD', $hooks, $clock);

        $accDb = new AccountingDb($this->pdo);
        $books = new AccountingWorkspace($accDb, static fn (int $t): string => 'USD');
        $accLedger = new Ledger($accDb, $books, new Periods($accDb, $books, $hooks), $sequences, $hooks);
        $this->invoices = new Invoices(
            $accDb, $books, $accLedger, new Taxes($accDb, $books), $items, $units, $sequences,
            static fn (int $t): array => $settings->effective($t), $hooks, null, $clock,
        );
        $this->payments = new Payments($accDb, $books, $accLedger, $this->invoices, $sequences, $hooks, $clock);
        $this->orders->useInvoices($this->invoices);
        $this->quotes = new Quotes(
            $db, $this->workspace, $items, $units, $sequences, new QuoteConversions(),
            static fn (int $t): array => $settings->effective($t), static fn (int $t): string => 'USD', $hooks, null, $clock,
        );

        $this->cake = $items->create(1, [
            'name' => ['en' => 'Birthday cake', 'ar' => 'كعكة عيد ميلاد'], 'unit' => 'pc', 'sku' => 'CAKE-B', 'sale_price_minor' => 4500, 'tax_category' => 'standard',
        ], self::AMRO)['variants'][0]['id'];
        $this->kitchen = (new LocationService($db, $this->workspace))->create(1, ['name' => 'Central kitchen'])['id'];
        $this->ledger->postSteps(1, self::AMRO, [[
            'variant_id' => $this->cake, 'from_location_id' => $this->workspace->virtualId(1, 'found'), 'to_location_id' => $this->kitchen, 'steps' => 10,
        ]], ['source_type' => 'adjustment']);
    }

    public function testADirectOrderReservesTheGoodsAtTheOnlyPlace(): void
    {
        $order = $this->direct();

        self::assertSame('SO-0001', $order['number']);
        self::assertSame('open', $order['status']);
        self::assertSame($this->kitchen, $order['location_id'], 'the workspace\'s only place by default');
        self::assertSame('Example Café', $order['contact_name']);
        self::assertSame(['4', '1.500'], array_column($order['lines'], 'quantity'));
        self::assertSame([true, false], array_column($order['lines'], 'needs_delivery'));
        self::assertSame(['reserved' => '4', 'available' => '6'], array_intersect_key((array) $order['lines'][0]['stock'], ['reserved' => 1, 'available' => 1]));
        self::assertSame(4 * 4500 + 3000, $order['subtotal_minor']);
        self::assertTrue($order['can_change']);
        self::assertSame([Events::SALES_ORDER_CREATED], $this->events);
        self::assertSame(4, $this->reserved());
    }

    public function testWithNoPlaceNothingIsReserved(): void
    {
        $order = $this->orders->create(1, self::AMRO, ['contact_id' => 41, 'location_id' => null, 'lines' => [['variant_id' => $this->cake, 'quantity' => '2']]])['order'];

        self::assertNull($order['location_id']);
        self::assertNull($order['lines'][0]['stock']);
        self::assertSame(0, $this->reserved());
    }

    public function testOnlyACustomerCanOrder(): void
    {
        $this->expectException(SalesRejectedException::class);
        $this->orders->create(1, self::AMRO, ['contact_id' => 42, 'lines' => [['description' => 'Flour', 'price_minor' => 100]]]);
    }

    public function testDeliveredInPartsWithDeliveryNotesAndNeverMoreThanOrdered(): void
    {
        $order = $this->direct();
        $cakeLine = $order['lines'][0]['id'];

        $first = $this->orders->deliver(1, $order['id'], self::AMRO, [['line_id' => $cakeLine, 'quantity' => '1']], 'Back door');
        self::assertSame('DN-0001', $first['delivery']['number']);
        self::assertSame('partly_delivered', $first['order']['status']);
        self::assertSame('1', $first['order']['lines'][0]['delivered']);
        self::assertSame('3', $first['order']['lines'][0]['to_deliver']);
        self::assertSame(9, $this->onHand());
        self::assertSame(3, $this->reserved(), 'the delivered cake no longer holds stock');
        self::assertFalse($first['order']['can_change']);

        try {
            $this->orders->deliver(1, $order['id'], self::AMRO, [['line_id' => $cakeLine, 'quantity' => '4']]);
            self::fail('more than is left to deliver');
        } catch (SalesRejectedException $e) {
            self::assertStringContainsString('more Birthday cake than is left to deliver', $e->clientMessage);
        }

        $rest = $this->orders->deliver(1, $order['id'], self::AMRO);
        self::assertSame('DN-0002', $rest['delivery']['number']);
        self::assertSame('delivered', $rest['order']['status']);
        self::assertCount(2, $rest['order']['deliveries']);
        self::assertSame(6, $this->onHand());
        self::assertSame(0, $this->reserved());
        self::assertSame([Events::SALES_ORDER_CREATED, Events::SALES_ORDER_DELIVERED, Events::SALES_ORDER_DELIVERED], $this->events);
    }

    /**
     * #3466: 1 December, 00:30 in Amman, is still 30 November in UTC. Every paper
     * used to say 30 November, a month too early; now each says 1 December.
     */
    public function testJustAfterMidnightEveryPaperHasTheWorkspacesOwnDay(): void
    {
        $this->now = (new \DateTimeImmutable('2026-11-30 21:30:00', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Amman'));
        $order = $this->direct();
        self::assertSame('2026-12-01', substr((string) $order['order_date'], 0, 10));
        $this->orders->deliver(1, $order['id'], self::AMRO, null, '', '2026-12-01');
        $this->now = $this->now->modify('+1 minute');
        $invoice = $this->orders->invoice(1, $order['id'], self::AMRO)['invoice'];
        self::assertSame('2026-12-01', $invoice['issue_date']);
        $invoice = $this->invoices->issue(1, $invoice['id'], self::AMRO);
        $paid = $this->payments->receive(1, self::AMRO, ['contact_id' => 41, 'amount_minor' => $invoice['due_minor'], 'method' => 'cash', 'invoice_id' => $invoice['id']])['payment'];
        self::assertSame('2026-12-01', $paid['paid_on']);
    }

    /** Noon today is more than a day ahead there just after midnight, which stock refuses as the future. */
    public function testGoodsGoOutJustAfterMidnightFarEastOfUtc(): void
    {
        $order = $this->direct();
        $this->now = new \DateTimeImmutable('+2 days', new \DateTimeZone('UTC'));
        $this->orders->deliver(1, $order['id'], self::AMRO);
        self::assertSame(6, $this->onHand());

        // A day somebody typed is still refused when it hasn't come.
        $other = $this->direct();
        $this->expectException(SalesRejectedException::class);
        $this->orders->deliver(1, $other['id'], self::AMRO, null, '', $this->now->modify('+1 day')->format('Y-m-d'));
    }

    public function testADeliveryIsMadeOncePerKey(): void
    {
        $order = $this->direct();
        $a = $this->orders->deliver(1, $order['id'], self::AMRO, null, '', null, ['idempotency_key' => 'van-7']);
        $b = $this->orders->deliver(1, $order['id'], self::AMRO, null, '', null, ['idempotency_key' => 'van-7']);

        self::assertFalse($a['repeated']);
        self::assertTrue($b['repeated']);
        self::assertSame($a['delivery']['id'], $b['delivery']['id']);
        self::assertSame(6, $this->onHand());
    }

    public function testInvoicedInPartsAndACancelledInvoiceGivesItsLinesBack(): void
    {
        $order = $this->direct();
        $cakeLine = $order['lines'][0]['id'];

        $service = $this->orders->invoice(1, $order['id'], self::AMRO);
        self::assertSame('draft', $service['invoice']['status']);
        self::assertSame(['0', '1.500'], array_column($service['order']['lines'], 'invoiced'), 'only what is delivered, and the service line at once');
        self::assertSame('open', $service['order']['status']);

        $this->orders->deliver(1, $order['id'], self::AMRO, [['line_id' => $cakeLine, 'quantity' => '2']]);
        $two = $this->orders->invoice(1, $order['id'], self::AMRO);
        self::assertSame('2', $two['order']['lines'][0]['invoiced']);
        self::assertCount(2, $two['order']['invoices']);

        try {
            $this->orders->invoice(1, $order['id'], self::AMRO);
            self::fail('nothing delivered is left to invoice');
        } catch (SalesRejectedException $e) {
            self::assertSame(409, $e->status);
        }
        try {
            $this->orders->invoice(1, $order['id'], self::AMRO, [['line_id' => $cakeLine, 'quantity' => '3']]);
            self::fail('more than ordered');
        } catch (SalesRejectedException $e) {
            self::assertStringContainsString('than is left to invoice', $e->clientMessage);
            self::assertSame(['lines[0].quantity', 'over_invoice'], [$e->extra['field'], $e->extra['code']]);
            self::assertNotSame('', $e->extra['name']);
        }

        $this->invoices->cancel(1, (int) $two['invoice']['id'], self::AMRO);
        self::assertSame('0', $this->orders->get(1, $order['id'])['lines'][0]['invoiced'], 'a cancelled invoice gives its quantities back');

        $this->orders->deliver(1, $order['id'], self::AMRO);
        $all = $this->orders->invoice(1, $order['id'], self::AMRO);
        self::assertSame('invoiced', $all['order']['status']);
        self::assertSame('4', $all['order']['lines'][0]['invoiced']);
        $linked = $this->scalar('SELECT COUNT(*) FROM acc_invoices WHERE sales_order_id = ' . (int) $order['id']);
        self::assertSame(3, (int) $linked);
    }

    /** #3460: the invoice asks for what the order says, or says why it can't. */
    public function testAnOrderIsInvoicedAtItsOwnTaxRate(): void
    {
        foreach ([[1600, 11600], [0, 10000], [800, null]] as [$rate, $total]) {
            $order = $this->orders->create(1, self::AMRO, ['contact_id' => 41, 'lines' => [
                ['description' => 'Decorating', 'quantity' => '1', 'price_minor' => 10000, 'tax_bp' => $rate, 'tax_category' => 'standard'],
            ]])['order'];
            try {
                $made = $this->orders->invoice(1, $order['id'], self::AMRO);
                self::assertSame([$total, $total], [$order['total_minor'], $made['invoice']['total_minor']]);
            } catch (SalesRejectedException $e) {
                self::assertNull($total, $e->getMessage());
                self::assertSame(['tax_rate_unknown', 'Decorating', '8%'], [$e->extra['code'], $e->extra['name'], $e->extra['rate']]);
            }
        }
    }

    public function testAnAcceptedQuoteBecomesAnOrderOnce(): void
    {
        $quote = $this->quotes->create(1, self::AMRO, [
            'contact_id' => 41,
            'lines' => [
                ['variant_id' => $this->cake, 'quantity' => '3', 'tax_bp' => 1600],
                ['description' => 'Decorating, per hour', 'quantity' => '1.5', 'price_minor' => 2000, 'tax_bp' => 1600],
            ],
        ])['quote'];
        $sent = $this->quotes->send(1, $quote['id'], self::AMRO);
        $this->quotes->decide(1, $sent['quote']['id'], true, 'Ahmad Khalil', '', null, true);

        $order = $this->orders->fromQuote(1, $quote['id'], self::AMRO);
        self::assertSame($quote['id'], $order['quote_id']);
        self::assertSame('QUO-0001', $order['quote_number']);
        self::assertSame(['3', '1.500'], array_column($order['lines'], 'quantity'));
        self::assertSame($sent['quote']['total_minor'], $order['total_minor']);
        self::assertSame(3, $this->reserved());

        $again = $this->orders->fromQuote(1, $quote['id'], self::AMRO);
        self::assertSame($order['id'], $again['id'], 'the same order again');
        self::assertCount(1, $this->orders->list(1, ['quote_id' => $quote['id']]));
        self::assertSame(3, $this->reserved(), 'reserved once');
    }

    public function testCancellingReleasesTheStockButNotOnceDeliveryStarted(): void
    {
        $order = $this->direct();
        $cancelled = $this->orders->cancel(1, $order['id'], self::AMRO, 'Party moved');
        self::assertSame('cancelled', $cancelled['status']);
        self::assertSame('Party moved', $cancelled['cancel_reason']);
        self::assertSame(0, $this->reserved());

        $other = $this->direct();
        $this->orders->deliver(1, $other['id'], self::AMRO, [['line_id' => $other['lines'][0]['id'], 'quantity' => '1']]);
        $this->expectException(SalesRejectedException::class);
        $this->orders->cancel(1, $other['id'], self::AMRO);
    }

    /** A screen words these in the reader's language (#3480). */
    public function testARefusalHasAFixedCode(): void
    {
        $order  = $this->direct();
        $line   = $order['lines'][0]['id'];
        $codeOf = static function (callable $change): ?string {
            try {
                $change();
            } catch (SalesRejectedException $e) {
                return $e->extra['code'] ?? null;
            }
            self::fail('This must be refused.');
        };

        self::assertSame('line_gone', $codeOf(fn () => $this->orders->deliver(1, $order['id'], self::AMRO, [['line_id' => 999999, 'quantity' => '1']])));
        self::assertSame('quantity_negative', $codeOf(fn () => $this->orders->deliver(1, $order['id'], self::AMRO, [['line_id' => $line, 'quantity' => '-1']])));
        self::assertSame('nothing_chosen', $codeOf(fn () => $this->orders->deliver(1, $order['id'], self::AMRO, [['line_id' => $line, 'quantity' => '0']])));
        self::assertSame('sales_order_gone', $codeOf(fn () => $this->orders->get(1, 999999)));
        $this->orders->cancel(1, $order['id'], self::AMRO);
        self::assertSame('order_cancelled', $codeOf(fn () => $this->orders->deliver(1, $order['id'], self::AMRO)));
        self::assertSame('order_cancelled', $codeOf(fn () => $this->orders->cancel(1, $order['id'], self::AMRO)));
    }

    public function testAnotherWorkspaceSeesNothing(): void
    {
        $order = $this->direct();

        self::assertSame([], $this->orders->list(2));
        try {
            $this->orders->get(2, $order['id']);
            self::fail('another workspace\'s order');
        } catch (SalesRejectedException $e) {
            self::assertSame(404, $e->status);
        }
        $this->expectException(SalesRejectedException::class);
        $this->orders->create(2, self::AMRO, ['contact_id' => 41, 'lines' => [['description' => 'Cake', 'price_minor' => 100]]]);
    }

    public function testListsByStatusWithProgress(): void
    {
        $a = $this->direct();
        $this->direct();
        $this->orders->deliver(1, $a['id'], self::AMRO, [['line_id' => $a['lines'][0]['id'], 'quantity' => '2']]);

        $partly = $this->orders->list(1, ['status' => 'partly_delivered']);
        self::assertCount(1, $partly);
        self::assertSame(50, $partly[0]['delivered_percent']);
        self::assertSame(2, $partly[0]['line_count']);
        self::assertCount(2, $this->orders->list(1, ['contact_id' => 41]));
    }

    public function testTwoPluginsWithOneReferenceEachGetTheirOwnOrder(): void
    {
        $container = new HostSalesOrders($this->orders, static fn (): bool => true, static fn (): int => 1);
        $shop = $container->forPlugin('webshop');
        $till = $container->forPlugin('till');
        $data = ['contactId' => 41, 'lines' => [['description' => 'Gift box', 'priceMinor' => 1500]]];

        // Taken the old way, before the plugins changed over.
        $old = $container->create($data, self::AMRO, '1001');
        self::assertNull($old->sourcePlugin);

        $first = $shop->create($data, self::AMRO, '1001');
        $second = $till->create($data, self::AMRO, '1001');
        self::assertFalse($first->repeated);
        self::assertFalse($second->repeated);
        self::assertCount(3, array_unique([$old->id, $first->id, $second->id]));
        self::assertSame(['webshop', 'till'], [$first->sourcePlugin, $second->sourcePlugin]);

        self::assertSame($first->id, $shop->create($data, self::AMRO, '1001')->id);
        self::assertSame($second->id, $till->create($data, self::AMRO, '1001')->id);
        self::assertSame($old->id, $container->create($data, self::AMRO, '1001')->id, 'a retry the old way still finds its order');
        self::assertSame($old->id, $container->create($data, self::AMRO, ' 1001 ')->id);

        // The longest name and reference still fit.
        $long = $container->forPlugin(str_repeat('p', 80));
        $made = $long->create($data, self::AMRO, str_repeat('r', 100));
        self::assertSame($made->id, $long->create($data, self::AMRO, str_repeat('r', 100))->id);
    }

    public function testTheContextGivesEachPluginItsOwnReferences(): void
    {
        $saved = $GLOBALS['whity_services'] ?? [];
        \Whity\register_service(\Whity\Sdk\Sales\SalesOrders::class, new HostSalesOrders($this->orders, static fn (): bool => true, static fn (): int => 1));
        try {
            $taken = [];
            foreach (['Reference Shop', 'Reference Till'] as $name) {
                // Its own code may answer any name; the one it was loaded under counts.
                $plugin = $this->createStub(\Whity\Sdk\PluginInterface::class);
                $plugin->method('getName')->willReturn('Reference Shop');
                \Whity\Core\Plugin\PluginIdentity::bind($plugin, $name);
                $taken[] = (new \Whity\Core\Plugin\HostPluginContext())->for($plugin)->sales()
                    ->create(['contactId' => 41, 'lines' => [['description' => 'Gift box', 'priceMinor' => 1500]]], self::AMRO, '1001');
            }
        } finally {
            $GLOBALS['whity_services'] = $saved;
        }
        self::assertNotSame($taken[0]->id, $taken[1]->id);
        self::assertNotNull($taken[0]->sourcePlugin);
        self::assertNotSame($taken[0]->sourcePlugin, $taken[1]->sourcePlugin);
    }

    public function testPluginsTakeAnOrderOncePerReferenceAsAPersonWhoMay(): void
    {
        $host = new HostSalesOrders(
            $this->orders,
            static fn (int $profile, string $permission, int $tenant): bool => $profile === self::AMRO && $permission === CorePermissions::SALES_ORDERS_WRITE && $tenant === 1,
            static fn (): int => 1,
        );
        $data = ['contactId' => 41, 'lines' => [['variantId' => $this->cake, 'quantity' => '2'], ['description' => 'Delivery', 'priceMinor' => 500]]];

        $first = $host->create($data, self::AMRO, 'till-981');
        self::assertFalse($first->repeated);
        self::assertSame('SO-0001', $first->number);
        self::assertCount(2, $first->lines);
        self::assertSame('2', $first->lines[0]->quantity);
        self::assertTrue($first->lines[0]->needsDelivery);
        $again = $host->create($data, self::AMRO, 'till-981');
        self::assertTrue($again->repeated);
        self::assertSame($first->id, $again->id);
        self::assertSame(2, $this->reserved());
        self::assertCount(1, $host->list(['contactId' => 41]));
        self::assertNull($host->get(999));

        try {
            $host->create($data, self::AWSS, 'till-982');
            self::fail('Awss may not take orders');
        } catch (SalesOrderRefused $e) {
            self::assertSame(SalesOrderRefused::NOT_ALLOWED, $e->reason);
        }
        try {
            $host->create(['contactId' => 42] + $data, self::AMRO, 'till-983');
            self::fail('a supplier is not a customer');
        } catch (SalesOrderRefused $e) {
            self::assertSame(SalesOrderRefused::INVALID, $e->reason);
        }
        $nowhere = new HostSalesOrders($this->orders, static fn (): bool => true, static fn (): ?int => null);
        $this->expectException(SalesOrderRefused::class);
        $nowhere->list();
    }

    /** @return array<string, mixed> */
    private function direct(): array
    {
        return $this->orders->create(1, self::AMRO, [
            'contact_id' => 41,
            'customer_ref' => 'PO 77',
            'lines' => [
                ['variant_id' => $this->cake, 'quantity' => '4'],
                ['description' => 'Decorating, per hour', 'quantity' => '1.5', 'price_minor' => 2000],
            ],
        ])['order'];
    }

    private function onHand(): int
    {
        return (int) $this->scalar('SELECT COALESCE(SUM(on_hand), 0) FROM inv_levels WHERE tenant_id = 1 AND location_id = ' . $this->kitchen);
    }

    private function reserved(): int
    {
        return (int) $this->scalar('SELECT COALESCE(SUM(reserved), 0) FROM inv_levels WHERE tenant_id = 1 AND location_id = ' . $this->kitchen);
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
