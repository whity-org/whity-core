<?php

declare(strict_types=1);

namespace Tests\Integration\Sales;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\InvoiceQuoteConversion;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\Reservations;
use Whity\Core\Inventory\StockLedger;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Sales\HostSalesOrders;
use Whity\Core\Sales\QuoteConversions;
use Whity\Core\Sales\Quotes;
use Whity\Core\Sales\SalesOrderQuoteConversion;
use Whity\Core\Sales\SalesOrders;
use Whity\Database\SequenceCounters;

/**
 * The tax of a line that names none (#3460): an item's own rate, filled in by
 * the server and carried from the quote to the order and the invoice. A typed
 * 0 is no tax, and what was saved never changes by itself.
 *
 * Example Bakery (tenant 1) works in dinars, three decimals: 100000 is 100.000.
 */
final class ItemTaxRealEngineTest extends TestCase
{
    private const AMRO = 11;

    private PDO $pdo;
    private ItemService $items;
    private Taxes $taxes;
    private Invoices $invoices;
    private Quotes $quotes;
    private SalesOrders $orders;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier) VALUES (41, 1, 'Example Café', true, false)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $jod = static fn (int $tenantId): string => 'JOD';
        $one = static fn (): int => 1;
        $none = static fn (int $tenantId): array => [];
        $this->now = new \DateTimeImmutable('2027-01-01');
        $clock = fn (int $tenantId): \DateTimeImmutable => $this->now;
        $sequences = new SequenceCounters($this->pdo);

        $db = new InventoryDb($this->pdo);
        $workspace = new InventoryWorkspace($db);
        $units = new UnitCatalog($db, $workspace);
        $this->items = new ItemService($db, $workspace, $units, $jod);

        $accounting = new AccountingDb($this->pdo);
        $books = new AccountingWorkspace($accounting, $jod);
        $this->taxes = new Taxes($accounting, $books);
        $this->invoices = new Invoices(
            $accounting, $books, new Ledger($accounting, $books, new Periods($accounting, $books), $sequences),
            $this->taxes, $this->items, $units, $sequences, $none, null, null, $clock,
        );
        $this->orders = new SalesOrders(
            $db, $workspace, $this->items, $units, new StockLedger($db, $workspace, $this->items, $units),
            new Reservations($db), $sequences, $jod, null, $clock,
        );
        $this->orders->useInvoices($this->invoices);
        $conversions = new QuoteConversions();
        $conversions->register(new SalesOrderQuoteConversion($this->orders, $one));
        $conversions->register(new InvoiceQuoteConversion($this->invoices, $units, $one));
        $this->quotes = new Quotes($db, $workspace, $this->items, $units, $sequences, $conversions, $none, $jod, null, null, $clock);
    }

    /** The worked example: what the customer sees is what the order and both invoices say. */
    public function testTheItemsOwnTaxGoesFromTheQuoteToTheOrderAndTheInvoice(): void
    {
        $this->taxes->list(1); // The workspace has books, so it has tax codes.
        $taxed = ['variant_id' => $this->item('standard')];

        self::assertSame([116000, 116000, 116000, 116000], $this->followed($taxed), 'an item at 16%, its tax left empty');
        self::assertSame([116000, 116000, 116000, 116000], $this->followed($taxed + ['tax_bp' => null]), 'null is left empty too');
        self::assertSame([100000, 100000, 100000, 100000], $this->followed($taxed + ['tax_bp' => 0]), 'the same item with a typed 0');
        self::assertSame([100000, 100000, 100000, 100000], $this->followed(['variant_id' => $this->item('')]), 'an item without a category');
        self::assertSame([100000, 100000, 100000, 100000], $this->followed(['variant_id' => $this->item('luxury')]), 'a category with no code');
        self::assertSame([100000, 100000, 100000, 100000], $this->followed(['description' => 'Decorating', 'price_minor' => 100000]), 'a free line');
        self::assertSame([100000, 100000, 100000, 100000], $this->followed($taxed, true), 'a price that includes its tax stays the price');
        self::assertSame([86207, 13793], $this->split($taxed, true), 'and the tax is taken out of it');
        self::assertSame([100000, 16000], $this->split($taxed, false));
    }

    public function testAWorkspaceWithoutTaxCodesQuotesWithoutTaxAndGetsNoBooksFromIt(): void
    {
        $item = $this->item('standard');
        $quote = $this->quote(['variant_id' => $item]);
        $order = $this->order(['variant_id' => $item]);

        self::assertSame([100000, 100000], [$quote['total_minor'], $order['total_minor']]);
        self::assertSame([null, null], [$quote['lines'][0]['item_tax_bp'], $order['lines'][0]['item_tax_bp']]);
        $books = $this->pdo->query('SELECT COUNT(*) FROM acc_books');
        self::assertNotFalse($books);
        self::assertSame(0, (int) $books->fetchColumn(), 'quoting never opens the books');
        self::assertSame([100000, 100000, 100000, 100000], $this->followed(['variant_id' => $item]), 'no tax on the quote is none on the invoice');
    }

    /** A quote saved with no tax before items filled theirs in, opened to change its notes. */
    public function testAnOldQuoteWithNoTaxStaysWithoutTax(): void
    {
        $this->taxes->list(1);
        $old = $this->quote(['variant_id' => $this->item('standard'), 'tax_bp' => 0]);
        self::assertSame([0, 1600], [$old['lines'][0]['tax_bp'], $old['lines'][0]['item_tax_bp']]);

        $saved = $this->quotes->update(1, $old['id'], ['notes' => 'Call first', 'lines' => $this->asTheScreenSends($old)]);
        self::assertSame(['Call first', 100000], [$saved['notes'], $saved['total_minor']]);
        self::assertSame(100000, $this->quotes->update(1, $old['id'], ['terms' => 'Half on order'])['total_minor'], 'a change without lines keeps them');

        $sent = $this->quotes->send(1, $old['id'], self::AMRO)['quote'];
        self::assertSame(100000, $this->quotes->revise(1, $sent['id'], self::AMRO)['total_minor'], 'a new revision copies the rate');

        $order = $this->order(['variant_id' => $this->item('standard'), 'tax_bp' => 0]);
        $changed = $this->orders->update(1, $order['id'], self::AMRO, ['notes' => 'Call first', 'lines' => $this->asTheScreenSends($order)]);
        self::assertSame(['Call first', 100000], [$changed['notes'], $changed['total_minor']]);
    }

    public function testTheRateIsTheOneValidTodayAndStaysOnceSaved(): void
    {
        $code = $this->taxes->codeFor(1, 'standard', 'output', '2027-01-01');
        self::assertNotNull($code);
        $this->taxes->update(1, $code['id'], ['valid_to' => '2027-01-31']);
        $this->taxes->create(1, ['code' => 'JO-GST-15', 'name' => 'Sales tax 15%', 'direction' => 'output', 'rate_bp' => 1500, 'category' => 'standard', 'valid_from' => '2027-02-01']);
        $line = ['variant_id' => $this->item(' Standard ')];
        $january = $this->quote($line);

        $this->now = new \DateTimeImmutable('2027-02-01');
        self::assertSame([116000, 115000], [$this->quotes->get(1, $january['id'])['total_minor'], $this->quote($line)['total_minor']]);
        self::assertSame(1500, $this->quotes->get(1, $january['id'])['lines'][0]['item_tax_bp']);

        $next = $this->taxes->codeFor(1, 'standard', 'output', '2027-02-01');
        self::assertNotNull($next);
        $this->taxes->archive(1, $next['id']);
        self::assertSame(100000, $this->quote($line)['total_minor'], 'an archived code is not used');
        self::assertSame([], $this->items->saleTaxRates(2, '2027-02-01'), 'another workspace has its own');
    }

    /** WHIT-2334: what the item screen promises beside the choice. */
    public function testChangingAnItemsTaxLeavesWhatIsSavedAndReachesOnlyWhatIsNew(): void
    {
        $this->taxes->list(1);
        $variant = $this->item('standard');
        $of = $this->pdo->query('SELECT item_id FROM inv_variants WHERE id = ' . $variant);
        self::assertNotFalse($of);
        $itemId = (int) $of->fetchColumn();
        $line = ['variant_id' => $variant];
        $invoice = fn (): array => $this->invoices->create(1, self::AMRO, ['contact_id' => 41, 'lines' => [$line + ['quantity' => '1']]])['invoice'];
        [$quote, $order, $draft] = [$this->quote($line), $this->order($line), $invoice()];
        $issued = $this->invoices->issue(1, $invoice()['id'], self::AMRO);
        $saved = fn (): array => [
            $this->quotes->get(1, $quote['id'])['total_minor'],
            $this->orders->get(1, $order['id'])['total_minor'],
            $this->invoices->get(1, $draft['id'])['total_minor'],
            $this->invoices->get(1, $issued['id'])['total_minor'],
        ];
        $new = fn (): array => [$this->quote($line)['total_minor'], $this->order($line)['total_minor'], $invoice()['total_minor']];
        self::assertSame([116000, 116000, 116000, 116000], $saved());

        $this->items->update(1, $itemId, ['tax_category' => Taxes::NO_TAX], self::AMRO);
        self::assertSame([[116000, 116000, 116000, 116000], [100000, 100000, 100000]], [$saved(), $new()], 'No tax');

        $this->items->update(1, $itemId, ['tax_category' => ''], self::AMRO);
        self::assertSame([[116000, 116000, 116000, 116000], [100000, 100000, 116000]], [$saved(), $new()], 'Not set: an invoice written directly is at the standard rate');

        $this->items->update(1, $itemId, ['tax_category' => 'luxury'], self::AMRO);
        self::assertSame([100000, 100000], [$this->quote($line)['total_minor'], $this->order($line)['total_minor']]);
        $this->expectExceptionMessage('no tax code fits');
        $invoice();
    }

    public function testAnOrderAPluginTakesGetsTheItemsTaxUnlessItSaysZero(): void
    {
        $this->taxes->list(1);
        $item = $this->item('standard');
        $plugin = new HostSalesOrders($this->orders, static fn (): bool => true, static fn (): int => 1);
        $take = static fn (array $line, string $ref): int => $plugin->create(
            ['contactId' => 41, 'locationId' => null, 'lines' => [$line + ['variantId' => $item, 'quantity' => '1']]],
            self::AMRO,
            $ref
        )->totalMinor;

        self::assertSame([116000, 100000], [$take([], 'shop:1'), $take(['taxBp' => 0], 'shop:2')]);
    }

    private function item(string $category): int
    {
        return $this->items->create(1, ['name' => 'Wedding cake', 'kind' => 'service', 'sale_price_minor' => 100000, 'tax_category' => $category], self::AMRO)['variants'][0]['id'];
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private function quote(array $line, bool $inclusive = false): array
    {
        return $this->quotes->create(1, self::AMRO, ['contact_id' => 41, 'prices_include_tax' => $inclusive, 'lines' => [$line + ['quantity' => '1']]])['quote'];
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private function order(array $line): array
    {
        return $this->orders->create(1, self::AMRO, ['contact_id' => 41, 'lines' => [$line + ['quantity' => '1']]])['order'];
    }

    /**
     * @param array<string, mixed> $line
     * @return array{int, int} before tax, and the tax
     */
    private function split(array $line, bool $inclusive): array
    {
        $quote = $this->quote($line, $inclusive);

        return [$quote['subtotal_minor'], $quote['tax_minor']];
    }

    /**
     * The totals of a quote, the order made from it, that order's invoice and
     * the invoice made from the quote itself.
     *
     * @param array<string, mixed> $line
     * @return list<int>
     */
    private function followed(array $line, bool $inclusive = false): array
    {
        $id = $this->quotes->send(1, $this->quote($line, $inclusive)['id'], self::AMRO)['quote']['id'];
        $quote = $this->quotes->decide(1, $id, true, 'Ahmad Khalil', '', null, true);
        $order = $this->orders->get(1, $this->quotes->convert(1, $id, 'sales_order', self::AMRO)['target']['id']);
        $invoice = $this->invoices->get(1, $this->quotes->convert(1, $id, 'invoice', self::AMRO)['target']['id']);

        return [$quote['total_minor'], $order['total_minor'], $this->orders->invoice(1, $order['id'], self::AMRO)['invoice']['total_minor'], $invoice['total_minor']];
    }

    /**
     * What the form sends back for lines nobody touched (sales-lines.tsx).
     *
     * @param array<string, mixed> $saved
     * @return list<array<string, mixed>>
     */
    private function asTheScreenSends(array $saved): array
    {
        $sent = [];
        foreach ($saved['lines'] as $line) {
            $sent[] = array_intersect_key($line, array_flip(['variant_id', 'unit', 'description', 'quantity', 'price_minor', 'discount_bp', 'tax_bp']));
        }

        return $sent;
    }
}
