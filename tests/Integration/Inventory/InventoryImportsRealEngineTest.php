<?php

declare(strict_types=1);

namespace Tests\Integration\Inventory;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\Import\InventoryImports;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryRejectedException;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\LocationService;
use Whity\Core\Inventory\ReasonCatalog;
use Whity\Core\Inventory\StockLedger;
use Whity\Core\Inventory\StockOperations;
use Whity\Core\Inventory\UnitCatalog;

/**
 * Importing items and opening stock against the real schema (WHIT-1322,
 * design section 34 §6, register IM.1-IM.8): column suggestions from English
 * and Arabic headings, create and update by SKU without emptying fields,
 * skipped rows with reasons, opening stock at the given cost into a named
 * place, undo for both, refusing an undo once stock has moved, and tenant
 * isolation.
 *
 * Example Bakery (tenant 1), with a Central kitchen and a Shop.
 */
final class InventoryImportsRealEngineTest extends TestCase
{
    private const AMRO = 11;

    private PDO $pdo;
    private InventoryImports $imports;
    private ItemService $items;
    private StockLedger $ledger;
    private int $kitchen;
    private int $shop;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);

        $db = new InventoryDb($this->pdo);
        $workspace = new InventoryWorkspace($db);
        $units = new UnitCatalog($db, $workspace);
        $hooks = new HookManager();
        $this->items = new ItemService($db, $workspace, $units, static fn (int $t): string => 'USD', null, $hooks);
        $this->ledger = new StockLedger($db, $workspace, $this->items, $units, $hooks, new ReasonCatalog($db, $workspace));
        $locations = new LocationService($db, $workspace);
        $this->kitchen = $locations->create(1, ['name' => 'Central kitchen', 'code' => 'CK'])['id'];
        $this->shop = $locations->create(1, ['name' => ['en' => 'Shop', 'ar' => 'المحل']])['id'];
        $operations = new StockOperations($db, $workspace, $this->items, $units, $this->ledger, new ReasonCatalog($db, $workspace), static fn (int $t): array => []);
        $this->imports = new InventoryImports($db, $workspace, $this->items, $this->ledger, static fn (int $t): string => 'USD', null, $operations);
    }

    public function testColumnsAreSuggestedFromEnglishAndArabicHeadings(): void
    {
        $import = $this->upload('items', "رمز الصنف,Item name,الاسم العربي,Selling price,Email\nFLR,Flour,طحين,1.25,x@example.com\n");

        $suggested = array_map(static fn (array $c): ?string => $c['suggestion']['target'] ?? null, $import['columns']);
        self::assertSame(['sku', 'name', 'name_ar', 'sale_price', null], $suggested, 'no contact field is offered for items');
        self::assertSame(1, $import['row_count']);
    }

    public function testItemsAreCreatedAndUpdatedBySkuAndNeverEmptied(): void
    {
        $this->items->create(1, ['name' => 'Sugar', 'sku' => 'SUG', 'sale_price_minor' => 90, 'tax_category' => 'standard'], self::AMRO);

        $import = $this->upload('items', "SKU,Name,Arabic name,Sale price,Tax category,Unit,Barcode\n"
            . "FLR,Flour,طحين,1.25,standard,kg,6251234567890\n"
            . "SUG,,,0.95,,,\n"
            . ",No code,,,,,\n"
            . "FLR,Flour again,,,,,\n"
            . "OIL,Olive oil,,abc,,,\n"
            . "SLT,Salt,,,,box9,\n");
        $checked = $this->imports->check(1, 'items', $import['id'], ['mapping' => ['0' => 'sku', '1' => 'name', '2' => 'name_ar', '3' => 'sale_price', '4' => 'tax_category', '5' => 'unit', '6' => 'barcode']]);

        self::assertSame(['create' => 1, 'update' => 1, 'skip' => 4], array_intersect_key($checked['summary'], ['create' => 0, 'update' => 0, 'skip' => 0]));
        $reasons = [];
        foreach ($checked['summary']['rows'] as $r) {
            if ($r['action'] === 'skip') {
                $reasons[] = $r['reason'];
            }
        }
        self::assertSame(['No SKU', 'Same item as row 2', 'Sale price is not an amount in USD', 'There is no unit "box9"; add it under Units first'], $reasons);
        self::assertNull($this->items->itemIdBySku(1, 'FLR'), 'checking changes nothing');

        $this->imports->run(1, 'items', $import['id'], self::AMRO);
        $flour = $this->items->show(1, (int) $this->items->itemIdBySku(1, 'FLR'));
        self::assertSame(125, $flour['sale_price_minor']);
        self::assertSame('kg', $flour['base_unit']['code'] ?? null);
        $sugar = $this->items->row(1, (int) $this->items->itemIdBySku(1, 'SUG'));
        self::assertSame(95, (int) ($sugar['sale_price_minor'] ?? 0));
        self::assertSame('standard', $sugar['tax_category'] ?? null, 'a blank cell empties nothing');
        self::assertSame('Sugar', $sugar['name'] ?? null);
    }

    /** WHIT-2334: the item screen's choices, as people write them. */
    public function testTheTaxIsReadAsPeopleWriteIt(): void
    {
        $books = new AccountingDb($this->pdo);
        $taxes = new Taxes($books, new AccountingWorkspace($books, static fn (int $t): string => 'USD'));
        $taxes->create(1, ['code' => 'RED-8', 'name' => ['en' => 'Reduced', 'ar' => 'مخفّضة'], 'direction' => 'output', 'rate_bp' => 800, 'category' => 'reduced_8']);
        $added = static fn (string $code, string $name, int $rate): array => $taxes->create(1, ['code' => $code, 'name' => $name, 'direction' => 'output', 'rate_bp' => $rate]);
        $added('BREAD-5', 'Bread', 500);
        $written = [
            'Bread' => 'code:bread-5', '5%' => 'code:bread-5', 'bread-5' => 'code:bread-5', 'code:bread-5' => 'code:bread-5', 'Bread · 5%' => 'code:bread-5',
            '16%' => 'standard', '16' => 'standard', '0.16' => 'standard', '١٦٪' => 'standard', 'Standard' => 'standard', 'sales tax 16%' => 'standard', 'ضريبة المبيعات 16%' => 'standard',
            '8 %' => 'reduced_8', 'REDUCED' => 'reduced_8', 'Reduced · 8%' => 'reduced_8', 'مخفضة' => 'reduced_8', 'reduced_8' => 'reduced_8',
            'No tax' => 'zero', 'zero' => 'zero', '0%' => 'zero', '0' => 'zero', 'بدون ضريبة' => 'zero', 'Zero-rated' => 'zero',
            'Exempt' => 'exempt', 'معفاة' => 'exempt', 'Not set' => '', 'غير محددة' => '', '' => '',
        ];
        $csv = "SKU,Name,Tax\n";
        foreach (array_keys($written) as $i => $tax) {
            $csv .= "T{$i},Cake,{$tax}\n";
        }
        $this->bring($csv);
        $kept = [];
        foreach (array_keys($written) as $i => $tax) {
            $kept[$tax] = $this->items->show(1, (int) $this->items->itemIdBySku(1, 'T' . $i))['tax_category'];
        }
        self::assertSame($written, $kept);
    }

    public function testATaxTheWorkspaceDoesntHaveIsLeftOutAndAnEmptyOneChangesNothing(): void
    {
        foreach (['CAKE' => 'standard', 'TART' => 'standard', 'RING' => 'luxury', 'ROLL' => 'standard'] as $sku => $tax) {
            $this->items->create(1, ['name' => $sku, 'sku' => $sku, 'tax_category' => $tax], self::AMRO);
        }
        $file = "SKU,Name,Tax\nCAKE,Birthday cake,\nTART,Tart,8%\nRING,Ring,luxury\nROLL,ROLL,Not set\nNEW,New,jewels\n";
        $has = fn (string $sku): array => array_values(array_intersect_key($this->items->show(1, (int) $this->items->itemIdBySku(1, $sku)), ['name' => 1, 'tax_category' => 1]));

        $books = new AccountingDb($this->pdo);
        (new Taxes($books, new AccountingWorkspace($books, static fn (int $t): string => 'USD')))->list(1);
        $rows = $this->bring($file)['summary']['rows'];
        $skipped = array_column(array_filter($rows, static fn (array $r): bool => $r['action'] === 'skip'), 'reason', 'row');
        self::assertSame([3, 6], array_keys($skipped), 'the 8% and the jewels');
        self::assertStringContainsString('No single sales tax here fits "8%"', $skipped[3]);
        self::assertSame(
            [['Birthday cake', 'standard'], ['TART', 'standard'], ['Ring', 'luxury'], ['ROLL', '']],
            [$has('CAKE'), $has('TART'), $has('RING'), $has('ROLL')],
            'an old tax nobody has a rate for any more comes back as it was'
        );
        self::assertNull($this->items->itemIdBySku(1, 'NEW'));
    }

    /** WHIT-2334: two taxes that answer to one word are a choice for a person, told apart by their codes. */
    public function testAWordThatFitsTwoTaxesIsLeftOut(): void
    {
        $books = new AccountingDb($this->pdo);
        $taxes = new Taxes($books, new AccountingWorkspace($books, static fn (int $t): string => 'USD'));
        foreach (['SWEET-1' => 'Sweet', 'SWEET_1' => 'Sweet', 'BREAD-5' => 'Bread'] as $code => $name) {
            $taxes->create(1, ['code' => $code, 'name' => $name, 'direction' => 'output', 'rate_bp' => 500]);
        }
        $rows = $this->bring("SKU,Name,Tax\nA,Cake,5%\nB,Cake,Sweet\nC,Cake,SWEET_1\nD,Cake,Bread\n")['summary']['rows'];

        self::assertSame(['skip', 'skip', 'create', 'create'], array_column($rows, 'action'));
        self::assertSame(['code:sweet_1', 'code:bread-5'], array_map(fn (string $sku): string => $this->items->show(1, (int) $this->items->itemIdBySku(1, $sku))['tax_category'], ['C', 'D']));
    }

    /** WHIT-2334: what the Items data feed gives for a rate added in Money settings, which names no category, an import takes. */
    public function testTheDataFeedsTaxOfAnAddedRateComesBackInAnImport(): void
    {
        $books = new AccountingDb($this->pdo);
        $taxes = new Taxes($books, new AccountingWorkspace($books, static fn (int $t): string => 'USD'));
        $rate = $taxes->create(1, ['code' => 'BREAD-5', 'name' => ['en' => 'Bread', 'ar' => 'خبز'], 'direction' => 'output', 'rate_bp' => 500]);
        $this->items->create(1, ['name' => 'Loaf', 'sku' => 'LOAF', 'tax_category' => $rate['category']], self::AMRO);
        $this->items->create(1, ['name' => 'Roll', 'sku' => 'ROLL'], self::AMRO);
        $feed = fn (): array => array_column((new \Whity\Core\Report\Feed\Datasets\ItemsDataset($this->pdo))->page(
            1, self::AMRO, static fn (string $permission, ?int $ou = null): bool => true, static fn (int $ou): bool => true, new \Whity\Core\Report\Feed\FeedQuery()
        )->rows, 'tax_category', 'sku');

        $given = $feed()['LOAF'];
        self::assertSame('code:bread-5', $given);
        $rows = $this->bring("SKU,Name,Tax\nLOAF,Loaf,{$given}\nROLL,Roll,{$given}\n")['summary']['rows'];
        self::assertSame([['skip', 'up_to_date'], ['update', null]], array_map(static fn (array $r): array => [$r['action'], $r['why']['code'] ?? null], $rows), 'the loaf has it already');
        $fed = [$feed()];

        // Archived: the feed still says what the item has, and that item keeps it. Nothing else gets it.
        $taxes->archive(1, $rate['id']);
        $fed[] = $feed();
        $rows = $this->bring("SKU,Name,Tax\nLOAF,White loaf,{$given}\nNEW,Bun,{$given}\n")['summary']['rows'];
        self::assertSame([['update', null], ['skip', 'tax_unknown']], array_map(static fn (array $r): array => [$r['action'], $r['why']['code'] ?? null], $rows));
        self::assertSame('White loaf', $this->items->show(1, (int) $this->items->itemIdBySku(1, 'LOAF'))['name']);
        $fed[] = $feed();
        self::assertSame(array_fill(0, 3, ['LOAF' => $given, 'ROLL' => $given]), $fed, 'taken, archived, brought in again');
    }

    public function testWithoutTaxCodesACategoryIsKeptAsWrittenAndNoBooksAreMade(): void
    {
        $this->bring("SKU,Name,Tax\nA,Cake,reduced_8\nB,Tart,No tax\n");

        self::assertSame(['reduced_8', 'zero'], array_map(fn (string $sku): string => $this->items->show(1, (int) $this->items->itemIdBySku(1, $sku))['tax_category'], ['A', 'B']));
        $books = $this->pdo->query('SELECT COUNT(*) FROM acc_books');
        self::assertNotFalse($books);
        self::assertSame(0, (int) $books->fetchColumn());
    }

    /** WHIT-2066: neither a stored buying price nor one in somebody else's file, and no writing over one unseen. */
    public function testBuyingPricesAreOnlyForThoseWhoSeePurchases(): void
    {
        $item = $this->items->create(1, ['name' => 'Sugar', 'sku' => 'SUG', 'purchase_price_minor' => 90], self::AMRO)['id'];
        $csv = "SKU,Purchase price,Name\nSUG,0.90,Sugar\n,0.77,No code\n";
        $import = $this->upload('items', $csv);
        self::assertSame('purchase_price', $import['columns'][1]['suggestion']['target'] ?? null);
        $prices = ['mapping' => ['0' => 'sku', '1' => 'purchase_price']];
        $this->imports->check(1, 'items', $import['id'], $prices);

        $shown = $this->imports->show(1, 'items', $import['id'], false);
        // Its times have fractions of a second, which can hold "0.90" too.
        self::assertStringNotContainsString('0.90', (string) json_encode(array_diff_key($shown, ['created_at' => 1, 'imported_at' => 1, 'undone_at' => 1, 'undo_until' => 1])));
        self::assertNull($shown['columns'][1]['suggestion']);
        self::assertSame('Purchase price', $shown['columns'][1]['header']);
        self::assertNotContains('purchase_price', array_column($shown['targets'], 'key'));
        $skipped = $this->imports->skippedCsv(1, 'items', $import['id'], false);
        self::assertStringNotContainsString('0.77', $skipped);
        self::assertStringContainsString('No code', $skipped);
        self::assertStringContainsString('0.77', $this->imports->skippedCsv(1, 'items', $import['id']));

        foreach ([
            fn () => $this->imports->check(1, 'items', $import['id'], $prices, false),
            fn () => $this->imports->run(1, 'items', $import['id'], self::AMRO, false),
        ] as $try) {
            try {
                $try();
                self::fail('a buying price came in');
            } catch (InventoryRejectedException $e) {
                self::assertSame(422, $e->status);
                self::assertStringContainsString('Leave that column out', $e->clientMessage);
            }
        }

        $own = $this->imports->upload(1, 'items', self::AMRO, 'items.csv', "SKU,Purchase price,Name\nSUG,0.10,Brown sugar\n", false);
        $this->imports->check(1, 'items', $own['id'], ['mapping' => ['0' => 'sku', '2' => 'name']], false);
        $this->imports->run(1, 'items', $own['id'], self::AMRO, false);
        self::assertSame(['Brown sugar', 90], [$this->items->show(1, $item)['name'], $this->items->show(1, $item)['purchase_price_minor']]);
    }

    public function testUndoArchivesWhatItMadeAndPutsBackWhatItChanged(): void
    {
        $this->items->create(1, ['name' => 'Sugar', 'sku' => 'SUG', 'sale_price_minor' => 90], self::AMRO);
        $import = $this->upload('items', "SKU,Name,Sale price\nFLR,Flour,1.25\nSUG,,0.95\n");
        $this->imports->check(1, 'items', $import['id'], ['mapping' => ['0' => 'sku', '1' => 'name', '2' => 'sale_price']]);
        self::assertTrue($this->imports->run(1, 'items', $import['id'], self::AMRO)['can_undo']);

        $undone = $this->imports->undo(1, 'items', $import['id'], self::AMRO);

        self::assertSame('undone', $undone['status']);
        self::assertNotNull($this->items->row(1, (int) $this->items->itemIdBySku(1, 'FLR'))['archived_at'] ?? null);
        self::assertSame(90, (int) ($this->items->row(1, (int) $this->items->itemIdBySku(1, 'SUG'))['sale_price_minor'] ?? 0));
    }

    public function testUndoLeavesAnItemsPriceSomebodyChangedAfterTheImport(): void
    {
        $sugar = $this->items->create(1, ['name' => 'Sugar', 'sku' => 'SUG', 'sale_price_minor' => 90, 'tax_category' => 'standard'], self::AMRO)['id'];
        $import = $this->upload('items', "SKU,Sale price,Tax category\nSUG,0.95,zero\n");
        $this->imports->check(1, 'items', $import['id'], ['mapping' => ['0' => 'sku', '1' => 'sale_price', '2' => 'tax_category']]);
        $this->imports->run(1, 'items', $import['id'], self::AMRO);
        $this->items->update(1, $sugar, ['sale_price_minor' => 99], self::AMRO);

        $undone = $this->imports->undo(1, 'items', $import['id'], self::AMRO);

        $row = $this->items->row(1, $sugar);
        self::assertSame(99, (int) ($row['sale_price_minor'] ?? 0), 'the newer price stays');
        self::assertSame('standard', $row['tax_category'] ?? null, 'what nobody touched goes back');
        self::assertSame(1, $undone['summary']['kept']['changed']);
        self::assertSame(['Sugar'], array_column($undone['summary']['kept']['rows'], 'name'));
    }

    public function testOpeningStockGoesIntoTheNamedPlaceAtItsCostAndCanBeUndone(): void
    {
        $flour = $this->items->create(1, ['name' => 'Flour', 'sku' => 'FLR', 'unit' => 'kg'], self::AMRO)['variants'][0]['id'];
        $this->items->create(1, ['name' => 'Delivery', 'sku' => 'DLV', 'kind' => 'service'], self::AMRO);

        $import = $this->upload('opening_stock', "SKU,Quantity,Place,Unit cost\nFLR,250,المحل,0.60\nFLR,40,,0.60\nDLV,1,,\nNOPE,3,,\nFLR,5,Garage,\n");
        $checked = $this->imports->check(1, 'opening_stock', $import['id'], [
            'mapping' => ['0' => 'sku', '1' => 'quantity', '2' => 'place', '3' => 'unit_cost'], 'location_id' => $this->kitchen,
        ]);
        self::assertSame(2, $checked['summary']['create']);
        self::assertSame(3, $checked['summary']['skip']);

        $this->imports->run(1, 'opening_stock', $import['id'], self::AMRO);
        self::assertSame(250000, $this->ledger->onHandSteps(1, $flour, $this->shop), 'kg keeps 3 decimals');
        self::assertSame(40000, $this->ledger->onHandSteps(1, $flour, $this->kitchen));

        $this->imports->undo(1, 'opening_stock', $import['id'], self::AMRO);
        self::assertSame(0, $this->ledger->onHandSteps(1, $flour, $this->shop));
        self::assertSame(0, $this->ledger->onHandSteps(1, $flour, $this->kitchen));
    }

    public function testOpeningStockAboveTheApprovalValueIsImportedOnceUnlessUndone(): void
    {
        $this->items->create(1, ['name' => 'Flour', 'sku' => 'FLR', 'unit' => 'kg', 'purchase_price_minor' => 100], self::AMRO);
        $import = function (string $kg): array {
            $import = $this->upload('opening_stock', "SKU,Quantity\nFLR,{$kg}\n");

            return $this->imports->check(1, 'opening_stock', $import['id'], ['mapping' => ['0' => 'sku', '1' => 'quantity'], 'location_id' => $this->kitchen]);
        };
        $first = $import('30');
        self::assertSame(1, $first['summary']['create']);
        $this->imports->run(1, 'opening_stock', $first['id'], self::AMRO);

        self::assertSame(1, $import('30')['summary']['skip'], '$30.00 more is above the value of 25');
        self::assertSame(1, $import('5')['summary']['create'], '$5.00 is not');

        $this->imports->undo(1, 'opening_stock', $first['id'], self::AMRO);
        self::assertSame(1, $import('30')['summary']['create'], 'undone, it can be imported again');
    }

    public function testOpeningStockThatHasMovedCannotBeUndone(): void
    {
        $flour = $this->items->create(1, ['name' => 'Flour', 'sku' => 'FLR', 'unit' => 'kg'], self::AMRO)['variants'][0]['id'];
        $import = $this->upload('opening_stock', "SKU,Quantity\nFLR,10\n");
        $this->imports->check(1, 'opening_stock', $import['id'], ['mapping' => ['0' => 'sku', '1' => 'quantity'], 'location_id' => $this->kitchen]);
        $this->imports->run(1, 'opening_stock', $import['id'], self::AMRO);
        $this->ledger->adjust(1, self::AMRO, 'adjustment', [['variant_id' => $flour, 'location_id' => $this->kitchen, 'change' => '-1']], 'damaged', '', null, null);

        $this->expectException(InventoryRejectedException::class);
        $this->expectExceptionMessage('has moved since');
        $this->imports->undo(1, 'opening_stock', $import['id'], self::AMRO);
    }

    public function testOpeningStockNeedsAPlace(): void
    {
        $import = $this->upload('opening_stock', "SKU,Quantity\nFLR,10\n");

        $this->expectException(InventoryRejectedException::class);
        $this->imports->check(1, 'opening_stock', $import['id'], ['mapping' => ['0' => 'sku', '1' => 'quantity']]);
    }

    public function testAnotherWorkspaceCannotSeeOrRunTheImport(): void
    {
        $import = $this->upload('items', "SKU,Name\nFLR,Flour\n");

        self::assertSame([], $this->imports->recent(2, 'items'));
        $this->expectException(InventoryRejectedException::class);
        $this->imports->show(2, 'items', $import['id']);
    }

    public function testAnImportOfOneKindIsNotFoundAsAnother(): void
    {
        $import = $this->upload('items', "SKU,Name\nFLR,Flour\n");

        $this->expectException(InventoryRejectedException::class);
        $this->imports->show(1, 'opening_stock', $import['id']);
    }

    /**
     * Brings in a file of SKU, name and tax.
     *
     * @return array<string, mixed>
     */
    private function bring(string $csv): array
    {
        $import = $this->upload('items', $csv);
        self::assertSame('tax_category', $import['columns'][2]['suggestion']['target'] ?? null);
        $this->imports->check(1, 'items', $import['id'], ['mapping' => ['0' => 'sku', '1' => 'name', '2' => 'tax_category']]);

        return $this->imports->run(1, 'items', $import['id'], self::AMRO);
    }

    /** @return array<string, mixed> */
    private function upload(string $kind, string $csv): array
    {
        return $this->imports->upload(1, $kind, self::AMRO, $kind . '.csv', $csv);
    }
}
