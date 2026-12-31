<?php

declare(strict_types=1);

namespace Tests\Integration\Accounting;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\GrantedPermissions;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AccountingBillsApiHandler;
use Whity\Api\AccountingExpensesApiHandler;
use Whity\Api\AccountingInvoicesApiHandler;
use Whity\Api\AccountingPaymentsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\BranchedInvoices;
use Whity\Core\Accounting\Expenses;
use Whity\Core\Accounting\Host\HostAccountingGuard;
use Whity\Core\Accounting\Host\HostInvoices;
use Whity\Core\Accounting\Host\HostPayments;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\Payments;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Receivables;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Agent\ProposalAmounts;
use Whity\Core\Agent\ProposalSubjects;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Chat\ChatRecordLinks;
use Whity\Core\Contacts\ContactLinks;
use Whity\Core\Crm\Activities;
use Whity\Core\Crm\CrmRejectedException;
use Whity\Core\Crm\DealLinks;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Database\SequenceCounters;
use Whity\Sdk\Accounting\AccountingRejected;

/**
 * WHIT-2184: invoices, bills, payments and expense claims by branch, on a
 * real engine and through the real permission resolution. The same bakery as
 * {@see BranchReportsRealEngineTest}: North shop (71) with a kiosk under it
 * (73), and South shop (72).
 */
final class BranchDocumentsRealEngineTest extends TestCase
{
    private const OWNER = 11;
    private const NORTH_MANAGER = 12;
    /** Works with South and the kiosk, so has to say which. */
    private const TWO_SHOPS = 13;

    private PDO $pdo;
    private BranchAccess $access;
    private RoleChecker $roles;
    private Invoices $invoices;
    private Payments $payments;
    private AccountingInvoicesApiHandler $sales;
    private AccountingBillsApiHandler $bills;
    private AccountingPaymentsApiHandler $money;
    private AccountingExpensesApiHandler $claims;
    private Expenses $expenses;
    private HostAccountingGuard $guard;
    /** @var array<string, int> invoice ids by branch */
    private array $sale = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        foreach ([self::OWNER, self::NORTH_MANAGER, self::TWO_SHOPS] as $id) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                VALUES ({$id}, 'Person {$id}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        }
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, name, slug, parent_id) VALUES
            (71, 1, 'North shop', 'north', NULL), (72, 1, 'South shop', 'south', NULL), (73, 1, 'Kiosk', 'kiosk', 71)");
        $this->pdo->exec("INSERT INTO roles (id, name, tenant_id) VALUES (901, 'books', 1), (902, 'staff', 1)");
        foreach (['invoices:read', 'invoices:write', 'bills:read', 'bills:write', 'payments:read', 'payments:write', 'expenses:submit', 'sales_orders:read'] as $permission) {
            $this->pdo->exec("INSERT INTO permissions (name) SELECT '{$permission}' WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = '{$permission}')");
            $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id) SELECT 901, id FROM permissions WHERE name = '{$permission}'");
        }
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status) VALUES
            (11, 1, 901, NULL, 'active'), (12, 1, 902, 71, 'active'), (13, 1, 902, NULL, 'active')");
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier) VALUES (41, 1, 'Example Cafe', true, false), (42, 1, 'Example Mill', false, true)");
        SchemaFromMigrations::syncSequences($this->pdo);

        // North's role on the unit; the third person's two shops, as a resolver would answer them.
        $this->pdo->exec('INSERT INTO ou_role_assignments (tenant_id, ou_id, role_id) VALUES (1, 71, 901)');
        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        RoleChecker::clearCache();
        $this->roles = new RoleChecker(Database::withFactory(fn (): PDO => $this->pdo), $registry);
        $this->access = new BranchAccess($this->pdo, fn (int $profile, int $tenant, string $permission): array => $profile === self::TWO_SHOPS
            ? [72, 73]
            : $this->roles->getPermissionReach($profile, $tenant, $permission));

        $db = new AccountingDb($this->pdo);
        $workspace = new AccountingWorkspace($db, static fn (int $t): string => 'JOD');
        $ledger = new Ledger($db, $workspace, new Periods($db, $workspace), new SequenceCounters($this->pdo));
        $inventory = new InventoryDb($this->pdo);
        $stock = new InventoryWorkspace($inventory);
        $units = new UnitCatalog($inventory, $stock);
        $taxes = new Taxes($db, $workspace);
        $this->invoices = new Invoices(
            $db,
            $workspace,
            $ledger,
            $taxes,
            new ItemService($inventory, $stock, $units, static fn (int $t): string => 'JOD'),
            $units,
            new SequenceCounters($this->pdo),
            static fn (int $t): array => [],
            einvoicing: static fn () => null,
        );
        $this->invoices->useBranches($this->access);
        $this->payments = new Payments($db, $workspace, $ledger, $this->invoices, new SequenceCounters($this->pdo));
        $this->expenses = new Expenses($db, $workspace, $this->invoices, $this->payments);
        $receivables = new Receivables($db, $workspace);
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $has = fn (int $profile, string $permission, int $tenant): bool => $profile === self::TWO_SHOPS || $this->roles->hasPermissionForProfile($profile, $permission, $tenant);
        $this->sales = new AccountingInvoicesApiHandler($this->invoices, $taxes, $settings, $this->access);
        $this->bills = new AccountingBillsApiHandler($this->invoices, $this->payments, $receivables, $settings, $this->access);
        $this->money = new AccountingPaymentsApiHandler($this->payments, $receivables, $this->access);
        $this->claims = new AccountingExpensesApiHandler($this->expenses, $has, $this->access);
        $this->guard = new HostAccountingGuard($db, $has, branches: $this->access);
        TenantContext::setTenantId(1);
        $workspace->ensure(1);

        foreach (['north' => [71], 'south' => [72], 'kiosk' => [73], 'both' => [71, 72], 'none' => [null]] as $name => $ous) {
            $id = (int) $this->invoices->create(1, self::OWNER, $this->body(41, ...$ous))['invoice']['id'];
            $this->invoices->issue(1, $id, self::OWNER);
            $this->sale[$name] = $id;
        }
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        AuditContext::reset();
        RoleChecker::clearCache();
    }

    public function testInvoicesAreListedAndOpenedByBranch(): void
    {
        $all = $this->json($this->sales->list($this->get(self::OWNER)));
        self::assertSame(['data'], array_keys($all), 'nothing is added for somebody who sees the whole company');
        self::assertCount(5, $all['data']);

        $north = $this->json($this->sales->list($this->get(self::NORTH_MANAGER)));
        self::assertEqualsCanonicalizing([$this->sale['north'], $this->sale['kiosk']], array_column($north['data'], 'id'));
        self::assertSame(['Kiosk', 'North shop'], array_column($north['covers'], 'name'));

        foreach ($this->sale as $name => $id) {
            $theirs = in_array($name, ['north', 'kiosk'], true) ? 200 : 404;
            $params = ['id' => (string) $id];
            self::assertSame($theirs, $this->sales->show($this->get(self::NORTH_MANAGER), $params)->getStatusCode(), $name);
            self::assertSame(200, $this->sales->show($this->get(self::OWNER), $params)->getStatusCode(), $name);
        }
        $south = ['id' => (string) $this->sale['south']];
        foreach (['update', 'issue', 'cancel', 'credit'] as $act) {
            self::assertSame(404, $this->sales->{$act}($this->send(self::NORTH_MANAGER, ['reason' => 'x']), $south)->getStatusCode(), $act);
        }
        self::assertSame('issued', $this->invoices->get(1, $this->sale['south'])['status']);
    }

    public function testWhatTheyWriteGoesToTheirBranch(): void
    {
        $made = $this->ok($this->sales->create($this->send(self::NORTH_MANAGER, $this->body(41, null) + ['external_ref' => null])), 201);
        self::assertSame([71], array_column($made['lines'], 'ou_id'));
        self::assertSame(422, $this->sales->create($this->send(self::NORTH_MANAGER, $this->body(41, 72)))->getStatusCode());
        self::assertSame([null], array_column($this->ok($this->sales->create($this->send(self::OWNER, $this->body(41, null))), 201)['lines'], 'ou_id'));

        $which = $this->sales->create($this->send(self::TWO_SHOPS, $this->body(41, null)));
        self::assertSame(422, $which->getStatusCode());
        self::assertStringContainsString('branch_needed', $which->getBody());
        self::assertSame([72], array_column($this->ok($this->sales->create($this->send(self::TWO_SHOPS, $this->body(41, 72))), 201)['lines'], 'ou_id'));
        self::assertSame(['Kiosk', 'South shop'], array_column($this->ok($this->sales->showSettings($this->get(self::TWO_SHOPS)))['branches'], 'name'));
        self::assertArrayNotHasKey('branches', $this->ok($this->sales->showSettings($this->get(self::NORTH_MANAGER))));
        self::assertArrayNotHasKey('branches', $this->ok($this->sales->showSettings($this->get(self::OWNER))));

        // Lines written again without a branch stay where they were.
        $draft = $this->ok($this->sales->create($this->send(self::OWNER, $this->body(41, 72))), 201);
        $again = $this->ok($this->sales->update($this->send(self::OWNER, ['lines' => $this->body(41, null, null, named: false)['lines']]), ['id' => (string) $draft['id']]));
        self::assertSame([72, 72], array_column($again['lines'], 'ou_id'));

        // Made in passing, from an order or a booking.
        self::assertSame([71], array_column($this->invoices->create(1, self::NORTH_MANAGER, $this->body(41, null))['invoice']['lines'], 'ou_id'));
        self::assertSame([null], array_column($this->invoices->create(1, self::TWO_SHOPS, $this->body(41, null))['invoice']['lines'], 'ou_id'));
    }

    public function testBillsAndWhatIsPaidOnThem(): void
    {
        $bill = [];
        foreach ([71, 72] as $ou) {
            $bill[$ou] = (int) $this->invoices->create(1, self::OWNER, ['kind' => 'purchase', 'supplier_number' => 'S-' . $ou] + $this->body(42, $ou, code: '5100'))['invoice']['id'];
            $this->invoices->issue(1, $bill[$ou], self::OWNER);
        }
        self::assertSame([$bill[71]], array_column($this->json($this->bills->list($this->get(self::NORTH_MANAGER)))['data'], 'id'));
        self::assertCount(2, $this->json($this->bills->list($this->get(self::OWNER)))['data']);
        self::assertSame(404, $this->bills->show($this->get(self::NORTH_MANAGER), ['id' => (string) $bill[72]])->getStatusCode());
        $pay = fn (array $more): Response => $this->bills->pay($this->send(self::NORTH_MANAGER, ['contact_id' => 42, 'amount' => '1', 'method' => 'cash'] + $more));
        self::assertSame(422, $pay([])->getStatusCode(), 'a payment that settles nothing');
        self::assertSame(404, $pay(['invoice_id' => $bill[72]])->getStatusCode());
        self::assertSame(201, $pay(['invoice_id' => $bill[71]])->getStatusCode());
    }

    public function testPaymentsGoWithWhatTheySettle(): void
    {
        $paid = [];
        foreach (['north' => [$this->sale['north']], 'south' => [$this->sale['south']], 'mixed' => [$this->sale['north'], $this->sale['south']], 'nothing' => []] as $name => $settles) {
            $payment = $this->payments->receive(1, self::OWNER, ['contact_id' => 41, 'amount' => '2', 'method' => 'cash'])['payment'];
            foreach ($settles as $invoice) {
                $this->payments->allocate(1, (int) $payment['id'], $invoice, 100, self::OWNER);
            }
            $paid[$name] = (int) $payment['id'];
        }
        $north = $this->json($this->money->list($this->get(self::NORTH_MANAGER)));
        self::assertSame([$paid['north']], array_column($north['data'], 'id'));
        self::assertCount(2, $north['covers']);
        self::assertSame(['data'], array_keys($this->json($this->money->list($this->get(self::OWNER)))));
        self::assertCount(4, $this->json($this->money->list($this->get(self::OWNER)))['data']);
        foreach ($paid as $name => $id) {
            self::assertSame($name === 'north' ? 200 : 404, $this->money->show($this->get(self::NORTH_MANAGER), ['id' => (string) $id])->getStatusCode(), $name);
        }
        $allocate = fn (string $payment, string $invoice): int => $this->money->allocate($this->send(self::NORTH_MANAGER, ['invoice_id' => $this->sale[$invoice]]), ['id' => (string) $paid[$payment]])->getStatusCode();
        self::assertSame([404, 404], [$allocate('north', 'south'), $allocate('nothing', 'north')]);
        self::assertSame(200, $allocate('north', 'kiosk'));
        $receive = fn (array $more): int => $this->money->receive($this->send(self::NORTH_MANAGER, ['contact_id' => 41, 'amount' => '1', 'method' => 'cash'] + $more))->getStatusCode();
        self::assertSame([422, 404, 201], [$receive([]), $receive(['invoice_id' => $this->sale['south']]), $receive(['invoice_id' => $this->sale['north']])]);
        self::assertSame(403, $this->money->transfer($this->send(self::NORTH_MANAGER, []))->getStatusCode());
        self::assertSame(422, $this->money->transfer($this->send(self::OWNER, []))->getStatusCode());
    }

    public function testClaimsAreTheClaimantsOrTheirBranchs(): void
    {
        $claim = fn (int $who, ?int $ou): int => (int) $this->expenses->claim(1, $who, ['date' => gmdate('Y-m-d'), 'lines' => [
            ['description' => 'Taxi', 'amount' => '3', 'tax_category' => 'exempt', 'account_code' => '6600', 'ou_id' => $ou],
        ]])['id'];
        $owners = $claim(self::OWNER, null);
        $this->pdo->exec("UPDATE acc_invoice_lines SET ou_id = 72 WHERE invoice_id = {$owners}");
        $own = $claim(self::NORTH_MANAGER, null);
        $listed = $this->json($this->claims->listClaims($this->get(self::NORTH_MANAGER, 'all=true')));
        self::assertSame([[$own], 2], [array_column($listed['data'], 'id'), count($listed['covers'])]);
        $this->pdo->exec("UPDATE acc_invoice_lines SET ou_id = NULL WHERE invoice_id = {$own}");
        self::assertSame([$own], array_column($this->json($this->claims->listClaims($this->get(self::NORTH_MANAGER, 'all=true')))['data'], 'id'), 'their own, whatever its branch');
        self::assertSame(200, $this->bills->show($this->get(self::NORTH_MANAGER), ['id' => (string) $own])->getStatusCode());
        $everyones = $this->json($this->claims->listClaims($this->get(self::OWNER, 'all=true')));
        self::assertSame([['data'], 2], [array_keys($everyones), count($everyones['data'])]);
        self::assertSame(404, $this->claims->showClaim($this->get(self::NORTH_MANAGER), ['id' => (string) $owners])->getStatusCode());
        self::assertSame(200, $this->claims->showClaim($this->get(self::NORTH_MANAGER), ['id' => (string) $own])->getStatusCode());
        self::assertSame(200, $this->claims->showClaim($this->get(self::OWNER), ['id' => (string) $own])->getStatusCode());
        self::assertSame(404, $this->claims->reimburse($this->send(self::NORTH_MANAGER, ['method' => 'cash']), ['id' => (string) $owners])->getStatusCode());
        self::assertSame(403, $this->claims->pettyCash($this->get(self::NORTH_MANAGER))->getStatusCode());
        self::assertSame(200, $this->claims->pettyCash($this->get(self::OWNER))->getStatusCode());
    }

    public function testThePlacesThatQuoteAnInvoice(): void
    {
        $branched = new BranchedInvoices($this->pdo, $this->access);
        self::assertTrue($branched->hidden(1, self::NORTH_MANAGER, 'invoice', $this->sale['south']));
        self::assertFalse($branched->hidden(1, self::NORTH_MANAGER, 'invoice', $this->sale['kiosk']));
        self::assertFalse($branched->hidden(1, self::OWNER, 'invoice', $this->sale['none']));
        self::assertSame('', $branched->readable(1, self::OWNER, 'i'));

        $inventory = new InventoryDb($this->pdo);
        $deals = new Deals($inventory, new Pipelines($inventory), new SequenceCounters($this->pdo), static fn (int $t): string => 'JOD');
        $everyone = DealViewer::everyone();
        $deal = (int) $deals->create(1, $everyone, self::OWNER, ['title' => 'Bread for the year', 'contact_id' => 41])['deal']['id'];
        $links = new DealLinks($inventory, $deals);
        $theirs = fn (int $who): string => $branched->readable(1, $who, 'i');
        foreach (['north', 'south'] as $name) {
            $links->setInvoiceDeal(1, $everyone, $this->sale[$name], $deal, $theirs(self::OWNER));
        }
        self::assertCount(2, $links->invoices(1, $deal, $theirs(self::OWNER)));
        self::assertSame([$this->sale['north']], array_column($links->invoices(1, $deal, $theirs(self::NORTH_MANAGER)), 'id'));
        try {
            $links->setInvoiceDeal(1, $everyone, $this->sale['south'], null, $theirs(self::NORTH_MANAGER));
            self::fail('another branch\'s invoice');
        } catch (CrmRejectedException $e) {
            self::assertSame('invoice_id', $e->extra['field'] ?? null);
        }
        $activities = new Activities($inventory, $deals);
        $onTimeline = static fn (string $sql): array => array_values(array_filter(array_column($activities->timeline(1, $everyone, 'deal', $deal, static fn (string $p): bool => $p === 'invoices:read', invoices: $sql)['items'], 'invoice_id')));
        self::assertCount(2, $onTimeline($theirs(self::OWNER)));
        self::assertSame([$this->sale['north']], $onTimeline($theirs(self::NORTH_MANAGER)));

        $granted = new GrantedPermissions();
        $granted->grants = [self::OWNER => ['invoices:read'], self::NORTH_MANAGER => ['invoices:read']];
        $chat = new ChatRecordLinks($this->pdo, $granted->chatRecordAccess($this->pdo), 'https://app.example.test', $branched);
        $seen = fn (int $who, string $sale): bool => $chat->card(1, $who, ['kind' => 'invoice', 'id' => $this->sale[$sale], 'href' => '/'])['seen'];
        self::assertSame([false, true, true], [$seen(self::NORTH_MANAGER, 'south'), $seen(self::NORTH_MANAGER, 'north'), $seen(self::OWNER, 'south')]);

        $route = static fn (string $tool): string => '/api/accounting/invoices/{id}/send';
        $subjects = new ProposalSubjects($this->pdo, $route, $branched);
        $card = fn (int $who, string $sale): ?string => $subjects->one(1, ['id' => 1, 'tool' => 't', 'arguments' => ['id' => $this->sale[$sale]], 'on_behalf_of_profile_id' => $who]);
        self::assertNull($card(self::NORTH_MANAGER, 'south'));
        self::assertNotNull($card(self::NORTH_MANAGER, 'north'));
        self::assertNotNull($card(self::OWNER, 'south'));
        $amounts = new ProposalAmounts($this->pdo, $branched);
        $amount = fn (int $who, string $sale): ?array => $amounts->of(1, $route(''), ['id' => $this->sale[$sale]], static fn (): bool => true, $who);
        self::assertNull($amount(self::NORTH_MANAGER, 'south'));
        self::assertNotNull($amount(self::NORTH_MANAGER, 'north'));
        self::assertNotNull($amount(self::OWNER, 'south'));

        $all = static fn (string $permission): bool => true;
        self::assertFalse(ContactLinks::mayReadAll(ContactLinks::everyBranch($all, $this->access, 1, self::NORTH_MANAGER)));
        self::assertTrue(ContactLinks::mayReadAll(ContactLinks::everyBranch($all, $this->access, 1, self::OWNER)));
    }

    public function testAPluginShowsAndWritesTheirBranchsOnly(): void
    {
        $invoices = new HostInvoices($this->invoices, $this->guard, 'example');
        $payments = new HostPayments($this->payments, $this->guard, 'example');
        self::assertCount(5, $invoices->list(), 'a job, with nobody acting');
        AuditContext::set(self::NORTH_MANAGER, null);
        self::assertCount(2, $invoices->list());
        $this->refused(404, fn () => $invoices->get($this->sale['south']));
        $this->refused(404, fn () => $invoices->credit($this->sale['south'], self::NORTH_MANAGER));
        $lines = static fn (array $more): array => ['contactId' => 41, 'lines' => [['description' => 'Bread', 'quantity' => '1', 'unitPriceMinor' => 1000, 'taxCategory' => 'exempt'] + $more]];
        $this->refused(403, fn () => $invoices->createDraft($lines(['ouId' => 72]), self::NORTH_MANAGER));
        self::assertGreaterThan(0, $invoices->createDraft($lines([]), self::NORTH_MANAGER)->id);
        $loose = (int) $this->payments->receive(1, self::OWNER, ['contact_id' => 41, 'amount' => '2', 'method' => 'cash'])['payment']['id'];
        $this->refused(404, fn () => $payments->get($loose));
        $this->refused(404, fn () => $payments->allocate($loose, $this->sale['south'], self::NORTH_MANAGER));
        AuditContext::set(self::OWNER, null);
        self::assertCount(6, $invoices->list());
        self::assertSame($loose, $payments->get($loose)->id);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function body(int $contact, ?int $first, ?int $second = -1, string $code = '4100', bool $named = true): array
    {
        $line = static fn (?int $ou): array => ['description' => 'Bread', 'quantity' => '1', 'unit_price_minor' => 10000, 'tax_category' => 'exempt', 'account_code' => $code] + ($named ? ['ou_id' => $ou] : []);

        return ['contact_id' => $contact, 'issue_date' => gmdate('Y-m-d'), 'lines' => array_map($line, $second === -1 ? [$first] : [$first, $second])];
    }

    private function refused(int $status, \Closure $work): void
    {
        try {
            $work();
            self::fail('not theirs');
        } catch (AccountingRejected $e) {
            self::assertSame($status, $e->status);
        }
    }

    private function get(int $who, string $query = ''): Request
    {
        $request = new Request('GET', '/api/accounting/x?' . $query);
        $request->user = (object) ['profile_id' => $who];

        return $request;
    }

    /** @param array<string, mixed> $body */
    private function send(int $who, array $body): Request
    {
        $request = new Request('POST', '/api/accounting/x', ['Content-Type' => 'application/json'], (string) json_encode((object) $body));
        $request->user = (object) ['profile_id' => $who];

        return $request;
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        return json_decode($response->getBody(), true);
    }

    /** @return array<mixed> */
    private function ok(Response $response, int $status = 200): array
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());

        return $this->json($response)['data'];
    }
}
