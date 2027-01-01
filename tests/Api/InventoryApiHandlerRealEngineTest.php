<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\InventoryApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\LocationService;
use Whity\Core\Inventory\PurchaseOrders;
use Whity\Core\Inventory\ReasonCatalog;
use Whity\Core\Inventory\ReorderRules;
use Whity\Core\Inventory\StockLedger;
use Whity\Core\Inventory\StockOperations;
use Whity\Core\Inventory\SupplierItems;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\SequenceCounters;
use Whity\OpenAPI\InventoryApiSchemas;

/**
 * The inventory routes (WHIT-1232): what they answer, that each declares the
 * permission the design says, that another workspace's ids answer 404, that
 * and that a repeated adjustment key answers the first result with 200.
 */
final class InventoryApiHandlerRealEngineTest extends TestCase
{
    private PDO $pdo;
    private InventoryApiHandler $handler;

    /** @var \Closure(?RoleChecker): InventoryApiHandler */
    private \Closure $handlerFor;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $db = new InventoryDb($this->pdo);
        $workspace = new InventoryWorkspace($db);
        $units = new UnitCatalog($db, $workspace);
        $items = new ItemService($db, $workspace, $units, static fn (int $t): string => 'JOD');
        $reasons = new ReasonCatalog($db, $workspace);
        $ledger = new StockLedger($db, $workspace, $items, $units, null, $reasons);
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $operations = new StockOperations($db, $workspace, $items, $units, $ledger, $reasons, static fn (int $t): array => $settings->effective($t));
        $suppliers = new SupplierItems($db, $items, $units);
        $purchases = new PurchaseOrders($db, $workspace, $items, $units, $operations, $suppliers, new SequenceCounters($this->pdo), static fn (int $t): array => $settings->effective($t), static fn (int $t): string => 'JOD');
        $this->handlerFor = static fn (?RoleChecker $roles): InventoryApiHandler => new InventoryApiHandler(
            $units,
            $items,
            new LocationService($db, $workspace),
            $ledger,
            $roles,
            $operations,
            $reasons,
            new ReorderRules($db, $items, $ledger),
            $settings,
            $purchases,
            $suppliers,
        );
        $this->handler = ($this->handlerFor)(null);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    private function stored(string $sql): int
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }

    public function testEveryRouteDeclaresTheDesignsPermission(): void
    {
        $byRoute = [];
        foreach (InventoryApiSchemas::routes() as $route) {
            $byRoute[$route['method'] . ' ' . $route['path']] = $route['requiredPermission'];
        }
        self::assertSame('stock:adjust', $byRoute['POST /api/inventory/stock/adjustments']);
        self::assertSame('stock:adjust', $byRoute['POST /api/inventory/stock/batches/{key:[a-f0-9]+}/undo']);
        foreach ($byRoute as $route => $permission) {
            // Design 31 §4.1: reading is inventory:read; each kind of stock
            // change has its own permission (WHIT-1233).
            $expected = match (true) {
                str_starts_with($route, 'GET ') && (str_contains($route, '/purchase-orders') || str_contains($route, '/supplier-items')) => 'purchases:read',
                // Printing an order or a goods received note only issues a
                // copy of what the person can already read (WHIT-1234).
                str_ends_with($route, '/print') => 'purchases:read',
                str_contains($route, '/purchase-orders') => 'purchases:write',
                str_starts_with($route, 'GET ') => 'inventory:read',
                str_contains($route, '/stock/'), str_contains($route, '/adjustments') => 'stock:adjust',
                str_contains($route, '/counts') => 'stock:count',
                str_contains($route, '/transfers') => 'stock:transfer',
                str_contains($route, '/reasons'), str_contains($route, '/settings') => 'inventory:settings',
                default => 'inventory:write',
            };
            self::assertSame($expected, $permission, $route);
        }

        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        foreach (array_keys($byRoute) as $route) {
            [$method, $path] = explode(' ', $route, 2);
            self::assertMatchesRegularExpression(
                '#\$router->register\(\'' . $method . '\',\s+\'' . preg_quote($path, '#') . '\',\s+\[\$inventory(Print|Lot)?Handler, \'\w+\'\],\s+null, null, CorePermissions::(INVENTORY_READ|INVENTORY_WRITE|STOCK_ADJUST|STOCK_COUNT|STOCK_TRANSFER|INVENTORY_SETTINGS|PURCHASES_READ|PURCHASES_WRITE)\);#',
                $index,
                $route . ' is registered with its permission'
            );
        }
    }

    public function testAnItemAndOpeningStockThroughTheRoutes(): void
    {
        TenantContext::setTenantId(1);
        $created = $this->call('createItem', 'POST', '/api/inventory/items', ['name' => 'Butter, 10 kg', 'unit' => 'kg', 'sku' => 'BTR-10', 'sale_price_minor' => 49000]);
        self::assertSame(201, $created['status']);
        self::assertSame('JOD', $created['body']['data']['currency']);
        $variant = $created['body']['data']['variants'][0]['id'];
        $place = $this->call('createLocation', 'POST', '/api/inventory/locations', ['name' => ['en' => 'Abdoun', 'ar' => 'عبدون']])['body']['data']['id'];

        $body = ['kind' => 'opening', 'lines' => [['variant_id' => $variant, 'location_id' => $place, 'change' => '6']], 'idempotency_key' => 'k1'];
        $first = $this->call('adjust', 'POST', '/api/inventory/stock/adjustments', $body);
        $again = $this->call('adjust', 'POST', '/api/inventory/stock/adjustments', $body);
        self::assertSame(201, $first['status']);
        self::assertSame(200, $again['status']);
        self::assertSame($first['body']['data']['batch_key'], $again['body']['data']['batch_key']);

        $levels = $this->call('levels', 'GET', '/api/inventory/stock?item_id=' . $created['body']['data']['id']);
        self::assertSame('6.000', $levels['body']['data'][0]['on_hand']);
        $lookup = $this->call('lookupItem', 'GET', '/api/inventory/items/lookup?code=BTR-10');
        self::assertSame($variant, $lookup['body']['data']['variant_id']);

        $undo = $this->call('undo', 'POST', '/api/inventory/stock/batches/' . $first['body']['data']['batch_key'] . '/undo', [], ['key' => $first['body']['data']['batch_key']]);
        self::assertSame(201, $undo['status']);
        self::assertSame('0.000', $this->call('levels', 'GET', '/api/inventory/stock')['body']['data'][0]['on_hand']);

        $bad = $this->call('adjust', 'POST', '/api/inventory/stock/adjustments', ['kind' => 'adjustment', 'lines' => [['variant_id' => $variant, 'location_id' => $place, 'change' => '-1']]]);
        self::assertSame(422, $bad['status'], 'an adjustment needs a reason');
        self::assertSame('reason_code', $bad['body']['details']['field'] ?? $bad['body']['field'] ?? null);

        TenantContext::reset();
        TenantContext::setTenantId(2);
        self::assertSame(404, $this->call('showItem', 'GET', '/api/inventory/items/' . $created['body']['data']['id'], null, ['id' => (string) $created['body']['data']['id']])['status']);
        self::assertSame(0, $this->call('listItems', 'GET', '/api/inventory/items')['body']['pagination']['total']);
    }

    /** WHIT-2066 */
    public function testABuyingPriceIsForThoseWhoSeePurchases(): void
    {
        TenantContext::setTenantId(1);
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $buyer = ($this->handlerFor)($roles);
        $clerk = $this->handler;

        $this->handler = $buyer;
        $item = $this->call('createItem', 'POST', '/api/inventory/items', [
            'name' => 'Cup', 'unit' => 'pc', 'purchase_price_minor' => 4000,
            'variants' => [['sku' => 'CUP-S', 'options' => ['Size' => 'S'], 'purchase_price_minor' => 3500], ['sku' => 'CUP-L', 'options' => ['Size' => 'L']]],
        ])['body']['data'];
        $params = ['id' => (string) $item['id']];
        $path = '/api/inventory/items/' . $item['id'];
        $prices = static fn (array $i): array => [$i['purchase_price_minor'], ...array_column($i['variants'], 'purchase_price_minor')];
        self::assertSame([4000, 3500, null], $prices($item));

        $this->handler = $clerk;
        $shown = $this->call('showItem', 'GET', $path, null, $params)['body']['data'];
        // Saved back as it was shown, with another name.
        $saved = $this->call('updateItem', 'PATCH', $path, [
            'name' => 'Paper cup', 'purchase_price_minor' => null,
            'variants' => array_map(static fn (array $v): array => ['id' => $v['id'], 'sku' => $v['sku'], 'options' => $v['options'], 'purchase_price_minor' => null], $shown['variants']),
        ], $params);
        self::assertSame(200, $saved['status']);
        foreach ([
            $shown,
            $saved['body']['data'],
            $this->call('listItems', 'GET', '/api/inventory/items')['body']['data'][0],
            $this->call('lookupItem', 'GET', '/api/inventory/items/lookup?code=CUP-S')['body']['data']['item'],
            $this->call('archiveItem', 'POST', $path . '/archive', null, $params)['body']['data'],
            $this->call('restoreItem', 'POST', $path . '/restore', null, $params)['body']['data'],
        ] as $answer) {
            self::assertSame([null, null, null], $prices($answer));
        }

        $this->handler = $buyer;
        $now = $this->call('showItem', 'GET', $path, null, $params)['body']['data'];
        self::assertSame(['Paper cup', 4000, 3500, null], [$now['name'], ...$prices($now)], 'saving without seeing them keeps them');
        $cleared = $this->call('updateItem', 'PATCH', $path, ['purchase_price_minor' => null], $params)['body']['data'];
        self::assertNull($cleared['purchase_price_minor'], 'somebody who sees it may clear it');
    }

    /** #3460: a quote's line shows the item's tax before it is saved, whoever writes it. */
    public function testAnItemSaysTheTaxItIsSoldAtWithoutAccountingPermission(): void
    {
        TenantContext::setTenantId(1);
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(static fn (int $profile, string $permission): bool => str_starts_with($permission, 'inventory:'));
        $this->handler = ($this->handlerFor)($roles);
        $make = fn (string $sku, string $category): array => $this->call('createItem', 'POST', '/api/inventory/items', ['name' => $sku, 'unit' => 'pc', 'sku' => $sku, 'tax_category' => $category])['body']['data'];
        $cake = $make('CAKE', 'standard');
        $make('CUP', '');
        self::assertNull($cake['sale_tax_bp'], 'the workspace has no tax codes yet');
        self::assertSame(0, $this->stored('SELECT COUNT(*) FROM acc_books'), 'and looking at items makes none');

        $books = new \Whity\Core\Accounting\AccountingDb($this->pdo);
        (new \Whity\Core\Accounting\Taxes($books, new \Whity\Core\Accounting\AccountingWorkspace($books, static fn (int $t): string => 'JOD')))->list(1);

        $rates = fn (array $items): array => array_column($items, 'sale_tax_bp', 'name');
        self::assertEquals(['CAKE' => 1600, 'CUP' => null], $rates($this->call('listItems', 'GET', '/api/inventory/items')['body']['data']));
        self::assertSame(1600, $this->call('showItem', 'GET', '/api/inventory/items/' . $cake['id'], null, ['id' => (string) $cake['id']])['body']['data']['sale_tax_bp']);
        self::assertSame(1600, $this->call('lookupItem', 'GET', '/api/inventory/items/lookup?code=CAKE')['body']['data']['item']['sale_tax_bp']);
    }

    /** WHIT-2334: the item form's choices, for somebody with no accounting permission. */
    public function testTheTaxesAnItemCanHaveAreTheWorkspacesOwnAndLookingMakesNoBooks(): void
    {
        $choices = fn (): array => $this->call('taxRates', 'GET', '/api/inventory/tax-rates')['body']['data'];
        TenantContext::setTenantId(1);
        self::assertSame([], $this->call('taxRates', 'GET', '/api/inventory/tax-rates')['body']['data']);
        self::assertSame([0, 0], [$this->stored('SELECT COUNT(*) FROM acc_books'), $this->stored('SELECT COUNT(*) FROM acc_tax_codes')]);

        $books = new \Whity\Core\Accounting\AccountingDb($this->pdo);
        $taxes = new \Whity\Core\Accounting\Taxes($books, new \Whity\Core\Accounting\AccountingWorkspace($books, static fn (int $t): string => 'JOD'));
        $taxes->create(1, ['code' => 'RED-8', 'name' => ['en' => 'Reduced', 'ar' => 'مخفّضة'], 'direction' => 'output', 'rate_bp' => 800, 'category' => 'reduced_8']);
        $taxes->create(1, ['code' => 'OLD', 'name' => 'Old', 'direction' => 'output', 'rate_bp' => 700, 'category' => 'old', 'valid_to' => '2020-01-01']);
        $taxes->create(1, ['code' => 'BUY', 'name' => 'Buying', 'direction' => 'input', 'rate_bp' => 500, 'category' => 'buying']);
        $taxes->create(2, ['code' => 'LUX', 'name' => 'Luxury', 'direction' => 'output', 'rate_bp' => 2500, 'category' => 'luxury']);

        self::assertSame(['standard' => 1600, 'reduced_8' => 800, 'exempt' => 0, 'zero' => 0], array_column($choices(), 'rate_bp', 'category'));
        self::assertSame(['category' => 'reduced_8', 'code' => 'RED-8', 'name' => 'Reduced', 'names' => ['en' => 'Reduced', 'ar' => 'مخفّضة'], 'rate_bp' => 800, 'state' => 'current'], $choices()[1], 'and nothing else from the books');

        TenantContext::reset();
        TenantContext::setTenantId(2);
        self::assertSame(['luxury', 'standard', 'exempt', 'zero'], array_column($choices(), 'category'));
    }

    public function testARateNoTaxAndNotSetAreKeptApart(): void
    {
        TenantContext::setTenantId(1);
        $books = new \Whity\Core\Accounting\AccountingDb($this->pdo);
        (new \Whity\Core\Accounting\Taxes($books, new \Whity\Core\Accounting\AccountingWorkspace($books, static fn (int $t): string => 'JOD')))->list(1);
        $item = $this->call('createItem', 'POST', '/api/inventory/items', ['name' => 'Cake'])['body']['data'];
        $params = ['id' => (string) $item['id']];
        $path = '/api/inventory/items/' . $item['id'];
        self::assertSame(['', null], [$item['tax_category'], $item['sale_tax_bp']], 'a new item is not set');

        foreach ([['standard', 1600], ['zero', 0], ['exempt', 0], ['', null], ['luxury', null]] as [$category, $rate]) {
            $this->call('updateItem', 'PATCH', $path, ['tax_category' => $category], $params);
            $this->call('updateItem', 'PATCH', $path, ['sale_price_minor' => 5000], $params);
            $shown = $this->call('showItem', 'GET', $path, null, $params)['body']['data'];
            self::assertSame([$category, $rate], [$shown['tax_category'], $shown['sale_tax_bp']], 'kept when something else is saved');
        }
    }

    /** The price and the tax are the same route and the same permission. */
    public function testOnlyWhoeverMayChangeThePriceChangesTheTax(): void
    {
        TenantContext::setTenantId(1);
        $item = $this->call('createItem', 'POST', '/api/inventory/items', ['name' => 'Cake', 'sale_price_minor' => 1000, 'tax_category' => 'standard'])['body']['data'];
        $needs = array_column(array_filter(InventoryApiSchemas::routes(), static fn (array $r): bool => $r['method'] === 'PATCH' && $r['path'] === '/api/inventory/items/{id:\d+}'), 'requiredPermission')[0];
        $change = function (array $held, array $body) use ($item, $needs): int {
            $roles = $this->createStub(RoleChecker::class);
            $roles->method('hasPermissionForProfile')->willReturnCallback(static fn (int $profile, string $permission): bool => in_array($permission, $held, true));
            $handler = ($this->handlerFor)($roles);
            $request = new Request('PATCH', '/api/inventory/items/' . $item['id'], ['Content-Type' => 'application/json', 'Authorization' => 'Bearer test'], (string) json_encode($body));
            $request->setAttribute(Request::ATTR_JWT_CLAIMS, ['type' => 'access', 'profile_id' => 11]);

            return (new \Whity\Http\RbacMiddleware($this->createStub(\Whity\Auth\JwtParser::class), $roles))
                ->handle($request, static fn (Request $r) => $handler->updateItem($r, ['id' => (string) $item['id']]), null, $needs)->getStatusCode();
        };
        $stored = fn (): array => array_intersect_key($this->call('showItem', 'GET', '/', null, ['id' => (string) $item['id']])['body']['data'], ['sale_price_minor' => 1, 'tax_category' => 1]);

        $others = ['inventory:read', 'accounting:settings', 'invoices:write', 'quotes:write', 'purchases:write'];
        self::assertSame([403, 403], [$change($others, ['sale_price_minor' => 1]), $change($others, ['tax_category' => 'zero'])]);
        self::assertSame(['sale_price_minor' => 1000, 'tax_category' => 'standard'], $stored());
        self::assertSame(200, $change(['inventory:read', 'inventory:write'], ['sale_price_minor' => 2000, 'tax_category' => 'zero']));
        self::assertSame(['sale_price_minor' => 2000, 'tax_category' => 'zero'], $stored());
    }

    public function testAdjustmentsCountsTransfersAndSettingsThroughTheRoutes(): void
    {
        TenantContext::setTenantId(1);
        $variant = $this->call('createItem', 'POST', '/api/inventory/items', ['name' => 'Butter', 'unit' => 'kg', 'purchase_price_minor' => 4000])['body']['data']['variants'][0]['id'];
        $abdoun = $this->call('createLocation', 'POST', '/api/inventory/locations', ['name' => 'Abdoun'])['body']['data']['id'];
        $sweifieh = $this->call('createLocation', 'POST', '/api/inventory/locations', ['name' => 'Sweifieh'])['body']['data']['id'];
        $this->call('adjust', 'POST', '/api/inventory/stock/adjustments', ['kind' => 'opening', 'lines' => [['variant_id' => $variant, 'location_id' => $abdoun, 'change' => '10']]]);

        // The P1 route now makes an operation, and still answers with the batch.
        $waste = $this->call('adjust', 'POST', '/api/inventory/stock/adjustments', [
            'reason_code' => 'damaged', 'lines' => [['variant_id' => $variant, 'location_id' => $abdoun, 'change' => '-1']],
        ]);
        self::assertSame(201, $waste['status']);
        self::assertSame('ADJ-0001', $waste['body']['data']['operation']['number']);
        self::assertSame('done', $waste['body']['data']['operation']['status'], 'JOD 4.000 is under 25');
        self::assertCount(1, $waste['body']['data']['moves']);
        // What it is worth over how much gives what it cost, so it needs purchases:read too.
        self::assertSame(4000, $this->stored("SELECT value_minor FROM inv_operations WHERE number = 'ADJ-0001'"));
        $shown = $this->call('showOperation', 'GET', '/api/inventory/operations/1', null, ['id' => (string) $waste['body']['data']['operation']['id']])['body']['data'];
        $listed = $this->call('listOperations', 'GET', '/api/inventory/operations')['body']['data'][0];
        foreach ([$waste['body']['data']['operation'], $shown, $listed] as $operation) {
            self::assertArrayHasKey('value_minor', $operation);
            self::assertNull($operation['value_minor']);
        }
        self::assertNull($shown['lines'][0]['value_minor']);
        $twoPlaces = $this->call('adjust', 'POST', '/api/inventory/stock/adjustments', ['reason_code' => 'damaged', 'lines' => [
            ['variant_id' => $variant, 'location_id' => $abdoun, 'change' => '-1'],
            ['variant_id' => $variant, 'location_id' => $sweifieh, 'change' => '-1'],
        ]]);
        self::assertSame(422, $twoPlaces['status']);

        $sent = $this->call('createTransfer', 'POST', '/api/inventory/transfers', [
            'from_location_id' => $abdoun, 'to_location_id' => $sweifieh, 'lines' => [['variant_id' => $variant, 'quantity' => '2']],
        ]);
        self::assertSame(201, $sent['status']);
        self::assertSame('in_transit', $sent['body']['data']['status']);
        $id = (string) $sent['body']['data']['id'];
        self::assertSame(404, $this->call('finishCount', 'POST', '/api/inventory/counts/' . $id . '/finish', [], ['id' => $id])['status'], 'a transfer is not a count');
        self::assertSame('done', $this->call('receiveTransfer', 'POST', '/api/inventory/transfers/' . $id . '/receive', [], ['id' => $id])['body']['data']['status']);

        $count = $this->call('startCount', 'POST', '/api/inventory/counts', ['location_id' => $sweifieh]);
        $countId = (string) $count['body']['data']['id'];
        $this->call('recordCount', 'PUT', '/api/inventory/counts/' . $countId . '/lines', ['lines' => [['variant_id' => $variant, 'counted' => '2']]], ['id' => $countId]);
        self::assertSame('done', $this->call('finishCount', 'POST', '/api/inventory/counts/' . $countId . '/finish', [], ['id' => $countId])['body']['data']['status']);
        self::assertCount(3, $this->call('listOperations', 'GET', '/api/inventory/operations')['body']['data'], 'opening stock is not an operation');

        self::assertSame('25', $this->call('showSettings', 'GET', '/api/inventory/settings')['body']['data']['approve_adjustments_above']);
        $changed = $this->call('updateSettings', 'PATCH', '/api/inventory/settings', ['approve_adjustments_above' => null, 'transfers_one_step' => true]);
        self::assertNull($changed['body']['data']['approve_adjustments_above']);
        self::assertTrue($changed['body']['data']['transfers_one_step']);
        self::assertSame(422, $this->call('updateSettings', 'PATCH', '/api/inventory/settings', ['approve_counts_above' => 'lots'])['status']);
        self::assertSame(422, $this->call('updateSettings', 'PATCH', '/api/inventory/settings', ['currency' => 'USD'])['status']);

        $rule = $this->call('setReorderRule', 'PUT', '/api/inventory/reorder-rules', ['variant_id' => $variant, 'location_id' => $sweifieh, 'min_quantity' => '5']);
        self::assertTrue($rule['body']['data']['is_below']);
        self::assertSame('3.000', $rule['body']['data']['suggested_quantity']);
        self::assertSame('unsold', $this->call('listReasons', 'GET', '/api/inventory/reasons')['body']['data'][3]['code']);

        TenantContext::reset();
        TenantContext::setTenantId(2);
        self::assertSame([], $this->call('listOperations', 'GET', '/api/inventory/operations')['body']['data']);
        self::assertSame(404, $this->call('showOperation', 'GET', '/api/inventory/operations/' . $id, null, ['id' => $id])['status']);
    }

    public function testUndoAndOpeningStockKeepToTheApprovalValue(): void
    {
        TenantContext::setTenantId(1);
        $variant = $this->call('createItem', 'POST', '/api/inventory/items', ['name' => 'Butter', 'unit' => 'kg', 'purchase_price_minor' => 4000])['body']['data']['variants'][0]['id'];
        $abdoun = $this->call('createLocation', 'POST', '/api/inventory/locations', ['name' => 'Abdoun'])['body']['data']['id'];
        $opening = fn (string $kg, ?string $key = null): array => $this->call('adjust', 'POST', '/api/inventory/stock/adjustments', array_filter([
            'kind' => 'opening', 'idempotency_key' => $key, 'lines' => [['variant_id' => $variant, 'location_id' => $abdoun, 'change' => $kg]],
        ]));
        $undo = fn (string $batch): array => $this->call('undo', 'POST', '/api/inventory/stock/batches/' . $batch . '/undo', [], ['key' => $batch]);
        $onHand = fn (): string => $this->call('levels', 'GET', '/api/inventory/stock')['body']['data'][0]['on_hand'];

        // JOD 40.000 is above the value of 25: opening stock is free the first time only.
        $first = $opening('10', 'open-1');
        self::assertSame(201, $first['status']);
        self::assertSame(200, $opening('10', 'open-1')['status'], 'the same key answers the first result');
        self::assertSame(409, $opening('10')['status']);
        self::assertSame(409, $undo($first['body']['data']['batch_key'])['status']);
        self::assertSame('10.000', $onHand());

        // JOD 4.000 is under it.
        $small = $opening('1');
        self::assertSame(201, $small['status']);
        self::assertSame(201, $undo($small['body']['data']['batch_key'])['status']);
        self::assertSame('10.000', $onHand());
    }

    public function testReceivedGoodsAndOldChangesAreNotUndone(): void
    {
        TenantContext::setTenantId(1);
        $variant = $this->call('createItem', 'POST', '/api/inventory/items', ['name' => 'Butter', 'unit' => 'kg'])['body']['data']['variants'][0]['id'];
        $abdoun = $this->call('createLocation', 'POST', '/api/inventory/locations', ['name' => 'Abdoun'])['body']['data']['id'];
        $this->call('adjust', 'POST', '/api/inventory/stock/adjustments', ['kind' => 'opening', 'lines' => [['variant_id' => $variant, 'location_id' => $abdoun, 'change' => '1']]]);
        $batch = function (string $role, string $key, string $postedAt) use ($variant, $abdoun): void {
            $this->pdo->exec(
                "INSERT INTO inv_moves (tenant_id, variant_id, from_location_id, to_location_id, quantity, source_type, reason_code, note, batch_key, occurred_at, posted_at)
                 SELECT 1, {$variant}, id, {$abdoun}, 1000, 'test', '', '', '{$key}', '{$postedAt}', '{$postedAt}' FROM inv_locations WHERE tenant_id = 1 AND virtual_role = '{$role}'"
            );
        };
        $batch('supplier', 'aa01', gmdate('Y-m-d H:i:s'));
        $batch('found', 'aa02', gmdate('Y-m-d H:i:s', time() - 25 * 3600));

        foreach (['aa01', 'aa02'] as $key) {
            self::assertSame(409, $this->call('undo', 'POST', '/api/inventory/stock/batches/' . $key . '/undo', [], ['key' => $key])['status'], $key);
        }
        self::assertSame('1.000', $this->call('levels', 'GET', '/api/inventory/stock')['body']['data'][0]['on_hand']);
    }

    public function testAPurchaseOrderIsDraftedSentAndReceivedThroughTheRoutes(): void
    {
        TenantContext::setTenantId(1);
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier) VALUES (51, 1, 'Example Dairy', false, true)");
        $butter = $this->call('createItem', 'POST', '/api/inventory/items', ['name' => 'Butter', 'unit' => 'kg'])['body']['data']['variants'][0]['id'];
        $kitchen = $this->call('createLocation', 'POST', '/api/inventory/locations', ['name' => 'Central kitchen'])['body']['data']['id'];

        $price = $this->call('setSupplierItem', 'PUT', '/api/inventory/supplier-items', ['variant_id' => $butter, 'contact_id' => 51, 'price_minor' => 4200, 'is_preferred' => true]);
        self::assertSame('JOD', $price['body']['data']['currency']);

        $created = $this->call('createPurchaseOrder', 'POST', '/api/inventory/purchase-orders', [
            'contact_id' => 51, 'location_id' => $kitchen, 'lines' => [['variant_id' => $butter, 'quantity' => '6']],
        ]);
        self::assertSame(201, $created['status']);
        self::assertSame(25200, $created['body']['data']['total_minor'], "the supplier's price filled the line");
        $id = (string) $created['body']['data']['id'];

        $sent = $this->call('submitPurchaseOrder', 'POST', '/api/inventory/purchase-orders/' . $id . '/submit', [], ['id' => $id]);
        self::assertSame('approved', $sent['body']['data']['status']);
        $line = $sent['body']['data']['lines'][0]['id'];

        $over = $this->call('receivePurchaseOrder', 'POST', '/api/inventory/purchase-orders/' . $id . '/receive', ['lines' => [['line_id' => $line, 'quantity' => '7']]], ['id' => $id]);
        self::assertSame(409, $over['status'], 'more than ordered asks first');
        $got = $this->call('receivePurchaseOrder', 'POST', '/api/inventory/purchase-orders/' . $id . '/receive', ['lines' => [['line_id' => $line, 'quantity' => '6']]], ['id' => $id]);
        self::assertSame(201, $got['status']);
        self::assertSame('done', $got['body']['data']['status']);
        self::assertSame('GRN-0001', $got['body']['receipt']['number']);
        $move = $this->call('moves', 'GET', '/api/inventory/stock/moves')['body']['data'][0];
        self::assertNull($move['unit_cost_minor'], 'what it cost needs purchases:read');
        self::assertSame(4200, $this->stored('SELECT unit_cost_minor FROM inv_moves WHERE id = ' . (int) $move['id']));

        TenantContext::reset();
        TenantContext::setTenantId(2);
        self::assertSame(404, $this->call('showPurchaseOrder', 'GET', '/api/inventory/purchase-orders/' . $id, null, ['id' => $id])['status']);
    }

    public function testTheSystemTenantHasNoInventory(): void
    {
        TenantContext::setTenantId(0);
        self::assertSame(403, $this->call('listItems', 'GET', '/api/inventory/items')['status']);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $params
     * @return array{status: int, body: array<string, mixed>}
     */
    private function call(string $method, string $http, string $path, ?array $body = null, array $params = []): array
    {
        $request = new Request($http, $path, ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => 11];
        $response = $params === [] ? $this->handler->{$method}($request) : $this->handler->{$method}($request, $params);
        $decoded = json_decode($response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
