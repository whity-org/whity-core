<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\SalesOrdersApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\ReasonCatalog;
use Whity\Core\Inventory\Reservations;
use Whity\Core\Inventory\StockLedger;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Sales\SalesOrders;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Database\SequenceCounters;

/**
 * The sales orders routes (WHIT-1584): taking an order once per key, the
 * errors a caller can act on, and invoicing from an order needing
 * `invoices:write` as well. Amro (11) holds both; Awss (12) takes and
 * delivers orders but doesn't invoice.
 */
final class SalesOrdersApiHandlerRealEngineTest extends TestCase
{
    private PDO $pdo;
    private SalesOrdersApiHandler $handler;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'sales-and-books', '', 1, CURRENT_TIMESTAMP), (902, 'sales', '', 1, CURRENT_TIMESTAMP)");
        foreach ([11 => 901, 12 => 902] as $id => $role) {
            $this->pdo->exec(
                "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                 VALUES ({$id}, 'Person {$id}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
            );
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, is_primary, status, created_at) VALUES ({$id}, 1, {$role}, true, 'active', CURRENT_TIMESTAMP)");
        }
        foreach ([[901, CorePermissions::SALES_ORDERS_WRITE], [901, CorePermissions::INVOICES_WRITE], [902, CorePermissions::SALES_ORDERS_WRITE]] as [$role, $permission]) {
            $this->pdo->prepare("INSERT INTO permissions (name, description, created_at) VALUES (:name, '', CURRENT_TIMESTAMP) ON CONFLICT (name) DO NOTHING")->execute([':name' => $permission]);
            $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT :role, id, CURRENT_TIMESTAMP FROM permissions WHERE name = :name ON CONFLICT DO NOTHING')
                ->execute([':role' => $role, ':name' => $permission]);
        }
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier) VALUES (41, 1, 'Example Café', true, false)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $pdo = $this->pdo;
        $db = new InventoryDb($pdo);
        $workspace = new InventoryWorkspace($db);
        $units = new UnitCatalog($db, $workspace);
        $hooks = new HookManager();
        $items = new ItemService($db, $workspace, $units, static fn (int $t): string => 'USD', null, $hooks);
        $sequences = new SequenceCounters($pdo);
        $orders = new SalesOrders($db, $workspace, $items, $units, new StockLedger($db, $workspace, $items, $units, $hooks, new ReasonCatalog($db, $workspace)), new Reservations($db), $sequences, static fn (int $t): string => 'USD', $hooks);
        $settings = new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo));
        $accDb = new AccountingDb($pdo);
        $books = new AccountingWorkspace($accDb, static fn (int $t): string => 'USD');
        $orders->useInvoices(new Invoices(
            $accDb, $books, new Ledger($accDb, $books, new Periods($accDb, $books, $hooks), $sequences, $hooks), new Taxes($accDb, $books), $items, $units, $sequences,
            static fn (int $t): array => $settings->effective($t), $hooks,
        ));
        $database = Database::withFactory(static fn (): PDO => $pdo);
        $database->setMaxLifetimeSeconds(86400);
        $database->setPingIntervalSeconds(86400);
        $database->forceConnect();
        $this->handler = new SalesOrdersApiHandler(
            $orders,
            new RoleChecker($database, new PermissionRegistry()),
            static fn (int $t, ?int $p): DealViewer => DealViewer::person((int) $p, true, false),
        );
        TenantContext::setTenantId(1);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
    }

    public function testAnOrderIsTakenOncePerKey(): void
    {
        $body = ['contact_id' => 41, 'idempotency_key' => 'web-1', 'lines' => [['description' => 'Catering', 'price_minor' => 15000]]];
        [$status, $first] = $this->send('create', 11, $body);
        self::assertSame(201, $status);
        self::assertSame('SO-0001', $first['data']['number']);

        [$again, $second] = $this->send('create', 11, $body);
        self::assertSame(200, $again);
        self::assertSame($first['data']['id'], $second['data']['id']);
    }

    public function testAnOrderGoesOnADealThePersonSees(): void
    {
        $db = new InventoryDb($this->pdo);
        $deals = new Deals($db, new Pipelines($db), new SequenceCounters($this->pdo), static fn (int $t): string => 'USD');
        $deal = $deals->create(1, DealViewer::everyone(), 11, ['title' => 'Wedding catering', 'contact_id' => 41])['deal']['id'];
        $lines = ['contact_id' => 41, 'lines' => [['description' => 'Catering', 'price_minor' => 15000]]];

        [$status, $out] = $this->send('create', 12, $lines + ['deal_id' => $deal]);
        self::assertSame([422, 'deal_id'], [$status, $out['details']['field'] ?? null], 'the deal is Amro\'s');
        $own = $this->send('create', 12, $lines)[1]['data']['id'];
        self::assertSame(422, $this->send('update', 12, ['deal_id' => $deal], ['id' => (string) $own])[0]);

        [$status, $order] = $this->send('create', 11, $lines + ['deal_id' => $deal]);
        self::assertSame([201, 'Wedding catering'], [$status, $order['data']['deal_title']]);
        $id = ['id' => (string) $order['data']['id']];
        self::assertNull($this->send('show', 12, [], $id)[1]['data']['deal_title']);
        [$status, $changed] = $this->send('update', 12, ['customer_ref' => 'PO-7', 'deal_id' => $deal], $id);
        self::assertSame([200, $deal, null], [$status, $changed['data']['deal_id'], $changed['data']['deal_title']], 'the deal it was on stays');
    }

    public function testAMistakeNamesTheField(): void
    {
        [$status, $out] = $this->send('create', 11, ['contact_id' => 41, 'lines' => []]);

        self::assertSame(422, $status);
        self::assertSame('lines', $out['details']['field'] ?? null);
    }

    public function testInvoicingAlsoNeedsInvoicesWrite(): void
    {
        $id = $this->send('create', 12, ['contact_id' => 41, 'lines' => [['description' => 'Catering', 'price_minor' => 15000]]])[1]['data']['id'];

        [$refused] = $this->send('invoice', 12, [], ['id' => (string) $id]);
        self::assertSame(403, $refused, 'Awss takes orders but doesn\'t invoice');

        [$status, $out] = $this->send('invoice', 11, [], ['id' => (string) $id]);
        self::assertSame(201, $status);
        self::assertSame('invoiced', $out['data']['status']);
        self::assertSame('draft', $out['invoice']['status']);
        self::assertNull($out['data']['invoices'], 'he makes invoices but was not given the right to read them');

        $this->pdo->prepare("INSERT INTO permissions (name, description, created_at) VALUES (:name, '', CURRENT_TIMESTAMP) ON CONFLICT (name) DO NOTHING")->execute([':name' => CorePermissions::INVOICES_READ]);
        $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT 901, id, CURRENT_TIMESTAMP FROM permissions WHERE name = :name ON CONFLICT DO NOTHING')->execute([':name' => CorePermissions::INVOICES_READ]);
        RoleChecker::clearCache();
        self::assertCount(1, $this->send('show', 11, [], ['id' => (string) $id])[1]['data']['invoices']);
        $seen = $this->send('show', 12, [], ['id' => (string) $id])[1]['data'];
        self::assertSame([null, null], [$seen['invoices'], $seen['invoiced_minor']]);
    }

    public function testAnOrderInAnotherWorkspaceIsNotFound(): void
    {
        $id = $this->send('create', 11, ['contact_id' => 41, 'lines' => [['description' => 'Catering', 'price_minor' => 15000]]])[1]['data']['id'];
        TenantContext::reset();
        TenantContext::setTenantId(2);

        self::assertSame(404, $this->send('show', 11, [], ['id' => (string) $id])[0]);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $params
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function send(string $method, int $profileId, array $body, array $params = []): array
    {
        $request = new Request('POST', '/api/sales/orders', [], (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId];
        $response = $params === [] ? $this->handler->{$method}($request) : $this->handler->{$method}($request, $params);
        $decoded = json_decode($response->getBody(), true);

        return [$response->getStatusCode(), is_array($decoded) ? $decoded : []];
    }
}
