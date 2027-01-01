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
        self::assertSame('item_tax_over', $this->refusal(fn () => $this->quote($line))['code'], 'an archived code is not used, nor is none instead');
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

    /** WHIT-2334: a rate as Money settings adds one, which names no category. */
    public function testARateAddedWithoutACategoryWorksOnEveryDocument(): void
    {
        $this->addRate('GST-8', 800, 'Reduced');
        $this->addRate('BREAD-8', 800, 'Bread');
        $this->addRate('BUY-10', 1000, 'Buying', 'input');
        self::assertSame(
            ['standard' => 'Sales tax 16%', 'code:bread-8' => 'Bread', 'code:gst-8' => 'Reduced', 'exempt' => 'Exempt', 'zero' => 'Zero-rated'],
            array_column($this->items->saleTaxes(1, '2027-01-01'), 'name', 'category'),
            'two at one rate stay two choices'
        );
        self::assertNull($this->items->saleTaxes(2, '2027-01-01')[0] ?? null, 'nobody else sees them');
        $stored = $this->pdo->query("SELECT COUNT(*) FROM acc_tax_codes WHERE category = ''");
        self::assertNotFalse($stored);
        self::assertSame(3, (int) $stored->fetchColumn(), 'worked out when read, as for codes saved before');

        $item = ['variant_id' => $this->item('code:gst-8')];
        self::assertSame([108000, 108000, 108000, 108000], $this->followed($item));
        $invoice = $this->invoice($item);
        self::assertSame([108000, 'GST-8'], [$invoice['total_minor'], $invoice['lines'][0]['tax_code']]);

        self::assertSame('no_tax_code_fits', $this->refusal(fn () => $this->bill($item))['why'], 'no purchase code at 8%, so nothing is reclaimed by guess');
        $this->addRate('BUY-8', 800, 'Buying 8', 'input');
        self::assertSame('BUY-8', $this->bill($item)['lines'][0]['tax_code']);
        $this->addRate('BUY-8B', 800, 'Buying 8 too', 'input');
        self::assertSame('no_tax_code_fits', $this->refusal(fn () => $this->bill($item))['why'], 'two purchase codes at 8% are a choice for a person');
    }

    /** The code it was added with keeps finding it, also once it is given a category. */
    public function testGivingAnAddedRateACategoryLaterKeepsItsItems(): void
    {
        $id = $this->addRate('GST-8', 800, 'Reduced');
        self::assertSame('code:gst-8', $this->taxes->update(1, $id, ['category' => 'code:gst-8'])['category'], 'sent back as it was read');
        $item = ['variant_id' => $this->item('code:gst-8')];
        $this->taxes->update(1, $id, ['category' => 'reduced_8']);

        self::assertSame([108000, 108000], [$this->quote($item)['total_minor'], $this->invoice($item)['total_minor']]);
    }

    /** Archived, ended and not started yet all come to the same. */
    public function testANewLineAsksForATaxOnceTheItemsOwnCantBeUsed(): void
    {
        $codes = ['archived' => $this->addRate('A-8', 800, 'A'), 'ended' => $this->addRate('B-8', 800, 'B'), 'later' => $this->addRate('C-8', 800, 'C')];
        $this->taxes->archive(1, $codes['archived']);
        $this->taxes->update(1, $codes['ended'], ['valid_to' => '2026-12-31']);
        $this->pdo->exec("UPDATE acc_tax_codes SET valid_from = '2027-02-01' WHERE id = " . $codes['later']);
        self::assertSame(
            ['code:a-8' => 'archived', 'code:b-8' => 'ended', 'code:c-8' => 'later'],
            array_filter(array_column($this->items->saleTaxes(1, '2027-01-01', true), 'state', 'category'), static fn (string $s): bool => $s !== 'current')
        );

        foreach (['code:a-8', 'code:b-8', 'code:c-8', ' CODE:A-8 '] as $category) {
            $item = ['variant_id' => $this->item($category)];
            foreach ([fn () => $this->quote($item), fn () => $this->order($item)] as $new) {
                $why = $this->refusal($new);
                self::assertSame(['item_tax_over', 'Wedding cake', 'lines[0]'], [$why['code'], $why['name'], $why['field']]);
            }
            foreach ([fn () => $this->invoice($item), fn () => $this->bill($item)] as $new) {
                $why = $this->refusal($new);
                self::assertSame(['item_tax_over', 'Wedding cake', 1], [$why['why'], $why['name'], $why['line']]);
            }
            self::assertSame([116000, 100000], [$this->quote($item + ['tax_bp' => 1600])['total_minor'], $this->order($item + ['tax_bp' => 0])['total_minor']], 'a tax on the line is taken');
            self::assertSame(116000, $this->invoice($item + ['tax_code' => 'JO-GST-16'])['total_minor']);
        }

        $this->taxes->archive(1, $codes['archived'], false);
        self::assertSame(108000, $this->quote(['variant_id' => $this->item('code:a-8')])['total_minor'], 'restored, it works again');
    }

    public function testNotSetAndNoTaxStayAsTheyWereWhenCodesAreArchived(): void
    {
        foreach ($this->taxes->list(1, ['direction' => 'output']) as $code) {
            $this->taxes->archive(1, $code['id']);
        }
        foreach (['', 'zero'] as $category) {
            $item = ['variant_id' => $this->item($category)];
            self::assertSame([100000, 100000], [$this->quote($item)['total_minor'], $this->order($item)['total_minor']]);
            self::assertSame('no_tax_code_fits', $this->refusal(fn () => $this->invoice($item))['why']);
        }
        self::assertSame('item_tax_over', $this->refusal(fn () => $this->quote(['variant_id' => $this->item('standard')]))['code']);
    }

    /** PostgreSQL puts an empty start first and the others put it last: the choice is the same on each. */
    public function testOfTwoCodesInOneCategoryEveryEngineChoosesTheSame(): void
    {
        $this->taxes->list(1);
        $this->taxes->create(1, ['code' => 'NEW-18', 'name' => 'New', 'direction' => 'output', 'rate_bp' => 1800, 'category' => 'standard', 'valid_from' => '2026-06-01']);
        $item = ['variant_id' => $this->item('standard')];
        self::assertSame([116000, 116000], [$this->quote($item)['total_minor'], $this->invoice($item)['total_minor']]);

        $seeded = (int) array_column($this->taxes->list(1), 'id', 'code')['JO-GST-16'];
        $this->taxes->update(1, $seeded, ['valid_to' => '2026-12-31']);
        self::assertSame([118000, 118000], [$this->quote($item)['total_minor'], $this->invoice($item)['total_minor']]);
    }

    public function testArchivingLeavesItemsOrMovesThisWorkspacesAndChangesNothingSaved(): void
    {
        $this->pdo->exec('UPDATE contacts SET is_supplier = true WHERE id = 41');
        $old = $this->addRate('GST-8', 800, 'Reduced');
        $new = $this->addRate('GST-10', 1000, 'Reduced new');
        $this->addRate('BUY-8', 800, 'Buying', 'input');
        $item = ['variant_id' => $this->item('code:gst-8')];
        $this->item('Code:GST-8');
        $this->item('standard');
        $gone = $this->items->variantForStock(1, $this->item('code:gst-8'));
        self::assertNotNull($gone);
        $this->items->archive(1, (int) $gone['item']['id'], true, self::AMRO);
        $this->items->create(2, ['name' => 'Theirs', 'tax_category' => 'code:gst-8'], null);

        [$quote, $order, $draft, $bill] = [$this->quote($item), $this->order($item), $this->invoice($item), $this->bill($item)];
        $sent = $this->quotes->send(1, $this->quote($item)['id'], self::AMRO)['quote'];
        $issued = $this->invoices->issue(1, $this->invoice($item)['id'], self::AMRO);
        $saved = fn (): array => [
            $this->quotes->get(1, $quote['id'])['total_minor'], $this->quotes->get(1, $sent['id'])['total_minor'], $this->orders->get(1, $order['id'])['total_minor'],
            $this->invoices->get(1, $draft['id'])['total_minor'], $this->invoices->get(1, $issued['id'])['total_minor'], $this->invoices->get(1, $bill['id'])['total_minor'],
        ];
        $before = $saved();
        self::assertSame(array_fill(0, 6, 108000), $before);

        $audit = new class () implements \Whity\Core\Audit\AuditLoggerInterface {
            /** @var list<array{string, array<string, mixed>}> */
            public array $kept = [];

            public function record(string $action, array $context = []): void
            {
                $this->kept[] = [$action, $context];
            }
        };
        $archiving = new \Whity\Core\Accounting\TaxArchiving(new AccountingDb($this->pdo), $this->taxes, $this->items, fn (): \DateTimeImmutable => $this->now, $audit);
        self::assertSame(['items' => 2, 'next' => null], $archiving->use(1, $old), 'not the archived one, nor another workspace\'s');

        foreach ([$old, 999999, (int) array_column($this->taxes->list(1), 'id', 'code')['BUY-8']] as $wrong) {
            self::assertNotSame([], $this->refusal(fn () => $archiving->archive(1, $old, self::AMRO, $wrong)));
        }
        self::assertFalse($this->taxes->get(1, $old)['archived'], 'a refused move archives nothing');

        self::assertSame(0, $archiving->archive(1, $old, self::AMRO)['items_moved'], 'left alone unless asked');
        self::assertSame($before, $saved(), 'archived');
        // Each draft opened and saved as the screen sends it back.
        $this->quotes->update(1, $quote['id'], ['lines' => [$item + ['quantity' => '1', 'price_minor' => 100000, 'tax_bp' => 800]]]);
        $this->orders->update(1, $order['id'], self::AMRO, ['lines' => [$item + ['quantity' => '1', 'price_minor' => 100000, 'tax_bp' => 800]]]);
        foreach ([$draft, $bill] as $document) {
            $this->invoices->update(1, $document['id'], ['lines' => [$item + ['quantity' => '1', 'unit_price_minor' => 100000, 'tax_code' => $document['lines'][0]['tax_code_id']]]]);
        }
        self::assertSame($before, $saved(), 'saved again');
        self::assertSame('tax_code_unusable', $this->refusal(fn () => $this->invoice($item + ['tax_code' => $old]))['why'], 'but a new one can\'t take it');

        $this->taxes->archive(1, $old, false);
        self::assertSame(2, $archiving->archive(1, $old, self::AMRO, $new)['items_moved']);
        self::assertSame($before, $saved());
        self::assertSame(110000, $this->quote($item)['total_minor']);
        $theirs = $this->pdo->query("SELECT COUNT(*) FROM inv_items WHERE tenant_id = 2 AND tax_category = 'code:gst-8'");
        self::assertNotFalse($theirs);
        self::assertSame(1, (int) $theirs->fetchColumn());
        self::assertSame(
            [[0, null], [2, $new]],
            array_map(static fn (array $e): array => [$e[1]['metadata']['items_moved'], $e[1]['metadata']['moved_to_id']], $audit->kept)
        );
    }

    /** Archiving takes accounting:settings (the route); moving items also takes what changing their tax does. */
    public function testMovingItemsNeedsThePermissionToChangeThem(): void
    {
        [$old, $new] = [$this->addRate('GST-8', 800, 'Reduced'), $this->addRate('GST-10', 1000, 'Reduced new')];
        $this->item('code:gst-8');
        $held = ['accounting:settings'];
        $has = static function (int $profile, string $permission, int $tenant) use (&$held): bool {
            return $profile === self::AMRO && $tenant === 1 && in_array($permission, $held, true);
        };
        $handler = new \Whity\Api\AccountingInvoicesApiHandler(
            $this->invoices,
            $this->taxes,
            new \Whity\Core\Settings\SettingsService(new \Whity\Core\Settings\GlobalSettingsRepository($this->pdo), new \Whity\Core\Settings\TenantSettingsRepository($this->pdo)),
            new \Whity\Core\Branch\BranchAccess($this->pdo, static fn (): array => [null]),
            new \Whity\Core\Accounting\TaxArchiving(new AccountingDb($this->pdo), $this->taxes, $this->items, fn (): \DateTimeImmutable => $this->now),
            $has,
        );
        $call = static function (string $method, ?array $body = null) use ($handler, $old): array {
            $request = new \Whity\Core\Request($body === null ? 'GET' : 'POST', '/api/accounting/tax-codes/' . $old, [], $body === null ? '' : (string) json_encode($body));
            $request->user = (object) ['profile_id' => self::AMRO];
            $response = $method === 'count' ? $handler->taxCodeItems($request, ['id' => (string) $old]) : $handler->archiveTaxCode($request, ['id' => (string) $old]);

            return [$response->getStatusCode(), json_decode($response->getBody(), true)['data'] ?? null];
        };
        \Whity\Core\Tenant\TenantContext::setTenantId(1);
        try {
            self::assertSame([200, ['items' => 1, 'next' => null, 'may_move' => false]], $call('count'));
            self::assertSame(403, $call('archive', ['move_items_to' => $new])[0]);
            self::assertFalse($this->taxes->get(1, $old)['archived']);
            self::assertSame(1, count($this->items->idsUnderTax(1, ['code:gst-8'])));

            $held[] = 'inventory:write';
            self::assertTrue($call('count')[1]['may_move']);
            self::assertSame(422, $call('archive', ['move_items_to' => 'GST-10'])[0]);
            [$status, $done] = $call('archive', ['move_items_to' => $new]);
            self::assertSame([200, true, 1], [$status, $done['archived'] ?? null, $done['items_moved'] ?? null]);
            self::assertSame(1, count($this->items->idsUnderTax(1, ['code:gst-10'])));
        } finally {
            \Whity\Core\Tenant\TenantContext::reset();
        }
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

    /** A draft keeps an archived code, and nothing else about the code is let through. */
    public function testADraftMovedPastItsRatesLastDayIsRefusedAsBefore(): void
    {
        $line = ['description' => 'Cake', 'quantity' => '1', 'unit_price_minor' => 100000];
        $id = $this->addRate('GST-8', 800, 'Reduced');
        $purchase = $this->addRate('BUY-8', 800, 'Buying', 'input');
        $archived = $this->invoice($line + ['tax_code' => $id]);
        $this->taxes->update(1, $id, ['valid_to' => '2026-12-31']);
        $draft = $this->invoices->create(1, self::AMRO, ['contact_id' => 41, 'issue_date' => '2026-12-31', 'lines' => [$line + ['tax_code' => $id]]])['invoice'];
        $move = fn (string $date, int $code): array => $this->invoices->update(1, $draft['id'], ['issue_date' => $date, 'payment_terms_days' => 0, 'lines' => [$line + ['tax_code' => $code]]]);

        self::assertSame('tax_code_dates', $this->refusal(fn () => $move('2027-01-02', $id))['why']);
        $this->taxes->archive(1, $id);
        self::assertSame('tax_code_dates', $this->refusal(fn () => $move('2027-01-02', $id))['why'], 'archived as well');
        self::assertSame('tax_code_for_buying', $this->refusal(fn () => $move('2026-12-31', $purchase))['why']);
        self::assertSame(108000, $move('2026-12-30', $id)['total_minor'], 'archived only, on a day it was valid');

        $this->taxes->update(1, $id, ['valid_to' => null]);
        self::assertSame(108000, $this->invoices->update(1, $archived['id'], ['lines' => [$line + ['tax_code' => $id]]])['total_minor'], 'archived, without dates');
    }

    /** Codes may share a category, and then only the first serves it. */
    public function testItemsMoveToTheVeryRateChosen(): void
    {
        $archiving = new \Whity\Core\Accounting\TaxArchiving(new AccountingDb($this->pdo), $this->taxes, $this->items, fn (): \DateTimeImmutable => $this->now);
        $shared = fn (string $code, int $rate, string $category): int => $this->taxes->create(1, ['code' => $code, 'name' => $code, 'direction' => 'output', 'rate_bp' => $rate, 'category' => $category])['id'];
        $ten = $shared('GST-10', 1000, 'shared');
        $twelve = $shared('GST-12', 1200, 'shared');
        $total = fn (array $item): int => $this->quote($item)['total_minor'];
        $invoiced = fn (array $item): int => $this->invoice($item)['total_minor'];
        $category = fn (array $item): string => (string) ($this->items->variantForStock(1, $item['variant_id'])['item']['tax_category'] ?? '');

        foreach ([['A-8', $ten, 110000, 'shared'], ['B-8', $twelve, 112000, 'code:gst-12']] as [$code, $to, $becomes, $held]) {
            $old = $this->addRate($code, 800, $code);
            $item = ['variant_id' => $this->item('code:' . strtolower($code))];
            self::assertSame(1, $archiving->archive(1, $old, self::AMRO, $to)['items_moved']);
            self::assertSame([$becomes, $becomes, $held], [$total($item), $invoiced($item), $category($item)]);
        }

        // To one in the category of the code that is archived.
        $item = ['variant_id' => $this->item('shared')];
        $third = $shared('GST-14', 1400, 'shared');
        $archiving->archive(1, $ten, self::AMRO, $third);
        self::assertSame([114000, 114000], [$total($item), $invoiced($item)]);
    }

    /** A plugin's order is refused too, by the reason and the field the SDK already has. */
    public function testAPluginsOrderForAnItemWhoseTaxIsArchivedIsRefused(): void
    {
        $id = $this->addRate('GST-8', 800, 'Reduced');
        $item = $this->item('code:gst-8');
        $this->taxes->archive(1, $id);
        $plugin = new HostSalesOrders($this->orders, static fn (): bool => true, static fn (): int => 1);
        $take = static fn (array $line): \Whity\Sdk\Sales\SalesOrder => $plugin->create(['contactId' => 41, 'lines' => [$line + ['variantId' => $item, 'quantity' => '1']]], self::AMRO, 'shop:1');

        try {
            $take([]);
            self::fail('It was not refused');
        } catch (\Whity\Sdk\Sales\SalesOrderRefused $e) {
            self::assertSame([\Whity\Sdk\Sales\SalesOrderRefused::INVALID, 'lines[0]'], [$e->reason, $e->field]);
            self::assertStringContainsString('the tax of "Wedding cake" is archived', $e->getMessage());
        }
        self::assertSame(116000, $take(['taxBp' => 1600])->totalMinor, 'with a tax named it is taken, by the same reference');
    }

    private function addRate(string $code, int $rateBp, string $name, string $direction = 'output'): int
    {
        return $this->taxes->create(1, ['code' => $code, 'name' => ['en' => $name], 'direction' => $direction, 'rate_bp' => $rateBp])['id'];
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private function invoice(array $line): array
    {
        return $this->invoices->create(1, self::AMRO, ['contact_id' => 41, 'lines' => [$line + ['quantity' => '1']]])['invoice'];
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private function bill(array $line): array
    {
        $this->pdo->exec('UPDATE contacts SET is_supplier = true WHERE id = 41');

        return $this->invoices->create(1, self::AMRO, ['kind' => 'purchase', 'contact_id' => 41, 'lines' => [$line + ['quantity' => '1', 'unit_price_minor' => 100000]]])['invoice'];
    }

    /** @return array<string, mixed> what a refusal says besides its sentence */
    private function refusal(callable $do): array
    {
        try {
            $do();
        } catch (\Whity\Core\Accounting\AccountingRejectedException | \Whity\Core\Sales\SalesRejectedException $e) {
            return $e->extra;
        }
        self::fail('It was not refused');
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
