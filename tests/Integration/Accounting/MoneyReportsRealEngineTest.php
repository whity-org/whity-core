<?php

declare(strict_types=1);

namespace Tests\Integration\Accounting;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Accounting\AccountingRejectedException;
use Whity\Core\Accounting\AccountingReports;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\BooksClosing;
use Whity\Core\Accounting\ChartOfAccounts;
use Whity\Core\Accounting\FinancialReports;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\ManualEntries;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Receivables;
use Whity\Core\Hooks\HookManager;
use Whity\Database\SequenceCounters;
use Whity\Sdk\Hooks\Events;

/**
 * Money reports and closing on a real engine (WHIT-1318 A5, design section 32
 * §3.4, §8): profit and loss, the balance sheet with this year's profit until
 * the year closes, the cash flow that ignores moves between cash and bank,
 * the month-end checklist that blocks on waiting drafts, and year close: one
 * closing entry to Profit kept from past years, the months locked, the
 * closing entry left out of profit and loss and never reversed by hand, and
 * none of it reachable from another workspace.
 */
final class MoneyReportsRealEngineTest extends TestCase
{
    private const AMRO = 11;

    private PDO $pdo;
    private ChartOfAccounts $chart;
    private Ledger $ledger;
    private ManualEntries $manual;
    private Periods $periods;
    private FinancialReports $reports;
    private BooksClosing $closing;
    /** @var list<array<string, mixed>> */
    private array $yearsClosed = [];
    /** @var list<array<string, mixed>> */
    private array $yearsReopened = [];
    /** @var AuditLoggerInterface&object{records: list<array{0: string, 1: array<string, mixed>}>} */
    private AuditLoggerInterface $audit;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $db = new AccountingDb($this->pdo);
        $hooks = new HookManager();
        $hooks->listen(Events::ACCOUNTING_YEAR_CLOSED, function (array $payload): array {
            $this->yearsClosed[] = $payload;

            return $payload;
        });
        $hooks->listen(Events::ACCOUNTING_YEAR_REOPENED, function (array $payload): array {
            $this->yearsReopened[] = $payload;

            return $payload;
        });
        $books = new AccountingWorkspace($db, static fn (int $t): string => 'JOD');
        $this->periods = new Periods($db, $books, $hooks);
        $this->ledger = new Ledger($db, $books, $this->periods, new SequenceCounters($this->pdo), $hooks);
        $this->chart = new ChartOfAccounts($db, $books);
        $this->manual = new ManualEntries($db, $books, $this->ledger);
        $trial = new AccountingReports($db, $books, $this->periods);
        $this->reports = new FinancialReports($db, $books, $this->periods, new Receivables($db, $books));
        $this->audit = new class implements AuditLoggerInterface {
            /** @var list<array{0: string, 1: array<string, mixed>}> */
            public array $records = [];

            public function record(string $action, array $options = []): void
            {
                $this->records[] = [$action, $options];
            }
        };
        $this->closing = new BooksClosing($db, $books, $this->periods, $this->ledger, $trial, null, $hooks, $this->audit);
    }

    public function testProfitAndLossBalanceSheetAndCashFlow(): void
    {
        $this->year2025();

        $pl = $this->reports->profitAndLoss(1, '2025-01-01', '2025-12-31', null, null, true);
        self::assertSame([
            'income_minor' => 1000000,
            'cost_of_sales_minor' => 200000,
            'gross_profit_minor' => 800000,
            'running_costs_minor' => 300000,
            'net_profit_minor' => 500000,
        ], $pl['totals']);
        self::assertSame(['income', 'cost_of_sales', 'running_costs'], array_column($pl['sections'], 'key'));
        self::assertSame('4100', $pl['sections'][0]['rows'][0]['code']);
        self::assertCount(12, $pl['months']);
        self::assertSame(1000000, $pl['months'][2]['income_minor'], 'March');

        // The first half against the same months a year later: nothing then.
        $compared = $this->reports->profitAndLoss(1, '2026-01-01', '2026-06-30', null, 'previous_year');
        self::assertSame('2025-01-01', $compared['compare']['from']);
        self::assertSame(1000000, $compared['compare']['totals']['income_minor']);
        self::assertSame(1000000, $compared['sections'][0]['rows'][0]['compare_minor']);
        self::assertSame(0, $compared['sections'][0]['rows'][0]['amount_minor']);

        $sheet = $this->reports->balanceSheet(1, '2025-12-31');
        self::assertTrue($sheet['balanced']);
        self::assertSame(1000000, $sheet['totals']['assets'], 'bank 800 + cash 400 - stock 200');
        $equity = $sheet['sections'][2]['rows'];
        self::assertSame(['line' => 'profit_this_year', 'amount_minor' => 500000], array_intersect_key(end($equity) ?: [], ['line' => 1, 'amount_minor' => 1]));

        $flow = $this->reports->cashFlow(1, '2025-01-01', '2025-12-31');
        self::assertSame(1500000, $flow['in_minor'], 'the sale and the capital');
        self::assertSame(300000, $flow['out_minor'], 'the rent; cash to the bank is neither');
        self::assertSame(1200000, $flow['closing_minor']);
        self::assertCount(12, $flow['months']);
    }

    public function testAMonthWithAWaitingDraftDoesNotClose(): void
    {
        $this->year2025();
        $draft = $this->manual->create(1, self::AMRO, ['date' => '2025-08-10', 'lines' => [
            ['account_id' => $this->id('6200'), 'debit' => '10'], ['account_id' => $this->id('1110'), 'credit' => '10'],
        ]]);
        $august = $this->periods->periodFor(1, '2025-08-10');

        $check = $this->closing->monthChecklist(1, $august['id']);
        self::assertFalse($check['can_close']);
        self::assertSame(['key' => 'drafts', 'ok' => false, 'blocking' => true, 'count' => 1], $check['items'][0]);
        try {
            $this->closing->closeMonth(1, $august['id'], self::AMRO);
            self::fail('a month with a waiting draft closed');
        } catch (AccountingRejectedException $e) {
            self::assertSame(409, $e->status);
            self::assertSame('checklist', $e->extra['code'] ?? $e->extra['reason'] ?? null);
        }

        $this->manual->cancel(1, $draft['id']);
        self::assertSame('closed', $this->closing->closeMonth(1, $august['id'], self::AMRO)['status']);
    }

    public function testClosingAYearMovesItsProfitAndLocksIt(): void
    {
        $this->year2025();
        $year = $this->closing->years(1);
        $y2025 = array_values(array_filter($year, static fn (array $y): bool => $y['starts_on'] === '2025-01-01'))[0];

        try {
            $this->closing->closeYear(1, $y2025['id'], self::AMRO, '2025-12-31');
            self::fail('a year closed before it ended');
        } catch (AccountingRejectedException $e) {
            self::assertSame(409, $e->status);
            self::assertStringContainsString('after its last day', $e->clientMessage);
        }

        $check = $this->closing->yearChecklist(1, $y2025['id'], '2026-02-01');
        self::assertTrue($check['can_close']);
        self::assertSame(500000, $check['profit_minor']);

        // The last month is closed already, as it usually is: the closing entry still goes in.
        $december = $this->periods->periodFor(1, '2025-12-31');
        $this->periods->close(1, $december['id'], self::AMRO);

        $closed = $this->closing->closeYear(1, $y2025['id'], self::AMRO, '2026-02-01');
        self::assertSame('closed', $closed['status']);
        self::assertNotNull($closed['closing_entry_id']);
        self::assertSame(500000, $this->yearsClosed[0]['profit_minor'] ?? null);

        $entry = $this->ledger->entry(1, (int) $closed['closing_entry_id']);
        self::assertSame('2025-12-31', $entry['date']);
        self::assertSame('year_close', $entry['source_type']);
        $retained = array_values(array_filter($entry['lines'], static fn (array $l): bool => $l['account_code'] === '3300'))[0];
        self::assertSame(500000, $retained['credit_minor']);

        // Profit and loss still shows the year; the balance sheet keeps it in retained earnings.
        self::assertSame(500000, $this->reports->profitAndLoss(1, '2025-01-01', '2025-12-31')['totals']['net_profit_minor']);
        $sheet = $this->reports->balanceSheet(1, '2025-12-31');
        self::assertTrue($sheet['balanced']);
        self::assertSame([], array_values(array_filter($sheet['sections'][2]['rows'], static fn (array $r): bool => isset($r['line']))));
        self::assertSame(500000, array_values(array_filter($sheet['sections'][2]['rows'], static fn (array $r): bool => ($r['code'] ?? '') === '3300'))[0]['amount_minor']);

        foreach ($this->periods->list(1, 2025) as $month) {
            self::assertSame('locked', $month['status']);
        }
        try {
            $this->post('2025-06-15', '6200', '1110', 1000);
            self::fail('posted into a closed year');
        } catch (AccountingRejectedException $e) {
            self::assertSame(409, $e->status);
        }
        try {
            $this->ledger->reverse(1, (int) $closed['closing_entry_id'], self::AMRO);
            self::fail('reversed a closing entry by hand');
        } catch (AccountingRejectedException $e) {
            self::assertSame(409, $e->status);
        }
        try {
            $this->closing->closeYear(1, $y2025['id'], self::AMRO, '2026-02-01');
            self::fail('closed twice');
        } catch (AccountingRejectedException $e) {
            self::assertSame(409, $e->status);
        }

        // The next year starts from retained earnings, with no profit carried as open.
        $this->post('2026-01-10', '1110', '4100', 50000);
        $next = $this->reports->balanceSheet(1, '2026-01-31');
        self::assertTrue($next['balanced']);
        $lines = array_column(array_filter($next['sections'][2]['rows'], static fn (array $r): bool => isset($r['line'])), 'amount_minor', 'line');
        self::assertSame(['profit_this_year' => 50000], $lines);
    }

    public function testAnOwnerReopensAClosedYearAndClosesItAgain(): void
    {
        $this->year2025();
        $y2025 = array_values(array_filter($this->closing->years(1), static fn (array $y): bool => $y['starts_on'] === '2025-01-01'))[0];
        $closed = $this->closing->closeYear(1, $y2025['id'], self::AMRO, '2026-02-01');
        $firstClosing = (int) $closed['closing_entry_id'];

        foreach ([
            'a reason' => fn () => $this->closing->reopenYear(1, $y2025['id'], self::AMRO, '  '),
        ] as $what => $attempt) {
            try {
                $attempt();
                self::fail("reopened without {$what}");
            } catch (AccountingRejectedException $e) {
                self::assertSame('reason', $e->extra['field'] ?? null);
            }
        }

        $reopened = $this->closing->reopenYear(1, $y2025['id'], self::AMRO, 'The accountant found a missing invoice');
        self::assertSame('open', $reopened['status']);
        self::assertNull($reopened['closing_entry_id']);
        self::assertSame('The accountant found a missing invoice', $this->yearsReopened[0]['reason'] ?? null);
        self::assertSame($firstClosing, $this->yearsReopened[0]['closing_entry_id'] ?? null);
        self::assertSame(BooksClosing::AUDIT_YEAR_REOPENED, $this->audit->records[0][0] ?? null, 'the reopening is audited');
        self::assertSame(self::AMRO, $this->audit->records[0][1]['actor_user_id'] ?? null);
        self::assertSame('The accountant found a missing invoice', $this->audit->records[0][1]['metadata']['reason'] ?? null);

        $reversal = $this->ledger->entry(1, (int) $this->yearsReopened[0]['reversal_entry_id']);
        self::assertSame('year_reopen', $reversal['source_type']);
        self::assertSame('2025-12-31', $reversal['date']);
        self::assertSame($firstClosing, $reversal['reverses_entry_id']);
        $retained = array_values(array_filter($reversal['lines'], static fn (array $l): bool => $l['account_code'] === '3300'))[0];
        self::assertSame(500000, $retained['debit_minor'], 'the profit leaves retained earnings');

        foreach ($this->periods->list(1, 2025) as $month) {
            self::assertSame('closed', $month['status'], 'months go from locked to closed, not open');
        }
        // The year reads as before it was closed: profit this year again, and P&L unchanged.
        self::assertSame(500000, $this->reports->profitAndLoss(1, '2025-01-01', '2025-12-31')['totals']['net_profit_minor']);
        $sheet = $this->reports->balanceSheet(1, '2025-12-31');
        self::assertTrue($sheet['balanced']);
        $lines = array_column(array_filter($sheet['sections'][2]['rows'], static fn (array $r): bool => isset($r['line'])), 'amount_minor', 'line');
        self::assertSame(['profit_this_year' => 500000], $lines);

        try {
            $this->closing->reopenYear(1, $y2025['id'], self::AMRO, 'again');
            self::fail('reopened an open year');
        } catch (AccountingRejectedException $e) {
            self::assertSame(409, $e->status);
        }

        // A correction in December, then the year closes again with a new entry.
        $december = $this->periods->periodFor(1, '2025-12-31');
        $this->periods->reopen(1, $december['id'], self::AMRO, 'The missing invoice');
        $this->post('2025-12-20', '1110', '4100', 100000);
        $again = $this->closing->closeYear(1, $y2025['id'], self::AMRO, '2026-02-01');
        self::assertSame('closed', $again['status']);
        self::assertNotSame($firstClosing, $again['closing_entry_id'], 're-closing posts a new closing entry');
        $second = $this->ledger->entry(1, (int) $again['closing_entry_id']);
        $retained = array_values(array_filter($second['lines'], static fn (array $l): bool => $l['account_code'] === '3300'))[0];
        self::assertSame(600000, $retained['credit_minor'], 'the corrected profit');
        self::assertSame(600000, $this->reports->profitAndLoss(1, '2025-01-01', '2025-12-31')['totals']['net_profit_minor']);
        self::assertSame([], array_values(array_filter($this->reports->balanceSheet(1, '2025-12-31')['sections'][2]['rows'], static fn (array $r): bool => isset($r['line']))));
        foreach ($this->periods->list(1, 2025) as $month) {
            self::assertSame('locked', $month['status']);
        }
    }

    public function testAYearDoesNotReopenUnderALaterClosedYear(): void
    {
        $this->post('2024-06-01', '1110', '4100', 10000);
        $this->year2025();
        $years = array_column($this->closing->years(1), null, 'starts_on');
        $this->closing->closeYear(1, $years['2024-01-01']['id'], self::AMRO, '2026-02-01');
        $this->closing->closeYear(1, $years['2025-01-01']['id'], self::AMRO, '2026-02-01');

        try {
            $this->closing->reopenYear(1, $years['2024-01-01']['id'], self::AMRO, 'Late correction');
            self::fail('reopened a year under a later closed one');
        } catch (AccountingRejectedException $e) {
            self::assertSame(409, $e->status);
            self::assertSame('later_year_closed', $e->extra['code'] ?? null);
        }
        try {
            $this->closing->reopenYear(2, $years['2025-01-01']['id'], self::AMRO, 'Not mine');
            self::fail('another workspace reopened the year');
        } catch (AccountingRejectedException $e) {
            self::assertSame(404, $e->status);
        }
        self::assertSame('open', $this->closing->reopenYear(1, $years['2025-01-01']['id'], self::AMRO, 'Newest first')['status']);
        self::assertSame('open', $this->closing->reopenYear(1, $years['2024-01-01']['id'], self::AMRO, 'Then the one before')['status']);
    }

    public function testAnotherWorkspaceSeesNoneOfIt(): void
    {
        $this->year2025();
        $august = $this->periods->periodFor(1, '2025-08-10');
        $year = $this->closing->years(1)[0];

        self::assertSame(0, $this->reports->profitAndLoss(2, '2025-01-01', '2025-12-31')['totals']['income_minor']);
        self::assertSame(0, $this->reports->balanceSheet(2, '2025-12-31')['totals']['assets']);
        self::assertSame(0, $this->reports->cashFlow(2, '2025-01-01', '2025-12-31')['in_minor']);
        self::assertSame(0, $this->reports->overview(2, '2026-02-01')['money']['bank_minor']);
        self::assertNotContains($year['id'], array_column($this->closing->years(2), 'id'));

        foreach ([
            'read a month\'s checklist' => fn () => $this->closing->monthChecklist(2, $august['id']),
            'close a month' => fn () => $this->closing->closeMonth(2, $august['id'], null),
            'read a year\'s checklist' => fn () => $this->closing->yearChecklist(2, $year['id'], '2026-02-01'),
            'close a year' => fn () => $this->closing->closeYear(2, $year['id'], null, '2026-02-01'),
        ] as $what => $attempt) {
            try {
                $attempt();
                self::fail("Workspace 2 could {$what} of workspace 1");
            } catch (AccountingRejectedException $e) {
                self::assertSame(404, $e->status, "a foreign record answers 404 to {$what}");
            }
        }
        self::assertSame('open', $this->closing->years(1)[0]['status'], 'nothing moved');
    }

    public function testTheOverviewSumsCashBankAndThisMonth(): void
    {
        $this->year2025();
        $overview = $this->reports->overview(1, '2025-07-20');
        self::assertSame(400000, $overview['money']['cash_minor']);
        self::assertSame(800000, $overview['money']['bank_minor']);
        self::assertSame(0, $overview['to_collect']['total_minor']);
        self::assertSame('2025-07-01', $overview['this_month']['from']);
        self::assertCount(6, $overview['cash_flow']);
    }

    /**
     * 2025 for Example Bakery, in dinars (thousandths):
     * - March: sold for 1,000 into the bank;
     * - April: rent 300 from the bank;
     * - May: 200 of stock sold at cost;
     * - June: the owner put 500 in cash;
     * - July: 100 of the cash taken to the bank.
     */
    private function year2025(): void
    {
        $this->post('2025-03-10', '1110', '4100', 1000000);
        $this->post('2025-04-05', '6200', '1110', 300000);
        $this->post('2025-05-01', '5100', '1300', 200000);
        $this->post('2025-06-01', '1100', '3100', 500000);
        $this->post('2025-07-01', '1110', '1100', 100000);
    }

    private function post(string $date, string $debit, string $credit, int $minor): void
    {
        $this->ledger->post(1, self::AMRO, [
            'journal' => 'GEN',
            'date' => $date,
            'source_type' => 'import',
            'lines' => [['account_id' => $this->id($debit), 'debit_minor' => $minor], ['account_id' => $this->id($credit), 'credit_minor' => $minor]],
        ]);
    }

    private function id(string $code): int
    {
        return (int) ($this->chart->byCode(1, $code)['id'] ?? 0);
    }
}
