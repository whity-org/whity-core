<?php

declare(strict_types=1);

namespace Tests\Integration\Inventory;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\GrantedPermissions;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\InventoryApiHandler;
use Whity\Api\InventoryLotApiHandler;
use Whity\Api\SalesOrdersApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Agent\ProposalAmounts;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Chat\ChatRecordLinks;
use Whity\Core\Inventory\BranchedPlaces;
use Whity\Core\Inventory\Host\HostInventoryGuard;
use Whity\Core\Inventory\Host\HostItems;
use Whity\Core\Inventory\Host\HostLocations;
use Whity\Core\Inventory\Host\HostOperations;
use Whity\Core\Inventory\Host\HostOrders;
use Whity\Core\Inventory\Host\HostStock;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\LocationService;
use Whity\Core\Inventory\LotService;
use Whity\Core\Inventory\PurchaseOrders;
use Whity\Core\Inventory\ReasonCatalog;
use Whity\Core\Inventory\ReorderRules;
use Whity\Core\Inventory\Reservations;
use Whity\Core\Inventory\StockLedger;
use Whity\Core\Inventory\StockOperations;
use Whity\Core\Inventory\SupplierItems;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Sales\HostSalesOrders;
use Whity\Core\Sales\SalesOrders;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Database\SequenceCounters;
use Whity\Sdk\Inventory\InventoryRejected;
use Whity\Sdk\Inventory\MoveLine;
use Whity\Sdk\Inventory\MoveRequest;

/**
 * WHIT-1897: stock, purchase orders and sales orders by branch, on a real
 * engine and through the real permission resolution. North shop (71) has a
 * kiosk under it (73) and a shelf inside its store; South shop is 72; the
 * central kitchen has no branch.
 */
final class BranchStockRealEngineTest extends TestCase
{
    private const OWNER = 11;
    private const NORTH_KEEPER = 12;

    private PDO $pdo;
    private RoleChecker $roles;
    private BranchedPlaces $branched;
    private InventoryWorkspace $workspace;
    private StockLedger $ledger;
    private StockOperations $operations;
    private PurchaseOrders $purchases;
    private SalesOrders $orders;
    private InventoryApiHandler $stock;
    private InventoryLotApiHandler $lots;
    private SalesOrdersApiHandler $sales;
    private HostInventoryGuard $guard;
    private LocationService $locations;
    private ItemService $items;
    /** @var array<string, int> place ids by name */
    private array $place = [];
    private int $item;
    private int $bread;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        foreach ([self::OWNER, self::NORTH_KEEPER] as $id) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                VALUES ({$id}, 'Person {$id}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        }
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, name, slug, parent_id) VALUES
            (71, 1, 'North shop', 'north', NULL), (72, 1, 'South shop', 'south', NULL), (73, 1, 'Kiosk', 'kiosk', 71)");
        $this->pdo->exec("INSERT INTO roles (id, name, tenant_id) VALUES (901, 'stock', 1), (902, 'staff', 1)");
        foreach (['inventory:read', 'inventory:write', 'stock:adjust', 'stock:count', 'stock:transfer', 'purchases:read', 'purchases:write', 'sales_orders:read', 'sales_orders:write'] as $permission) {
            $this->pdo->exec("INSERT INTO permissions (name) SELECT '{$permission}' WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = '{$permission}')");
            $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id) SELECT 901, id FROM permissions WHERE name = '{$permission}'");
        }
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status) VALUES (11, 1, 901, NULL, 'active'), (12, 1, 902, 71, 'active')");
        $this->pdo->exec('INSERT INTO ou_role_assignments (tenant_id, ou_id, role_id) VALUES (1, 71, 901)');
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier) VALUES (41, 1, 'Example Cafe', true, false), (42, 1, 'Example Mill', false, true)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        RoleChecker::clearCache();
        $this->roles = new RoleChecker(Database::withFactory(fn (): PDO => $this->pdo), $registry);

        $db = new InventoryDb($this->pdo);
        $this->branched = new BranchedPlaces($db, BranchAccess::from($this->pdo, $this->roles));
        $this->workspace = new InventoryWorkspace($db);
        $units = new UnitCatalog($db, $this->workspace);
        $currency = static fn (int $t): string => 'JOD';
        $this->items = new ItemService($db, $this->workspace, $units, $currency);
        $reasons = new ReasonCatalog($db, $this->workspace);
        $lots = new LotService($db);
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $effective = static fn (int $t): array => $settings->effective($t);
        $this->ledger = new StockLedger($db, $this->workspace, $this->items, $units, null, $reasons, $lots);
        $this->operations = new StockOperations($db, $this->workspace, $this->items, $units, $this->ledger, $reasons, $effective);
        $suppliers = new SupplierItems($db, $this->items, $units);
        $this->purchases = new PurchaseOrders($db, $this->workspace, $this->items, $units, $this->operations, $suppliers, new SequenceCounters($this->pdo), $effective, $currency);
        $this->orders = new SalesOrders($db, $this->workspace, $this->items, $units, $this->ledger, new Reservations($db), new SequenceCounters($this->pdo), $currency);
        $this->locations = new LocationService($db, $this->workspace);
        $this->stock = new InventoryApiHandler(
            $units, $this->items, $this->locations, $this->ledger, $this->roles, $this->operations, $reasons,
            new ReorderRules($db, $this->items, $this->ledger), $settings, $this->purchases, $suppliers, $this->branched,
        );
        $this->lots = new InventoryLotApiHandler($lots, $this->branched);
        $this->sales = new SalesOrdersApiHandler($this->orders, $this->roles, null, null, $this->branched);
        $this->guard = new HostInventoryGuard($db, fn (int $p, string $permission, int $t): bool => $this->roles->hasPermissionForProfile($p, $permission, $t), places: $this->branched);
        TenantContext::setTenantId(1);

        $this->place['north'] = $this->locations->create(1, ['name' => 'North store', 'ou_id' => 71])['id'];
        $this->place['shelf'] = $this->locations->create(1, ['name' => 'North shelf', 'kind' => 'area', 'parent_id' => $this->place['north']])['id'];
        $this->place['kiosk'] = $this->locations->create(1, ['name' => 'Kiosk store', 'ou_id' => 73])['id'];
        $this->place['south'] = $this->locations->create(1, ['name' => 'South store', 'ou_id' => 72, 'address' => '2 Example Street'])['id'];
        $this->place['kitchen'] = $this->locations->create(1, ['name' => 'Central kitchen'])['id'];
        $item = $this->items->create(1, ['name' => 'Bread', 'unit' => 'pc', 'sku' => 'BREAD'], self::OWNER);
        $this->item = $item['id'];
        $this->bread = $item['variants'][0]['id'];
        foreach (['north' => 10, 'shelf' => 5, 'kiosk' => 3, 'south' => 700, 'kitchen' => 9000] as $name => $steps) {
            $this->fill($name, $steps);
        }
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        AuditContext::reset();
        RoleChecker::clearCache();
    }

    public function testStockIsReadByBranch(): void
    {
        $all = $this->json($this->stock->levels($this->get(self::OWNER)));
        self::assertSame(['data'], array_keys($all), 'nothing is added for somebody who works with the whole company');
        self::assertCount(5, $all['data']);
        $north = $this->json($this->stock->levels($this->get(self::NORTH_KEEPER)));
        self::assertEqualsCanonicalizing([$this->place['north'], $this->place['shelf'], $this->place['kiosk']], array_column($north['data'], 'location_id'));
        self::assertSame(['Kiosk', 'North shop'], array_column($north['covers'], 'name'));
        self::assertSame([], $this->json($this->stock->levels($this->get(self::NORTH_KEEPER, 'location_id=' . $this->place['south'])))['data']);

        self::assertCount(5, $this->json($this->stock->moves($this->get(self::OWNER)))['data']);
        self::assertCount(3, $this->json($this->stock->moves($this->get(self::NORTH_KEEPER)))['data']);

        $onHand = fn (int $who): string => (string) $this->json($this->stock->listItems($this->get($who)))['data'][0]['on_hand'];
        self::assertSame(['9718', '18'], [$onHand(self::OWNER), $onHand(self::NORTH_KEEPER)]);
        $params = ['id' => (string) $this->item];
        self::assertSame('18', $this->json($this->stock->showItem($this->get(self::NORTH_KEEPER), $params))['data']['on_hand']);
        self::assertSame('18', $this->json($this->stock->lookupItem($this->get(self::NORTH_KEEPER, 'code=BREAD')))['data']['item']['on_hand']);
        self::assertSame('18', $this->json($this->stock->updateItem($this->send(self::NORTH_KEEPER, ['sku' => 'BREAD']), $params))['data']['on_hand']);
    }

    public function testAnotherBranchsPlaceIsAName(): void
    {
        $owner = $this->json($this->stock->listLocations($this->get(self::OWNER)));
        self::assertSame(['data'], array_keys($owner));
        self::assertArrayNotHasKey('is_yours', $owner['data'][0]);
        $seen = array_column($this->json($this->stock->listLocations($this->get(self::NORTH_KEEPER)))['data'], null, 'id');
        self::assertCount(5, $seen);
        self::assertTrue($seen[$this->place['shelf']]['is_yours']);
        $south = $seen[$this->place['south']];
        self::assertSame([false, 'South store', '', null], [$south['is_yours'], $south['name'], $south['address'], $south['ou_id']]);
        self::assertFalse($seen[$this->place['kitchen']]['is_yours'], 'a place without a branch belongs to the whole company');

        self::assertSame(['data' => [['id' => 73, 'name' => 'Kiosk'], ['id' => 71, 'name' => 'North shop']], 'limited' => true], $this->json($this->stock->branches($this->get(self::NORTH_KEEPER))));
        self::assertSame([73, 71, 72], array_column($this->json($this->stock->branches($this->get(self::OWNER)))['data'], 'id'));

        $id = fn (string $name): array => ['id' => (string) $this->place[$name]];
        self::assertSame(404, $this->stock->showLocation($this->get(self::NORTH_KEEPER), $id('south'))->getStatusCode());
        self::assertSame(404, $this->stock->updateLocation($this->send(self::NORTH_KEEPER, ['ou_id' => 71]), $id('kitchen'))->getStatusCode());
        self::assertSame(403, $this->stock->updateLocation($this->send(self::NORTH_KEEPER, ['ou_id' => 72]), $id('north'))->getStatusCode());
        self::assertSame(403, $this->stock->createLocation($this->send(self::NORTH_KEEPER, ['name' => 'Van', 'ou_id' => 72]))->getStatusCode());
        self::assertSame(71, $this->json($this->stock->createLocation($this->send(self::NORTH_KEEPER, ['name' => 'Van'])))['data']['ou_id']);
        self::assertNull($this->json($this->stock->createLocation($this->send(self::OWNER, ['name' => 'Truck'])))['data']['ou_id']);
    }

    public function testStockIsChangedOnlyAtTheirPlaces(): void
    {
        $adjust = fn (int $who, string $name, string $kind): int => $this->stock->adjust($this->send($who, [
            'kind' => $kind, 'reason_code' => $kind === 'opening' ? '' : 'found', 'lines' => [['variant_id' => $this->bread, 'location_id' => $this->place[$name], 'change' => '1']],
        ]))->getStatusCode();
        foreach (['opening', 'adjustment'] as $kind) {
            self::assertSame([404, 404, 201, 201], [$adjust(self::NORTH_KEEPER, 'south', $kind), $adjust(self::NORTH_KEEPER, 'kitchen', $kind), $adjust(self::NORTH_KEEPER, 'shelf', $kind), $adjust(self::OWNER, 'south', $kind)], $kind);
        }
        $line = ['variant_id' => $this->bread, 'change' => '1'];
        self::assertSame(404, $this->stock->createAdjustment($this->send(self::NORTH_KEEPER, ['location_id' => $this->place['south'], 'reason_code' => 'found', 'lines' => [$line]]))->getStatusCode());
        self::assertSame(404, $this->stock->startCount($this->send(self::NORTH_KEEPER, ['location_id' => $this->place['south']]))->getStatusCode());

        $moves = $this->ledger->history(1, ['location_id' => $this->place['south']]);
        self::assertSame(404, $this->stock->undo($this->send(self::NORTH_KEEPER, []), ['key' => $moves[0]['batch_key']])->getStatusCode());
        self::assertSame(201, $this->stock->undo($this->send(self::OWNER, []), ['key' => $moves[0]['batch_key']])->getStatusCode());

        $count = (int) $this->json($this->stock->startCount($this->send(self::OWNER, ['location_id' => $this->place['south']])))['data']['id'];
        $params = ['id' => (string) $count];
        self::assertSame(404, $this->stock->showOperation($this->get(self::NORTH_KEEPER), $params)->getStatusCode());
        self::assertSame(404, $this->stock->recordCount($this->send(self::NORTH_KEEPER, ['lines' => []]), $params)->getStatusCode());
        self::assertSame(404, $this->stock->cancelCount($this->send(self::NORTH_KEEPER, []), $params)->getStatusCode());
        $list = fn (int $who): array => array_column($this->json($this->stock->listOperations($this->get($who, 'kind=count')))['data'], 'id');
        self::assertSame([[$count], []], [$list(self::OWNER), $list(self::NORTH_KEEPER)]);

        $rule = fn (int $who, string $name): Response => $this->stock->setReorderRule($this->send($who, ['variant_id' => $this->bread, 'location_id' => $this->place[$name], 'min_quantity' => '5']));
        self::assertSame(404, $rule(self::NORTH_KEEPER, 'south')->getStatusCode());
        self::assertSame(200, $rule(self::NORTH_KEEPER, 'north')->getStatusCode());
        $south = (int) $this->json($rule(self::OWNER, 'south'))['data']['id'];
        self::assertCount(2, $this->json($this->stock->listReorderRules($this->get(self::OWNER)))['data']);
        self::assertCount(1, $this->json($this->stock->listReorderRules($this->get(self::NORTH_KEEPER)))['data']);
        self::assertSame(404, $this->stock->deleteReorderRule($this->send(self::NORTH_KEEPER, []), ['id' => (string) $south])->getStatusCode());
    }

    public function testATransferIsBetweenTheTwoBranches(): void
    {
        $transfer = fn (int $who, string $from, string $to, array $more = []): Response => $this->stock->createTransfer($this->send($who, [
            'from_location_id' => $this->place[$from], 'to_location_id' => $this->place[$to], 'lines' => [['variant_id' => $this->bread, 'quantity' => '1']],
        ] + $more));
        self::assertSame(404, $transfer(self::NORTH_KEEPER, 'south', 'kitchen')->getStatusCode());
        self::assertSame(403, $transfer(self::NORTH_KEEPER, 'south', 'north', ['send' => true])->getStatusCode());
        self::assertSame(403, $transfer(self::NORTH_KEEPER, 'north', 'south', ['one_step' => true])->getStatusCode());

        $out = $this->json($transfer(self::NORTH_KEEPER, 'north', 'south'))['data'];
        self::assertSame('in_transit', $out['status'], 'the other branch receives it');
        self::assertSame(403, $this->stock->receiveTransfer($this->send(self::NORTH_KEEPER, []), ['id' => (string) $out['id']])->getStatusCode());

        $asked = $this->json($transfer(self::NORTH_KEEPER, 'south', 'north'))['data'];
        self::assertSame('draft', $asked['status'], 'the other branch sends it');
        $params = ['id' => (string) $asked['id']];
        self::assertSame(403, $this->stock->sendTransfer($this->send(self::NORTH_KEEPER, []), $params)->getStatusCode());
        self::assertSame(200, $this->stock->sendTransfer($this->send(self::OWNER, []), $params)->getStatusCode());
        self::assertSame(200, $this->stock->receiveTransfer($this->send(self::NORTH_KEEPER, []), $params)->getStatusCode());

        $other = (int) $this->json($transfer(self::OWNER, 'south', 'kitchen'))['data']['id'];
        $list = array_column($this->json($this->stock->listOperations($this->get(self::NORTH_KEEPER, 'kind=transfer')))['data'], 'id');
        self::assertEqualsCanonicalizing([$out['id'], $asked['id']], $list);
        self::assertSame(404, $this->stock->showOperation($this->get(self::NORTH_KEEPER), ['id' => (string) $other])->getStatusCode());
    }

    public function testPurchaseOrdersFollowTheirPlace(): void
    {
        $body = fn (string $name): array => ['contact_id' => 42, 'location_id' => $this->place[$name], 'lines' => [['variant_id' => $this->bread, 'quantity' => '2', 'price_minor' => 100]]];
        self::assertSame(404, $this->stock->createPurchaseOrder($this->send(self::NORTH_KEEPER, $body('south')))->getStatusCode());
        $north = (int) $this->json($this->stock->createPurchaseOrder($this->send(self::NORTH_KEEPER, $body('north'))))['data']['id'];
        $south = (int) $this->json($this->stock->createPurchaseOrder($this->send(self::OWNER, $body('south'))))['data']['id'];
        $list = fn (int $who): array => array_column($this->json($this->stock->listPurchaseOrders($this->get($who)))['data'], 'id');
        self::assertSame([[$south, $north], [$north]], [$list(self::OWNER), $list(self::NORTH_KEEPER)]);
        $params = ['id' => (string) $south];
        self::assertSame(404, $this->stock->showPurchaseOrder($this->get(self::NORTH_KEEPER), $params)->getStatusCode());
        foreach (['updatePurchaseOrder', 'submitPurchaseOrder', 'cancelPurchaseOrder', 'receivePurchaseOrder'] as $act) {
            self::assertSame(404, $this->stock->{$act}($this->send(self::NORTH_KEEPER, ['lines' => []]), $params)->getStatusCode(), $act);
        }
        self::assertSame(404, $this->stock->updatePurchaseOrder($this->send(self::NORTH_KEEPER, ['location_id' => $this->place['south']]), ['id' => (string) $north])->getStatusCode(), 'nor moved there');
        self::assertSame(200, $this->stock->showPurchaseOrder($this->get(self::OWNER), $params)->getStatusCode());

        $granted = new GrantedPermissions();
        $granted->grants = [self::OWNER => ['purchases:read'], self::NORTH_KEEPER => ['purchases:read']];
        $chat = new ChatRecordLinks($this->pdo, $granted->chatRecordAccess($this->pdo), 'https://app.example.test', null, $this->branched);
        $seen = fn (int $who, int $id): bool => $chat->card(1, $who, ['kind' => 'purchase_order', 'id' => $id, 'href' => '/'])['seen'];
        self::assertSame([false, true, true], [$seen(self::NORTH_KEEPER, $south), $seen(self::NORTH_KEEPER, $north), $seen(self::OWNER, $south)]);
        $amounts = new ProposalAmounts($this->pdo, null, $this->branched);
        $amount = fn (int $who, int $id): ?array => $amounts->of(1, '/api/inventory/purchase-orders/{id}/submit', ['id' => $id], static fn (): bool => true, $who);
        self::assertNull($amount(self::NORTH_KEEPER, $south));
        self::assertNotNull($amount(self::NORTH_KEEPER, $north));
        self::assertNotNull($amount(self::OWNER, $south));
    }

    public function testSalesOrdersFollowTheirPlace(): void
    {
        $body = fn (?string $name): array => ['contact_id' => 41, 'lines' => [['variant_id' => $this->bread, 'quantity' => '1', 'price_minor' => 100]]]
            + ($name === null ? [] : ['location_id' => $name === '' ? null : $this->place[$name]]);
        self::assertSame(404, $this->sales->create($this->send(self::NORTH_KEEPER, $body('south')))->getStatusCode());
        $made = fn (int $who, ?string $name): int => (int) $this->json($this->sales->create($this->send($who, $body($name))))['data']['id'];
        $north = $made(self::OWNER, 'north');
        $south = $made(self::OWNER, 'south');
        $loose = $made(self::OWNER, '');
        $own = $made(self::NORTH_KEEPER, null);
        $list = fn (int $who): array => array_column($this->json($this->sales->list($this->get($who)))['data'], 'id');
        self::assertSame([[$own, $loose, $south, $north], [$own, $north]], [$list(self::OWNER), $list(self::NORTH_KEEPER)]);
        foreach ([$south, $loose] as $id) {
            $params = ['id' => (string) $id];
            self::assertSame(404, $this->sales->show($this->get(self::NORTH_KEEPER), $params)->getStatusCode());
            foreach (['update', 'deliver', 'cancel'] as $act) {
                self::assertSame(404, $this->sales->{$act}($this->send(self::NORTH_KEEPER, []), $params)->getStatusCode(), $act);
            }
        }
        self::assertSame(200, $this->sales->show($this->get(self::NORTH_KEEPER), ['id' => (string) $own])->getStatusCode(), 'one with no place stays with who made it');

        $orders = new HostSalesOrders($this->orders, fn (int $p, string $permission, int $t): bool => $this->roles->hasPermissionForProfile($p, $permission, $t), guard: $this->guard);
        self::assertCount(4, $orders->list(), 'a job, with nobody acting');
        AuditContext::set(self::NORTH_KEEPER, null);
        self::assertCount(2, $orders->list());
        self::assertNull($orders->get($south));
        self::assertNotNull($orders->get($north));
    }

    public function testBatchesShowTheirStockOnly(): void
    {
        $item = $this->items->create(1, ['name' => 'Milk', 'unit' => 'pc', 'sku' => 'MILK', 'tracking' => 'lot'], self::OWNER);
        $milk = $item['variants'][0]['id'];
        foreach ([['north', 'BOTH', 2], ['south', 'BOTH', 40], ['south', 'SOUTH', 50]] as [$name, $code, $steps]) {
            $this->ledger->adjust(1, self::OWNER, 'opening', [[
                'variant_id' => $milk, 'location_id' => $this->place[$name], 'change' => (string) $steps, 'lot_code' => $code, 'expires_on' => gmdate('Y-m-d'),
            ]], '', '', null, null);
        }
        $lots = fn (int $who): array => array_column($this->json($this->lots->list($this->get($who, 'item_id=' . $item['id'])))['data'], null, 'code');
        self::assertSame(['BOTH' => '42', 'SOUTH' => '50'], array_map(static fn (array $l): string => $l['on_hand'], $lots(self::OWNER)));
        $north = $lots(self::NORTH_KEEPER);
        self::assertSame(['BOTH'], array_keys($north));
        self::assertSame(['2', [$this->place['north']]], [$north['BOTH']['on_hand'], array_column($north['BOTH']['places'], 'location_id')]);
        $south = ['id' => (string) $lots(self::OWNER)['SOUTH']['id']];
        self::assertSame(404, $this->lots->show($this->get(self::NORTH_KEEPER), $south)->getStatusCode());
        self::assertSame(404, $this->lots->update($this->send(self::NORTH_KEEPER, ['notes' => 'x']), $south)->getStatusCode());
        self::assertCount(1, $this->json($this->lots->expiring($this->get(self::NORTH_KEEPER)))['data']);
        self::assertCount(2, $this->json($this->lots->expiring($this->get(self::OWNER)))['data']);
    }

    public function testAPluginShowsAndMovesTheirStockOnly(): void
    {
        $stock = new HostStock($this->ledger, $this->guard, 'example');
        $operations = new HostOperations($this->operations, $this->guard, 'example');
        $orders = new HostOrders($this->purchases, $this->guard, 'example');
        $items = new HostItems($this->items, $this->guard);
        self::assertCount(5, $stock->levels(), 'a job, with nobody acting');
        AuditContext::set(self::NORTH_KEEPER, null);
        self::assertCount(3, $stock->levels());
        self::assertCount(3, $stock->history());
        self::assertSame(0, $stock->available($this->bread, $this->place['south'])->steps);
        self::assertSame(10, $stock->available($this->bread, $this->place['north'])->steps);
        self::assertNotNull($items->get($this->item));
        self::assertCount(5, (new HostLocations($this->locations, $this->guard))->list());
        $move = fn (string $name): MoveRequest => new MoveRequest(self::NORTH_KEEPER, [new MoveLine($this->bread, '1', $this->place[$name], $this->workspace->virtualId(1, 'customer'))], 'sale');
        $this->refused(404, fn () => $stock->move($move('south')));
        self::assertCount(1, $stock->move($move('north')));
        $lines = [['variant_id' => $this->bread, 'change' => '1']];
        $this->refused(404, fn () => $operations->adjust($this->place['south'], 'found', $lines, self::NORTH_KEEPER));
        self::assertGreaterThan(0, $operations->adjust($this->place['north'], 'found', $lines, self::NORTH_KEEPER)->id);
        $this->refused(404, fn () => $orders->createPurchase(42, $this->place['south'], [['variant_id' => $this->bread, 'quantity' => '1']], self::NORTH_KEEPER));
        AuditContext::set(self::OWNER, null);
        self::assertCount(5, $stock->levels());
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function fill(string $name, int $steps): void
    {
        $this->ledger->postSteps(1, self::OWNER, [[
            'variant_id' => $this->bread, 'from_location_id' => $this->workspace->virtualId(1, 'found'), 'to_location_id' => $this->place[$name], 'steps' => $steps,
        ]], ['source_type' => 'adjustment']);
    }

    private function refused(int $status, \Closure $work): void
    {
        try {
            $work();
            self::fail('not theirs');
        } catch (InventoryRejected $e) {
            self::assertSame($status, $e->status);
        }
    }

    private function get(int $who, string $query = ''): Request
    {
        $request = new Request('GET', '/api/inventory/x?' . $query);
        $request->user = (object) ['profile_id' => $who];

        return $request;
    }

    /** @param array<string, mixed> $body */
    private function send(int $who, array $body): Request
    {
        $request = new Request('POST', '/api/inventory/x', ['Content-Type' => 'application/json'], (string) json_encode((object) $body));
        $request->user = (object) ['profile_id' => $who];

        return $request;
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        return json_decode($response->getBody(), true);
    }
}
