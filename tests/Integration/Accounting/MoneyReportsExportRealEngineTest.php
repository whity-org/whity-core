<?php

declare(strict_types=1);

namespace Tests\Integration\Accounting;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingReports;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\ChartOfAccounts;
use Whity\Core\Accounting\FinancialReports;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\MoneyReports;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Receivables;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Branch\BranchScope;
use Whity\Core\Hooks\HookManager;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\TranslationRepository;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\Report\BranchedReports;
use Whity\Core\Report\InvalidReportQueryException;
use Whity\Core\Report\ReportSourceRegistry;
use Whity\Core\Report\SpreadsheetWriter;
use Whity\Core\Report\WorkspaceReportSource;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\SequenceCounters;

/**
 * The money reports as workspace reports, on a real engine (WHIT-1461): the
 * tables core prints to PDF and writes to Excel carry the same figures as
 * the screens, a branch narrows them to its own lines, the reader's choices
 * are checked, and nothing comes out of another workspace's books.
 */
final class MoneyReportsExportRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AMMAN = 501;
    private const IRBID = 502;
    private const OTHER_WORKSPACES_BRANCH = 503;

    private PDO $pdo;
    private ChartOfAccounts $chart;
    private Ledger $ledger;
    private FinancialReports $financial;
    private MoneyReports $money;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec(
            "INSERT INTO organizational_units (id, tenant_id, name, slug) VALUES
             (501, 1, 'Amman', 'amman'), (502, 1, 'Irbid', 'irbid'), (503, 2, 'Zarqa', 'zarqa')"
        );
        $db = new AccountingDb($this->pdo);
        $hooks = new HookManager();
        $books = new AccountingWorkspace($db, static fn (int $t): string => 'JOD');
        $periods = new Periods($db, $books, $hooks);
        $this->ledger = new Ledger($db, $books, $periods, new SequenceCounters($this->pdo), $hooks);
        $this->chart = new ChartOfAccounts($db, $books);
        $receivables = new Receivables($db, $books);
        $this->financial = new FinancialReports($db, $books, $periods, $receivables);
        $this->money = new MoneyReports($this->financial, $receivables, new AccountingReports($db, $books, $periods), new ServerLabels(new LanguageRegistry(new LanguageRepository($this->pdo), new TranslationRepository($this->pdo), new StaticTenantContextAdapter())));
        TenantContext::setTenantId(1);

        // Amman sells 1,000 into the bank; Irbid pays 300 rent from it.
        $this->post('2025-03-10', '1110', '4100', 1000000, self::AMMAN);
        $this->post('2025-04-05', '6200', '1110', 300000, self::IRBID);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testBranchesAreTheWorkspacesOwn(): void
    {
        self::assertSame([
            ['id' => self::AMMAN, 'name' => 'Amman', 'in_books' => true],
            ['id' => self::IRBID, 'name' => 'Irbid', 'in_books' => true],
        ], $this->financial->branches(1, BranchScope::whole()));
        self::assertTrue($this->financial->isBranch(1, self::AMMAN));
        self::assertFalse($this->financial->isBranch(1, self::OTHER_WORKSPACES_BRANCH));
    }

    public function testABranchNarrowsProfitAndLossAndCashFlow(): void
    {
        self::assertSame(700000, $this->financial->profitAndLoss(1, '2025-01-01', '2025-12-31', BranchScope::whole())['totals']['net_profit_minor']);
        self::assertSame(1000000, $this->financial->profitAndLoss(1, '2025-01-01', '2025-12-31', BranchScope::branch(self::AMMAN))['totals']['net_profit_minor']);
        self::assertSame(-300000, $this->financial->profitAndLoss(1, '2025-01-01', '2025-12-31', BranchScope::branch(self::IRBID))['totals']['net_profit_minor']);

        $amman = $this->financial->cashFlow(1, '2025-01-01', '2025-12-31', BranchScope::branch(self::AMMAN));
        self::assertSame([1000000, 0], [$amman['in_minor'], $amman['out_minor']]);
        self::assertSame(self::AMMAN, $amman['ou_id']);
        $irbid = $this->financial->cashFlow(1, '2025-01-01', '2025-12-31', BranchScope::branch(self::IRBID));
        self::assertSame([0, 300000], [$irbid['in_minor'], $irbid['out_minor']]);
    }

    public function testTheSheetsCarryTheScreensFiguresAsExactDecimals(): void
    {
        $pl = $this->source(MoneyReports::PROFIT_AND_LOSS, ['from' => '2025-01-01', 'to' => '2025-12-31']);
        $rows = $pl->rows(1, self::AMRO, static fn (): bool => true, static fn (): bool => true, 100);
        self::assertSame(['code', 'account', 'amount'], array_map(static fn ($c): string => $c->key, $pl->columns('en')));
        self::assertSame(count($rows), $pl->total(1, self::AMRO, static fn (): bool => true, static fn (): bool => true));
        $net = self::lastRow($rows);
        self::assertSame(['account' => 'Net profit', 'amount' => '700.000'], $net, 'dinars keep three decimals');
        self::assertContains(['code' => '4100', 'account' => $this->accountName('4100'), 'amount' => '1000.000'], $rows);
        self::assertStringStartsWith('Profit and loss, 2025-01-01', $pl->title('en'));

        $amman = $this->source(MoneyReports::PROFIT_AND_LOSS, ['from' => '2025-01-01', 'to' => '2025-12-31', 'ou_id' => (string) self::AMMAN]);
        $ammanRows = $amman->rows(1, self::AMRO, static fn (): bool => true, static fn (): bool => true, 100);
        self::assertSame('1000.000', self::lastRow($ammanRows)['amount']);

        $tb = $this->source(MoneyReports::TRIAL_BALANCE, ['from' => '2025-01-01', 'to' => '2025-12-31']);
        $tbRows = $tb->rows(1, self::AMRO, static fn (): bool => true, static fn (): bool => true, 100);
        $total = self::lastRow($tbRows);
        self::assertSame($total['debit'], $total['credit'], 'the trial balance balances');

        $workbook = SpreadsheetWriter::xlsx($pl->title('en'), $pl->columns('en'), $rows);
        self::assertStringStartsWith("PK\x03\x04", $workbook);
    }

    public function testTheReadersChoicesAreChecked(): void
    {
        foreach ([
            'a date that is not one' => [['from' => '2025-02-30'], 'from'],
            'from after to' => [['from' => '2025-12-31', 'to' => '2025-01-01'], 'from'],
            'a branch that is not a number' => [['ou_id' => 'amman'], 'ou_id'],
        ] as $why => [$query, $field]) {
            try {
                $this->source(MoneyReports::PROFIT_AND_LOSS, $query);
                self::fail($why);
            } catch (InvalidReportQueryException $e) {
                self::assertSame($field, $e->field, $why);
            }
        }
        try {
            $this->source(MoneyReports::AGED_RECEIVABLES, ['basis' => 'paid_date']);
            self::fail('a basis that is not one');
        } catch (InvalidReportQueryException $e) {
            self::assertSame('basis', $e->field);
        }

        $foreign = $this->source(MoneyReports::PROFIT_AND_LOSS, ['ou_id' => (string) self::OTHER_WORKSPACES_BRANCH]);
        try {
            $foreign->rows(1, self::AMRO, static fn (): bool => true, static fn (): bool => true, 100);
            self::fail('reported on another workspace\'s branch');
        } catch (InvalidReportQueryException $e) {
            self::assertSame('ou_id', $e->field);
        }
        $notMine = $this->source(MoneyReports::PROFIT_AND_LOSS, ['ou_id' => (string) self::IRBID]);
        try {
            $notMine->rows(1, self::AMRO, static fn (string $p, ?int $ou = null): bool => $ou !== self::IRBID, static fn (): bool => true, 100);
            self::fail('reported on a branch the caller cannot read');
        } catch (InvalidReportQueryException $e) {
            self::assertSame('ou_id', $e->field);
        }
    }

    public function testAnotherWorkspaceGetsNothing(): void
    {
        $pl = $this->source(MoneyReports::PROFIT_AND_LOSS, ['from' => '2025-01-01', 'to' => '2025-12-31']);
        try {
            // Workspace 1's call naming workspace 2: refused, never workspace 2's figures.
            $pl->rows(2, self::AMRO, static fn (): bool => true, static fn (): bool => true, 100);
            self::fail('ran in a workspace that is not the call\'s');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('workspace of the call', $e->getMessage());
        }

        TenantContext::reset();
        TenantContext::setTenantId(2);
        $theirs = $this->source(MoneyReports::PROFIT_AND_LOSS, ['from' => '2025-01-01', 'to' => '2025-12-31']);
        $rows = $theirs->rows(2, self::AMRO, static fn (): bool => true, static fn (): bool => true, 100);
        self::assertSame('0.000', self::lastRow($rows)['amount']);
    }

    public function testTheMoneyReportsAreListedWithTheirChoices(): void
    {
        $registry = new ReportSourceRegistry();
        foreach ($this->money->keys() as $key) {
            $registry->registerCoreSource('money_' . $key, new WorkspaceReportSource($this->money, $key, 'money_' . $key, $this->branched()));
        }
        $catalogue = array_column($registry->catalogue('en'), null, 'key');
        self::assertSame(['from', 'to', 'ou_id'], $catalogue['money_profit_and_loss']['query']);
        self::assertSame(['as_of', 'basis'], $catalogue['money_aged_receivables']['query']);
        self::assertSame('invoices:read', $catalogue['money_aged_receivables']['required_permission']);
        self::assertSame('bills:read', $catalogue['money_aged_payables']['required_permission']);
        self::assertSame('accounting:read', $catalogue['money_balance_sheet']['required_permission']);
        self::assertSame('core', $catalogue['money_cash_flow']['origin']);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private static function lastRow(array $rows): array
    {
        $last = array_pop($rows);
        self::assertIsArray($last, 'the report has rows');

        return $last;
    }

    /** @param array<string, string> $query */
    private function source(string $key, array $query): WorkspaceReportSource
    {
        $source = (new WorkspaceReportSource(
            $this->money,
            $key,
            'money_' . $key,
            $this->branched(),
            fn (int $tenantId, int $ouId): bool => $this->financial->isBranch($tenantId, $ouId),
        ))->withQuery($query, 'en');
        self::assertInstanceOf(WorkspaceReportSource::class, $source);

        return $source;
    }

    /** Amro reads the whole company. */
    private function branched(): BranchedReports
    {
        return new BranchedReports(new BranchAccess($this->pdo, static fn (): array => [null]));
    }

    private function post(string $date, string $debit, string $credit, int $minor, int $ouId): void
    {
        $this->ledger->post(1, self::AMRO, [
            'journal' => 'GEN',
            'date' => $date,
            'source_type' => 'import',
            'lines' => [
                ['account_id' => $this->id($debit), 'debit_minor' => $minor, 'ou_id' => $ouId],
                ['account_id' => $this->id($credit), 'credit_minor' => $minor, 'ou_id' => $ouId],
            ],
        ]);
    }

    private function id(string $code): int
    {
        return (int) ($this->chart->byCode(1, $code)['id'] ?? 0);
    }

    private function accountName(string $code): string
    {
        return (string) ($this->chart->byCode(1, $code)['name'] ?? '');
    }
}
