<?php

declare(strict_types=1);

namespace Tests\Integration\Accounting;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AccountingApiHandler;
use Whity\Api\AccountingReportsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingReports;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\BooksClosing;
use Whity\Core\Accounting\ChartOfAccounts;
use Whity\Core\Accounting\FinancialReports;
use Whity\Core\Accounting\Host\HostAccountingGuard;
use Whity\Core\Accounting\Host\HostReports;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\ManualEntries;
use Whity\Core\Accounting\MoneyReports;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Receivables;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Delegation\DelegationRepository;
use Whity\Core\Delegation\DelegationService;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\TranslationRepository;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Report\BranchedReports;
use Whity\Core\Report\Feed\FeedDatasetRegistry;
use Whity\Core\Report\Feed\FeedFilter;
use Whity\Core\Report\Feed\FeedQuery;
use Whity\Core\Report\Feed\FeedQueryException;
use Whity\Core\Report\InvalidReportQueryException;
use Whity\Core\Report\WorkspaceReportSource;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Database\SequenceCounters;
use Whity\Sdk\Accounting\AccountingRejected;

/**
 * WHIT-2181: money reports by branch, on a real engine and through the real
 * permission resolution. A person whose role comes from a unit works with
 * that unit and those below it; a whole-company reader's reports are as
 * they were.
 *
 * The bakery: North shop (71) with a kiosk under it (73), and South shop
 * (72). Sales of 1.000, 0.500 and 70.000 there, and 9.000 with no branch.
 */
final class BranchReportsRealEngineTest extends TestCase
{
    private const OWNER = 11;
    private const NORTH_MANAGER = 12;
    private const SOUTH_STAND_IN = 13;
    private const NORTH = 71;
    private const SOUTH = 72;
    private const KIOSK = 73;
    private const YEAR = 'from=2025-01-01&to=2025-12-31';

    private PDO $pdo;
    private BranchAccess $access;
    private RoleChecker $roles;
    private AccountingReportsApiHandler $reports;
    private AccountingApiHandler $books;
    private FinancialReports $financial;
    private AccountingReports $trial;
    private MoneyReports $money;
    private AccountingDb $db;
    private ChartOfAccounts $chart;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        foreach ([self::OWNER, self::NORTH_MANAGER, self::SOUTH_STAND_IN] as $id) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                VALUES ({$id}, 'Person {$id}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        }
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, name, slug, parent_id) VALUES
            (71, 1, 'North shop', 'north', NULL), (72, 1, 'South shop', 'south', NULL), (73, 1, 'Kiosk', 'kiosk', 71), (81, 2, 'Elsewhere', 'elsewhere', NULL)");
        $this->pdo->exec("INSERT INTO roles (id, name, tenant_id) VALUES (901, 'books', 1), (902, 'staff', 1)");
        foreach (['accounting:read', 'accounting:post', 'accounting:close', 'invoices:read', 'bills:read', 'payments:read'] as $permission) {
            $this->pdo->exec("INSERT INTO permissions (name) SELECT '{$permission}' WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = '{$permission}')");
            $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id) SELECT 901, id FROM permissions WHERE name = '{$permission}'");
        }
        // The owner's own role; North's role, on the unit; a delegation for South.
        $this->pdo->exec('INSERT INTO ou_role_assignments (tenant_id, ou_id, role_id) VALUES (1, 71, 901)');
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status) VALUES
            (11, 1, 901, NULL, 'active'), (12, 1, 902, 71, 'active'), (13, 1, 902, 72, 'active')");
        SchemaFromMigrations::syncSequences($this->pdo);

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        RoleChecker::clearCache();
        $database = Database::withFactory(fn (): PDO => $this->pdo);
        $delegations = new DelegationService(new DelegationRepository($this->pdo), new RoleChecker($database, $registry), $registry);
        $delegations->delegate(1, self::OWNER, DelegationRepository::GRANTEE_PROFILE, self::SOUTH_STAND_IN, ['accounting:read'], self::SOUTH);
        RoleChecker::clearCache();
        $this->roles = new RoleChecker($database, $registry, null, $delegations);
        $this->access = BranchAccess::from($this->pdo, $this->roles);

        $this->db = new AccountingDb($this->pdo);
        $workspace = new AccountingWorkspace($this->db, static fn (int $t): string => 'JOD');
        $periods = new Periods($this->db, $workspace);
        $ledger = new Ledger($this->db, $workspace, $periods, new SequenceCounters($this->pdo));
        $this->chart = new ChartOfAccounts($this->db, $workspace);
        $receivables = new Receivables($this->db, $workspace);
        $this->financial = new FinancialReports($this->db, $workspace, $periods, $receivables);
        $this->trial = new AccountingReports($this->db, $workspace, $periods);
        $this->money = new MoneyReports($this->financial, $receivables, $this->trial, new ServerLabels(new LanguageRegistry(
            new LanguageRepository($this->pdo),
            new TranslationRepository($this->pdo),
            new StaticTenantContextAdapter()
        )));
        $this->reports = new AccountingReportsApiHandler($this->financial, new BooksClosing($this->db, $workspace, $periods, $ledger, $this->trial), $this->trial, $this->db, $workspace, $this->access);
        $this->books = new AccountingApiHandler($workspace, $this->chart, $ledger, new ManualEntries($this->db, $workspace, $ledger), $periods, $this->trial, $this->access);
        TenantContext::setTenantId(1);
        $workspace->ensure(1);

        foreach ([[self::NORTH, 1000], [self::KIOSK, 500], [self::SOUTH, 70000], [null, 9000]] as [$ou, $minor]) {
            $ledger->post(1, self::OWNER, ['journal' => 'GEN', 'date' => '2025-03-10', 'memo' => 'Sales of ' . ($ou ?? 'nobody'), 'source_type' => 'import', 'lines' => [
                ['account_id' => $this->account('1110'), 'debit_minor' => $minor, 'ou_id' => $ou],
                ['account_id' => $this->account('4100'), 'credit_minor' => $minor, 'ou_id' => $ou],
            ]]);
        }
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        AuditContext::reset();
        RoleChecker::clearCache();
    }

    public function testAWholeCompanyReadersReportsAreAsTheyWere(): void
    {
        $all = $this->ok($this->reports->profitAndLoss($this->get(self::OWNER, self::YEAR)));
        self::assertSame(80500, $all['totals']['income_minor'], 'every line, with a branch or without');
        self::assertSame(['from', 'to', 'currency', 'ou_id', 'sections', 'totals'], array_keys($all), 'nothing is added to it');
        self::assertNull($all['ou_id']);

        $north = $this->ok($this->reports->profitAndLoss($this->get(self::OWNER, self::YEAR . '&ou_id=71')));
        self::assertSame([1000, 71], [$north['totals']['income_minor'], $north['ou_id']], 'exactly the branch picked, not those below it');
        self::assertArrayNotHasKey('covers', $north);
        self::assertSame(0, $this->ok($this->reports->profitAndLoss($this->get(self::OWNER, self::YEAR . '&ou_id=999')))['totals']['income_minor']);

        self::assertSame(80500, $this->ok($this->reports->balanceSheet($this->get(self::OWNER, 'as_of=2025-12-31')))['totals']['assets']);
        self::assertSame(80500, $this->ok($this->reports->cashFlow($this->get(self::OWNER, self::YEAR)))['in_minor']);
        self::assertSame(80500, $this->ok($this->books->trialBalance($this->get(self::OWNER, self::YEAR)))['totals']['debit_minor']);
        self::assertCount(4, $this->ok($this->books->listEntries($this->get(self::OWNER))));
        self::assertSame(200, $this->reports->overview($this->get(self::OWNER))->getStatusCode());
        $branches = json_decode($this->reports->branches($this->get(self::OWNER))->getBody(), true);
        self::assertSame(['data'], array_keys($branches));
        self::assertSame([73, 71, 72], array_column($branches['data'], 'id'));
        $csv = $this->reports->exportEntries($this->get(self::OWNER, self::YEAR));
        self::assertSame(9, substr_count($csv->getBody(), "\n"));
        self::assertSame('attachment; filename="entries-2025-01-01-to-2025-12-31.csv"', $csv->getHeaders()['content-disposition']);
        self::assertSame('Profit and loss, 2025-01-01 – 2025-12-31', $this->sheet(self::OWNER, MoneyReports::PROFIT_AND_LOSS)[0]);
    }

    public function testABranchesPersonGetsTheirsAndTheReportSaysSo(): void
    {
        $covers = [['id' => 73, 'name' => 'Kiosk'], ['id' => 71, 'name' => 'North shop']];
        $pl = $this->ok($this->reports->profitAndLoss($this->get(self::NORTH_MANAGER, self::YEAR)));
        self::assertSame(1500, $pl['totals']['income_minor'], 'North and the kiosk under it');
        self::assertSame($covers, $pl['covers']);
        $sheet = $this->ok($this->reports->balanceSheet($this->get(self::NORTH_MANAGER, 'as_of=2025-12-31')));
        self::assertSame([1500, $covers], [$sheet['totals']['assets'], $sheet['covers']]);
        self::assertSame(1500, $this->ok($this->reports->cashFlow($this->get(self::NORTH_MANAGER, self::YEAR)))['closing_minor']);
        self::assertSame(1500, $this->ok($this->books->trialBalance($this->get(self::NORTH_MANAGER, self::YEAR)))['totals']['debit_minor']);
        $statement = $this->ok($this->books->accountStatement($this->get(self::NORTH_MANAGER, self::YEAR), ['id' => (string) $this->account('1110')]));
        self::assertSame([1500, 2], [$statement['closing_minor'], count($statement['lines'])]);

        $kiosk = $this->ok($this->reports->profitAndLoss($this->get(self::NORTH_MANAGER, self::YEAR . '&ou_id=73')));
        self::assertSame([500, [$covers[0]]], [$kiosk['totals']['income_minor'], $kiosk['covers']]);

        $branches = json_decode($this->reports->branches($this->get(self::NORTH_MANAGER))->getBody(), true);
        self::assertSame([[73, 71], true], [array_column($branches['data'], 'id'), $branches['limited']]);
    }

    public function testADelegationForABranchCoversThatBranch(): void
    {
        $pl = $this->ok($this->reports->profitAndLoss($this->get(self::SOUTH_STAND_IN, self::YEAR)));
        self::assertSame([70000, ['South shop']], [$pl['totals']['income_minor'], array_column($pl['covers'], 'name')]);
    }

    public function testAnotherBranchIsRefusedLikeOneThatIsNotThere(): void
    {
        $calls = [
            fn (string $q): Response => $this->reports->profitAndLoss($this->get(self::NORTH_MANAGER, $q)),
            fn (string $q): Response => $this->reports->balanceSheet($this->get(self::NORTH_MANAGER, $q)),
            fn (string $q): Response => $this->reports->cashFlow($this->get(self::NORTH_MANAGER, $q)),
            fn (string $q): Response => $this->reports->exportEntries($this->get(self::NORTH_MANAGER, $q)),
            fn (string $q): Response => $this->reports->exportTrialBalance($this->get(self::NORTH_MANAGER, $q)),
            fn (string $q): Response => $this->books->trialBalance($this->get(self::NORTH_MANAGER, $q)),
        ];
        foreach ($calls as $i => $call) {
            $south = $call('ou_id=72');
            self::assertSame(422, $south->getStatusCode(), 'call ' . $i);
            self::assertSame($south->getBody(), $call('ou_id=999')->getBody());
            self::assertSame($south->getBody(), $call('ou_id=81')->getBody(), 'a unit of another workspace');
        }
    }

    public function testPagesAboutTheWholeCompanyNeedAllOfIt(): void
    {
        $period = (string) $this->first('SELECT id FROM acc_periods WHERE tenant_id = 1 ORDER BY id');
        $year = (string) $this->first('SELECT id FROM acc_fiscal_years WHERE tenant_id = 1 ORDER BY id');
        foreach ([
            $this->reports->overview($this->get(self::NORTH_MANAGER)),
            $this->reports->monthChecklist($this->get(self::NORTH_MANAGER), ['id' => $period]),
            $this->reports->closeMonth($this->get(self::NORTH_MANAGER), ['id' => $period]),
            $this->reports->yearChecklist($this->get(self::NORTH_MANAGER), ['id' => $year]),
            $this->reports->closeYear($this->get(self::NORTH_MANAGER), ['id' => $year]),
        ] as $i => $response) {
            self::assertSame(403, $response->getStatusCode(), 'page ' . $i);
            self::assertStringContainsString('whole_company', $response->getBody());
        }
        self::assertSame(200, $this->reports->monthChecklist($this->get(self::OWNER), ['id' => $period])->getStatusCode());
        self::assertSame(200, $this->reports->yearChecklist($this->get(self::OWNER), ['id' => $year])->getStatusCode());
    }

    public function testEntriesAreThoseOfTheirBranches(): void
    {
        $balance = fn (int $who): int => (int) $this->ok($this->books->showAccount($this->get($who), ['id' => (string) $this->account('4100')]))['balance_minor'];
        self::assertSame([-80500, -1500], [$balance(self::OWNER), $balance(self::NORTH_MANAGER)]);
        $listed = fn (int $who): array => array_column($this->ok($this->books->listAccounts($this->get($who))), 'balance_minor', 'code');
        self::assertSame([-80500, -1500], [$listed(self::OWNER)['4100'], $listed(self::NORTH_MANAGER)['4100']], 'balances cover their branches too');
        $mine = $this->ok($this->books->listEntries($this->get(self::NORTH_MANAGER)));
        self::assertSame(['Sales of 73', 'Sales of 71'], array_column($mine, 'memo'));
        $south = (string) $this->first("SELECT id FROM acc_entries WHERE tenant_id = 1 AND memo = 'Sales of 72'");
        self::assertSame(404, $this->books->showEntry($this->get(self::NORTH_MANAGER), ['id' => $south])->getStatusCode());
        self::assertSame(404, $this->books->reverseEntry($this->send(self::NORTH_MANAGER, ['note' => 'x']), ['id' => $south])->getStatusCode());
        self::assertSame(200, $this->books->showEntry($this->get(self::NORTH_MANAGER), ['id' => (string) $mine[0]['id']])->getStatusCode());
        self::assertSame(200, $this->books->showEntry($this->get(self::OWNER), ['id' => $south])->getStatusCode());
    }

    public function testWhatTheyWriteGoesToTheirBranch(): void
    {
        $lines = fn (?int $ou): array => [
            ['account_id' => $this->account('6200'), 'debit' => '3', 'ou_id' => $ou],
            ['account_id' => $this->account('1110'), 'credit' => '3', 'ou_id' => $ou],
        ];
        $made = $this->ok($this->books->createManualEntry($this->send(self::NORTH_MANAGER, ['date' => '2025-04-01', 'lines' => $lines(null)])), 201);
        self::assertSame([71, 71], array_column($made['lines'], 'ou_id'), 'their own unit when they name none');
        self::assertSame(422, $this->books->createManualEntry($this->send(self::NORTH_MANAGER, ['date' => '2025-04-01', 'lines' => $lines(72)]))->getStatusCode());

        $owners = $this->ok($this->books->createManualEntry($this->send(self::OWNER, ['date' => '2025-04-01', 'lines' => $lines(null)])), 201);
        self::assertSame([null, null], array_column($owners['lines'], 'ou_id'), 'a whole-company writer\'s lines are as they typed them');
        $id = ['id' => (string) $owners['id']];
        self::assertSame(404, $this->books->showManualEntry($this->get(self::NORTH_MANAGER), $id)->getStatusCode());
        self::assertSame(404, $this->books->updateManualEntry($this->send(self::NORTH_MANAGER, ['memo' => 'x']), $id)->getStatusCode());
        self::assertSame(404, $this->books->postManualEntry($this->send(self::NORTH_MANAGER, []), $id)->getStatusCode());
        self::assertSame(404, $this->books->cancelManualEntry($this->send(self::NORTH_MANAGER, []), $id)->getStatusCode());
        self::assertSame([$made['id']], array_column($this->ok($this->books->listManualEntries($this->get(self::NORTH_MANAGER))), 'id'));
        self::assertCount(2, $this->ok($this->books->listManualEntries($this->get(self::OWNER))));
        self::assertSame(200, $this->books->postManualEntry($this->send(self::NORTH_MANAGER, []), ['id' => (string) $made['id']])->getStatusCode());
    }

    public function testFilesCoverTheirBranchesAndAreNamedForIt(): void
    {
        $csv = $this->reports->exportEntries($this->get(self::NORTH_MANAGER, self::YEAR));
        self::assertSame(5, substr_count($csv->getBody(), "\n"), 'a heading and two entries of two lines');
        self::assertStringNotContainsString('70.000', $csv->getBody());
        self::assertStringContainsString('entries-2025-01-01-to-2025-12-31-only-branches-73-71.csv', $csv->getHeaders()['content-disposition']);
        $trial = $this->reports->exportTrialBalance($this->get(self::NORTH_MANAGER, self::YEAR));
        self::assertStringContainsString('1.500', $trial->getBody());
        self::assertStringNotContainsString('80.500', $trial->getBody());

        [$title, $rows] = $this->sheet(self::NORTH_MANAGER, MoneyReports::PROFIT_AND_LOSS);
        self::assertSame('Profit and loss, 2025-01-01 – 2025-12-31 (only Kiosk, North shop)', $title);
        self::assertSame('1.500', $rows[count($rows) - 1]['amount']);
        try {
            $this->sheet(self::NORTH_MANAGER, MoneyReports::PROFIT_AND_LOSS, ['ou_id' => '72']);
            self::fail('another branch');
        } catch (InvalidReportQueryException $e) {
            self::assertSame('ou_id', $e->field);
        }
    }

    public function testInvoicesAndPaymentsFollowTheirLines(): void
    {
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, is_customer) VALUES (41, 1, 'Example Cafe', true)");
        $tax = $this->first('SELECT id FROM acc_tax_codes WHERE tenant_id = 1 ORDER BY id');
        // North's, South's, one of both, and one with no branch.
        foreach ([1 => [71], 2 => [72], 3 => [71, 72], 4 => [null], 5 => [71, null]] as $n => $units) {
            $this->pdo->exec("INSERT INTO acc_invoices (id, tenant_id, kind, number, contact_id, issue_date, due_date, status, currency, total_minor, issued_at)
                VALUES ({$n}, 1, 'sale', 'INV-{$n}', 41, '2025-06-01', '2025-07-01', 'issued', 'JOD', " . (10 ** $n) . ", '2025-06-01 09:00:00')");
            foreach ($units as $i => $unit) {
                $this->pdo->exec('INSERT INTO acc_invoice_lines (tenant_id, invoice_id, line_no, quantity, unit_price_minor, tax_code_id, total_minor, account_id, ou_id)
                    VALUES (1, ' . $n . ', ' . ($i + 1) . ', 1, 10, ' . $tax . ', 10, ' . $this->account('4100') . ', ' . ($unit ?? 'NULL') . ')');
            }
        }
        foreach ([1 => [1], 2 => [2], 3 => [1, 2], 4 => []] as $n => $settles) {
            $this->pdo->exec("INSERT INTO acc_payments (id, tenant_id, direction, number, contact_id, paid_on, amount_minor, currency, method, account_id, status)
                VALUES ({$n}, 1, 'in', 'RCV-{$n}', 41, '2025-08-01', 5, 'JOD', 'cash', " . $this->account('1110') . ", 'posted')");
            foreach ($settles as $invoice) {
                $this->pdo->exec("INSERT INTO acc_allocations (tenant_id, invoice_id, payment_id, amount_minor, allocated_on) VALUES (1, {$invoice}, {$n}, 1, '2025-08-01')");
            }
        }
        $feed = FeedDatasetRegistry::core($this->pdo, $this->access);
        $ids = function (string $set, int $who, string $column = 'id') use ($feed): array {
            $dataset = $feed->get($set);
            self::assertNotNull($dataset);
            $rows = $dataset->page(1, $who, $this->can($who), static fn (): bool => true, new FeedQuery())->rows;
            self::assertCount($dataset->count(1, $who, $this->can($who), static fn (): bool => true, new FeedQuery()), $rows);
            $out = array_column($rows, $column);
            sort($out);

            return $out;
        };
        self::assertSame([1, 5], $ids('Invoices', self::NORTH_MANAGER));
        self::assertSame([1, 2, 3, 4, 5], $ids('Invoices', self::OWNER));
        self::assertSame([1, 5, 5], $ids('InvoiceLines', self::NORTH_MANAGER, 'invoice_id'));
        self::assertSame([1], $ids('Payments', self::NORTH_MANAGER));
        self::assertSame([1, 2, 3, 4], $ids('Payments', self::OWNER));
        self::assertSame([71, 73], $ids('Branches', self::NORTH_MANAGER));
        self::assertSame([71, 71, 73, 73], $ids('JournalLines', self::NORTH_MANAGER, 'branch_id'));
        self::assertCount(8, $ids('JournalLines', self::OWNER));

        [$title, $rows] = $this->sheet(self::NORTH_MANAGER, MoneyReports::AGED_RECEIVABLES);
        self::assertStringEndsWith('(only Kiosk, North shop)', $title);
        self::assertSame('100.008', $rows[count($rows) - 1]['balance'], 'INV-1 and INV-5 less what settled them');
        self::assertSame('111.090', $this->total($this->sheet(self::OWNER, MoneyReports::AGED_RECEIVABLES)[1]));
    }

    public function testTheFeedsReportsNameTheBranchTheyCover(): void
    {
        $feed = FeedDatasetRegistry::core($this->pdo, $this->access);
        self::assertSame([], $feed->registerReports($this->money, 'Money', new BranchedReports($this->access)));
        $dataset = $feed->get('MoneyProfitAndLoss');
        self::assertNotNull($dataset);
        $dates = [new FeedFilter('from', 'eq', '2025-01-01'), new FeedFilter('to', 'eq', '2025-12-31')];
        $load = fn (int $who, FeedFilter ...$more): array => $dataset->page(1, $who, $this->can($who), static fn (): bool => true, new FeedQuery(array_values([...$dates, ...$more])))->rows;
        self::assertSame([null], array_values(array_unique(array_column($load(self::OWNER), 'branch_id'))));
        self::assertSame([72], array_values(array_unique(array_column($load(self::SOUTH_STAND_IN), 'branch_id'))), 'their one branch');
        self::assertSame([71], array_values(array_unique(array_column($load(self::NORTH_MANAGER, new FeedFilter('branch_id', 'eq', 71)), 'branch_id'))));
        foreach ([[], [new FeedFilter('branch_id', 'eq', 72)]] as $filters) {
            try {
                $load(self::NORTH_MANAGER, ...$filters);
                self::fail('several branches unnamed, or another one');
            } catch (FeedQueryException $e) {
                self::assertSame(400, $e->status);
            }
        }
    }

    public function testAPluginsReportNamesABranchForThem(): void
    {
        $host = new HostReports($this->trial, new HostAccountingGuard(
            $this->db,
            fn (int $profileId, string $permission, int $tenantId): bool => $this->roles->hasPermissionForProfile($profileId, $permission, $tenantId),
            branches: $this->access,
        ), $this->financial);
        $debits = static fn (?int $ou): int => array_sum(array_map(static fn (object $r): int => $r->debitMinor, $host->trialBalance('2025-01-01', '2025-12-31', $ou)->rows));
        self::assertSame(80500, $debits(null), 'a job, with nobody acting');
        AuditContext::set(self::OWNER, null);
        self::assertSame(80500, $debits(null));
        AuditContext::set(self::NORTH_MANAGER, null);
        self::assertSame(1000, $debits(71));
        foreach ([null, 72] as $refused) {
            try {
                $debits($refused);
                self::fail('unnamed, or another branch');
            } catch (AccountingRejected $e) {
                self::assertSame(403, $e->status);
            }
        }
    }

    public function testARoleOnTheUnitAboveThemAllIsTheWholeCompany(): void
    {
        $this->pdo->exec('UPDATE organizational_units SET parent_id = 71 WHERE id = 72');
        $pl = $this->ok($this->reports->profitAndLoss($this->get(self::NORTH_MANAGER, self::YEAR)));
        self::assertSame(80500, $pl['totals']['income_minor']);
        self::assertArrayNotHasKey('covers', $pl);
    }

    public function testNobodyAndNoPermissionReadNothing(): void
    {
        self::assertFalse($this->access->seesAll(1, null, 'accounting:read'));
        self::assertSame([], $this->access->scope(1, null, 'accounting:read')->covers());
        self::assertSame([], $this->access->scope(1, self::SOUTH_STAND_IN, 'invoices:read')->covers());
        self::assertSame([], $this->access->scope(2, self::OWNER, 'accounting:read')->covers(), 'another workspace');
        $request = new Request('GET', '/api/accounting/reports/profit-and-loss?' . self::YEAR);
        self::assertSame(0, $this->ok($this->reports->profitAndLoss($request))['totals']['income_minor']);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * @param array<string, string> $query
     * @return array{0: string, 1: list<array<string, mixed>>} the title and the rows, as the document and the workbook get them
     */
    private function sheet(int $who, string $key, array $query = []): array
    {
        $source = (new WorkspaceReportSource(
            $this->money,
            $key,
            'money_' . $key,
            new BranchedReports($this->access),
            fn (int $tenantId, int $ouId): bool => $this->financial->isBranch($tenantId, $ouId),
        ))->withQuery($query + ['from' => '2025-01-01', 'to' => '2025-12-31', 'as_of' => '2025-12-31'], 'en');
        self::assertInstanceOf(WorkspaceReportSource::class, $source);
        $rows = $source->rows(1, $who, $this->can($who), static fn (): bool => true, 500);

        return [$source->title('en'), $rows];
    }

    /** @param list<array<string, mixed>> $rows */
    private function total(array $rows): string
    {
        return (string) $rows[count($rows) - 1]['balance'];
    }

    /** @return callable(string, int|null=): bool */
    private function can(int $who): callable
    {
        return \Whity\Core\RBAC\ScopedPermissionSet::forProfile($this->roles, $who, 1);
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

    /** @return array<mixed> */
    private function ok(Response $response, int $status = 200): array
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'];
    }

    private function first(string $sql): int
    {
        return (int) ($this->db->one($sql)['id'] ?? 0);
    }

    private function account(string $code): int
    {
        return (int) ($this->chart->byCode(1, $code)['id'] ?? 0);
    }
}
