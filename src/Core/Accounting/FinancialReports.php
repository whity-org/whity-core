<?php

declare(strict_types=1);

namespace Whity\Core\Accounting;

use Whity\Core\Branch\BranchScope;
use Whity\Core\Db\DbBool;
use Whity\Core\i18n\LocalizedText;

/**
 * The money reports of phase A5 (WHIT-1318, design section 32 §8): profit and
 * loss, the balance sheet, the simple cash flow and the Money Overview.
 *
 * Everything reads the posted lines; nothing here writes. Amounts are in the
 * books' base currency's minor units, signed the way people read them:
 * income and costs as positive amounts, profit positive when the business
 * made money, what we own and what we owe positive.
 *
 * - Profit and loss leaves out each year's closing entry (§3.4), so a closed
 *   year still shows its income and costs. It can compare with the period
 *   before or the same dates a year earlier, and give each month's totals.
 * - The balance sheet counts every line up to the date, closing entries
 *   included. Until a year is closed its profit has not reached Profit kept
 *   from past years, so the sheet adds it as "This year's profit" (and any
 *   earlier year still open as "Profit from past years not yet closed"); once
 *   closed, those come to nothing and the retained earnings hold it.
 * - Cash flow is money in and out of cash and bank accounts by month. An
 *   entry that only moves money between them (cash to the bank) is neither.
 *
 * What a report covers is a BranchScope the caller makes for its reader
 * (WHIT-2181): the whole company, one branch, or the branches they may read.
 *
 * @phpstan-type ReportAccount array{id: int, parent_id: ?int, code: string, name: string, names: array<string, string>, type: string, subtype: string, role: ?string, is_group: bool}
 */
final class FinancialReports
{
    public const MAX_MONTHS = 24;

    /** How many customers to ask and bills to pay the Overview names (WHIT-2146). */
    private const OVERVIEW_NAMES = 3;

    public function __construct(
        private readonly AccountingDb $db,
        private readonly AccountingWorkspace $workspace,
        private readonly Periods $periods,
        private readonly Receivables $receivables,
    ) {
    }

    /**
     * @param 'previous_period'|'previous_year'|null $compare
     * @return array<string, mixed>
     */
    public function profitAndLoss(int $tenantId, string $from, string $to, BranchScope $branches, ?string $compare = null, bool $months = false): array
    {
        [$from, $to] = self::range($from, $to);
        $this->workspace->ensure($tenantId);
        $accounts = $this->accounts($tenantId);
        $now = $this->sums($tenantId, $from, $to, $branches, true);
        $thenRange = $compare === null ? null : self::comparison($from, $to, $compare);
        $then = $thenRange === null ? null : $this->sums($tenantId, $thenRange[0], $thenRange[1], $branches, true);

        $sections = ['income' => [], 'cost_of_sales' => [], 'running_costs' => []];
        foreach ($accounts as $a) {
            $section = self::plSection($a);
            if ($section === null) {
                continue;
            }
            $amount = self::plAmount($a, $now[$a['id']] ?? [0, 0]);
            $before = $then === null ? null : self::plAmount($a, $then[$a['id']] ?? [0, 0]);
            if ($amount === 0 && ($before ?? 0) === 0) {
                continue;
            }
            $sections[$section][] = self::row($a, $amount) + ($before === null ? [] : ['compare_minor' => $before]);
        }
        $totals = self::plTotals($accounts, $now);
        $result = [
            'from' => $from,
            'to' => $to,
            'currency' => $this->currency($tenantId),
            'ou_id' => $branches->ouId(),
            'sections' => self::sectionList($sections),
            'totals' => $totals,
        ];
        if ($thenRange !== null) {
            $result['compare'] = ['from' => $thenRange[0], 'to' => $thenRange[1], 'kind' => $compare, 'totals' => self::plTotals($accounts, $then ?? [])];
        }
        if ($months) {
            $result['months'] = [];
            foreach (self::monthsIn($from, $to) as [$mFrom, $mTo]) {
                $result['months'][] = ['month' => substr($mFrom, 0, 7), 'from' => $mFrom, 'to' => $mTo]
                    + self::plTotals($accounts, $this->sums($tenantId, $mFrom, $mTo, $branches, true));
            }
        }

        return $branches->stamp($result);
    }

    /**
     * @param 'previous_year'|null $compare
     * @return array<string, mixed>
     */
    public function balanceSheet(int $tenantId, string $asOf, BranchScope $branches, ?string $compare = null): array
    {
        $asOf = Periods::date($asOf, 'as_of');
        $this->workspace->ensure($tenantId);
        $accounts = $this->accounts($tenantId);
        $now = $this->sheet($tenantId, $accounts, $asOf, $branches);
        $then = null;
        if ($compare === 'previous_year') {
            $then = $this->sheet($tenantId, $accounts, self::yearBefore($asOf), $branches);
        }

        $sections = [];
        foreach (['assets', 'liabilities', 'equity'] as $key) {
            $rows = $now['rows'][$key];
            if ($then !== null) {
                $byKey = [];
                foreach ($then['rows'][$key] as $r) {
                    $byKey[$r['key']] = $r['amount_minor'];
                }
                foreach ($rows as &$r) {
                    $r['compare_minor'] = $byKey[$r['key']] ?? 0;
                    unset($byKey[$r['key']]);
                }
                unset($r);
                foreach ($then['rows'][$key] as $r) {
                    if (isset($byKey[$r['key']])) {
                        $rows[] = ['amount_minor' => 0, 'compare_minor' => $r['amount_minor']] + $r;
                    }
                }
            }
            $sections[] = ['key' => $key, 'rows' => array_map(static function (array $r): array {
                unset($r['key']);

                return $r;
            }, $rows), 'total_minor' => $now['totals'][$key]] + ($then === null ? [] : ['compare_minor' => $then['totals'][$key]]);
        }

        $result = [
            'as_of' => $asOf,
            'currency' => $this->currency($tenantId),
            'ou_id' => $branches->ouId(),
            'sections' => $sections,
            'totals' => $now['totals'],
            'balanced' => $now['totals']['assets'] === $now['totals']['liabilities_and_equity'],
        ];
        if ($then !== null) {
            $result['compare'] = ['as_of' => self::yearBefore($asOf), 'kind' => 'previous_year', 'totals' => $then['totals']];
        }

        return $branches->stamp($result);
    }

    /** @return array<string, mixed> */
    public function cashFlow(int $tenantId, string $from, string $to, BranchScope $branches): array
    {
        [$from, $to] = self::range($from, $to);
        $this->workspace->ensure($tenantId);
        $money = $this->moneyAccountIds($tenantId);
        $opening = $this->moneyBalance($tenantId, $money, self::dayBefore($from), $branches);
        $months = [];
        $running = $opening;
        $totalIn = 0;
        $totalOut = 0;
        foreach (self::monthsIn($from, $to) as [$mFrom, $mTo]) {
            [$in, $out] = $this->moneyMoves($tenantId, $money, $mFrom, $mTo, $branches);
            $months[] = [
                'month' => substr($mFrom, 0, 7), 'from' => $mFrom, 'to' => $mTo,
                'opening_minor' => $running, 'in_minor' => $in, 'out_minor' => $out, 'net_minor' => $in - $out,
                'closing_minor' => $running + $in - $out,
            ];
            $running += $in - $out;
            $totalIn += $in;
            $totalOut += $out;
        }

        return $branches->stamp([
            'from' => $from,
            'to' => $to,
            'currency' => $this->currency($tenantId),
            'ou_id' => $branches->ouId(),
            'opening_minor' => $opening,
            'in_minor' => $totalIn,
            'out_minor' => $totalOut,
            'closing_minor' => $running,
            'months' => $months,
        ]);
    }

    /**
     * The workspace's branches (organisational units) for the branch picker
     * on Money › Reports (WHIT-1461), by name. `in_books` says whether any
     * line names the branch, so the picker can put those first. A reader who
     * works with some branches is offered only those.
     *
     * @return list<array{id: int, name: string, in_books: bool}>
     */
    public function branches(int $tenantId, BranchScope $branches): array
    {
        $rows = $this->db->all(
            'SELECT ou.id, ou.name,
                    CASE WHEN EXISTS (SELECT 1 FROM acc_lines l WHERE l.tenant_id = ou.tenant_id AND l.ou_id = ou.id) THEN 1 ELSE 0 END AS in_books
               FROM organizational_units ou
              WHERE ou.tenant_id = :tenant_id' . $branches->sql('ou.id') . '
              ORDER BY ou.name, ou.id',
            [':tenant_id' => $tenantId]
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'in_books' => (int) $r['in_books'] === 1,
        ], $rows);
    }

    /** Whether a unit id is one of this workspace's branches. */
    public function isBranch(int $tenantId, int $ouId): bool
    {
        return $this->db->one(
            'SELECT id FROM organizational_units WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $ouId]
        ) !== null;
    }

    /**
     * Money › Overview (`TplMoney`): what is in the bank and in cash, what is
     * to collect (and how much is late), what is to pay, the sales tax owed on
     * the books, this month's profit, and money in and out over six months.
     * It is the whole company's: what is in the bank, what is owed and the tax
     * have no branch, so the caller asks for whole-company access first.
     *
     * `ask_first` and `pay_next` (WHIT-2146) name the invoices and bills due
     * first. They are the documents themselves, so the caller says who may read
     * them; for anyone else they are null, which is not the same as none.
     *
     * @return array<string, mixed>
     */
    public function overview(int $tenantId, string $today, bool $invoices = false, bool $bills = false): array
    {
        $today = Periods::date($today, 'as_of');
        $this->workspace->ensure($tenantId);
        $accounts = $this->accounts($tenantId);
        $all = $this->sums($tenantId, '0001-01-01', $today, BranchScope::whole(), false);
        $byRole = static function (string $role) use ($accounts, $all): int {
            foreach ($accounts as $a) {
                if ($a['role'] === $role) {
                    [$d, $c] = $all[$a['id']] ?? [0, 0];

                    return $d - $c;
                }
            }

            return 0;
        };
        $cash = 0;
        $bank = 0;
        foreach ($accounts as $a) {
            if ($a['type'] === 'asset' && !$a['is_group'] && in_array($a['subtype'], ['cash', 'bank'], true)) {
                [$d, $c] = $all[$a['id']] ?? [0, 0];
                if ($a['subtype'] === 'cash') {
                    $cash += $d - $c;
                } else {
                    $bank += $d - $c;
                }
            }
        }
        $receivable = $this->receivables->aged($tenantId, $today, BranchScope::whole(), null, 'sale');
        $payable = $this->receivables->aged($tenantId, $today, BranchScope::whole(), null, 'purchase');
        $late = static fn (array $totals): int => (int) ($totals['days_1_30'] ?? 0) + (int) ($totals['days_31_60'] ?? 0)
            + (int) ($totals['days_61_90'] ?? 0) + (int) ($totals['days_over_90'] ?? 0);
        $lateCount = function (string $kind) use ($tenantId, $today): int {
            $row = $this->db->one(
                "SELECT COUNT(*) AS n FROM acc_invoices
                  WHERE tenant_id = :tenant_id AND kind = :kind AND status IN ('issued', 'partly_paid') AND due_date < :today",
                [':tenant_id' => $tenantId, ':kind' => $kind, ':today' => $today]
            );

            return (int) ($row['n'] ?? 0);
        };
        $monthStart = substr($today, 0, 8) . '01';
        $lastMonth = [self::monthsBack($monthStart, 1), self::dayBefore($monthStart)];
        $lastMonthSums = $this->sums($tenantId, $lastMonth[0], $lastMonth[1], BranchScope::whole(), true);
        $sixMonthsAgo = self::monthsBack($monthStart, 5);
        $flow = $this->cashFlow($tenantId, $sixMonthsAgo, $today, BranchScope::whole());

        return [
            'as_of' => $today,
            'currency' => $this->currency($tenantId),
            'money' => [
                'cash_minor' => $cash,
                'bank_minor' => $bank,
                'cheques_to_collect_minor' => $byRole('cheques_to_collect'),
                'at_providers_minor' => $byRole('provider_clearing'),
            ],
            'to_collect' => [
                'total_minor' => (int) $receivable['totals']['balance_minor'],
                'late_minor' => $late($receivable['totals']),
                'late_count' => $lateCount('sale'),
                'not_due_minor' => (int) $receivable['totals']['not_due'],
                'credit_minor' => (int) $receivable['totals']['credit_minor'],
            ],
            'to_pay' => [
                // What we owe is a credit balance; aged payables already read it as owed.
                'total_minor' => (int) $payable['totals']['balance_minor'],
                'late_minor' => $late($payable['totals']),
                'late_count' => $lateCount('purchase'),
                'not_due_minor' => (int) $payable['totals']['not_due'],
                'credit_minor' => (int) $payable['totals']['credit_minor'],
            ],
            'sales_tax' => [
                // Collected less reclaimable, plus anything already moved to Sales tax to pay.
                'due_minor' => -$byRole('sales_tax_output') - $byRole('sales_tax_input') - $byRole('sales_tax_payable'),
            ],
            'this_month' => ['from' => $monthStart, 'to' => $today] + self::plTotals($accounts, $this->sums($tenantId, $monthStart, $today, BranchScope::whole(), true)),
            // The whole month before, or null when nothing was posted in it.
            'last_month' => $lastMonthSums === [] ? null : ['from' => $lastMonth[0], 'to' => $lastMonth[1]] + self::plTotals($accounts, $lastMonthSums),
            'cash_flow' => $flow['months'],
            'ask_first' => $invoices ? $this->dueFirst($tenantId, 'sale', $today) : null,
            'pay_next' => $bills ? $this->dueFirst($tenantId, 'purchase', $today) : null,
        ];
    }

    // ── the pieces ─────────────────────────────────────────────────────────

    /**
     * The open invoices or bills due first: the oldest late one, then the ones
     * due soonest. Reads idx_acc_invoices_status.
     *
     * @param 'sale'|'purchase' $kind
     * @return list<array{id: int, number: ?string, contact_id: int, contact_name: string, due_date: ?string, due_in_days: ?int, owed_minor: int, currency: string}>
     */
    private function dueFirst(int $tenantId, string $kind, string $today): array
    {
        $rows = $this->db->all(
            "SELECT i.id, i.number, i.supplier_number, i.contact_id, c.name AS contact_name, i.due_date, i.currency,
                    i.total_minor - i.paid_minor - i.credited_minor AS owed
               FROM acc_invoices i JOIN contacts c ON c.id = i.contact_id AND c.tenant_id = i.tenant_id
              WHERE i.tenant_id = :tenant_id AND i.kind = :kind AND i.status IN ('issued', 'partly_paid')
                AND i.issue_date <= :today AND i.total_minor - i.paid_minor - i.credited_minor > 0
              ORDER BY CASE WHEN i.due_date IS NULL THEN 1 ELSE 0 END, i.due_date, i.id
              LIMIT " . self::OVERVIEW_NAMES,
            [':tenant_id' => $tenantId, ':kind' => $kind, ':today' => $today]
        );
        $now = new \DateTimeImmutable($today);
        // A supplier's bill is known by the supplier's own number.
        $text = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;

        return array_map(static function (array $r) use ($kind, $now, $text): array {
            $due = is_string($r['due_date']) && $r['due_date'] !== '' ? substr($r['due_date'], 0, 10) : null;

            return [
                'id' => (int) $r['id'],
                'number' => $kind === 'purchase' ? ($text($r['supplier_number']) ?? $text($r['number'])) : $text($r['number']),
                'contact_id' => (int) $r['contact_id'],
                'contact_name' => (string) $r['contact_name'],
                'due_date' => $due,
                'due_in_days' => $due === null ? null : (int) $now->diff(new \DateTimeImmutable($due))->format('%r%a'),
                'owed_minor' => (int) $r['owed'],
                'currency' => (string) $r['currency'],
            ];
        }, $rows);
    }

    /**
     * Each account's debits and credits for the dates. `$withoutClosing`
     * leaves out the years' closing entries (the profit and loss reads that).
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private function sums(int $tenantId, string $from, string $to, BranchScope $branches, bool $withoutClosing): array
    {
        if ($from > $to) {
            return [];
        }
        $where = 'l.tenant_id = :tenant_id AND l.entry_date >= :from AND l.entry_date <= :to';
        $params = [':tenant_id' => $tenantId, ':from' => $from, ':to' => $to];
        $where .= $branches->sql('l.ou_id');
        if ($withoutClosing) {
            $where .= ' AND NOT EXISTS (SELECT 1 FROM acc_fiscal_years y WHERE y.tenant_id = l.tenant_id AND y.closing_entry_id = l.entry_id)';
        }
        $out = [];
        foreach ($this->db->all(
            'SELECT l.account_id, SUM(l.debit_minor) AS debit, SUM(l.credit_minor) AS credit FROM acc_lines l
              WHERE ' . $where . ' GROUP BY l.account_id',
            $params
        ) as $r) {
            $out[(int) $r['account_id']] = [(int) $r['debit'], (int) $r['credit']];
        }

        return $out;
    }

    /**
     * The balance sheet's rows and totals at a date.
     *
     * @param list<ReportAccount> $accounts
     * @return array{rows: array<string, list<array<string, mixed>>>, totals: array<string, int>}
     */
    private function sheet(int $tenantId, array $accounts, string $asOf, BranchScope $branches): array
    {
        $all = $this->sums($tenantId, '0001-01-01', $asOf, $branches, false);
        $yearStart = $this->periods->yearStart($tenantId, $asOf);
        $thisYear = $this->sums($tenantId, $yearStart, $asOf, $branches, false);
        $rows = ['assets' => [], 'liabilities' => [], 'equity' => []];
        $totals = ['assets' => 0, 'liabilities' => 0, 'equity' => 0];
        $profitBefore = 0;
        $profitNow = 0;
        foreach ($accounts as $a) {
            if ($a['is_group']) {
                continue;
            }
            [$d, $c] = $all[$a['id']] ?? [0, 0];
            if ($a['type'] === 'income' || $a['type'] === 'expense') {
                [$yd, $yc] = $thisYear[$a['id']] ?? [0, 0];
                $profitNow += $yc - $yd;
                $profitBefore += ($c - $yc) - ($d - $yd);
                continue;
            }
            $section = $a['type'] === 'asset' ? 'assets' : ($a['type'] === 'liability' ? 'liabilities' : 'equity');
            $amount = $section === 'assets' ? $d - $c : $c - $d;
            if ($amount === 0) {
                continue;
            }
            $rows[$section][] = ['key' => 'a' . $a['id']] + self::row($a, $amount);
            $totals[$section] += $amount;
        }
        if ($profitBefore !== 0) {
            $rows['equity'][] = ['key' => 'profit_past_years', 'line' => 'profit_past_years', 'amount_minor' => $profitBefore];
            $totals['equity'] += $profitBefore;
        }
        if ($profitNow !== 0) {
            $rows['equity'][] = ['key' => 'profit_this_year', 'line' => 'profit_this_year', 'amount_minor' => $profitNow];
            $totals['equity'] += $profitNow;
        }
        $totals['liabilities_and_equity'] = $totals['liabilities'] + $totals['equity'];

        return ['rows' => $rows, 'totals' => $totals];
    }

    /** @return list<int> cash and bank accounts that take lines */
    private function moneyAccountIds(int $tenantId): array
    {
        $ids = [];
        foreach ($this->accounts($tenantId) as $a) {
            if ($a['type'] === 'asset' && !$a['is_group'] && in_array($a['subtype'], ['cash', 'bank'], true)) {
                $ids[] = $a['id'];
            }
        }

        return $ids;
    }

    /** @param list<int> $ids */
    private function moneyBalance(int $tenantId, array $ids, string $asOf, BranchScope $branches): int
    {
        if ($ids === []) {
            return 0;
        }
        $params = [':tenant_id' => $tenantId, ':as_of' => $asOf];
        $row = $this->db->one(
            'SELECT COALESCE(SUM(debit_minor), 0) - COALESCE(SUM(credit_minor), 0) AS net FROM acc_lines
              WHERE tenant_id = :tenant_id AND entry_date <= :as_of AND account_id IN (' . implode(', ', array_map('intval', $ids)) . ')' . $branches->sql('ou_id'),
            $params
        );

        return (int) ($row['net'] ?? 0);
    }

    /**
     * Money in and out of cash and bank in the dates, by entry, so an entry
     * that only moves money between them nets to nothing.
     *
     * @param list<int> $ids
     * @return array{0: int, 1: int}
     */
    private function moneyMoves(int $tenantId, array $ids, string $from, string $to, BranchScope $branches): array
    {
        if ($ids === []) {
            return [0, 0];
        }
        $in = 0;
        $out = 0;
        $params = [':tenant_id' => $tenantId, ':from' => $from, ':to' => $to];
        foreach ($this->db->all(
            'SELECT entry_id, SUM(debit_minor) - SUM(credit_minor) AS net FROM acc_lines
              WHERE tenant_id = :tenant_id AND entry_date >= :from AND entry_date <= :to
                AND account_id IN (' . implode(', ', array_map('intval', $ids)) . ')' . $branches->sql('ou_id') . '
              GROUP BY entry_id',
            $params
        ) as $r) {
            $net = (int) $r['net'];
            if ($net > 0) {
                $in += $net;
            } else {
                $out -= $net;
            }
        }

        return [$in, $out];
    }

    /** @return list<ReportAccount> */
    private function accounts(int $tenantId): array
    {
        $out = [];
        foreach ($this->db->all(
            'SELECT id, parent_id, code, name, names, type, subtype, role, is_group FROM acc_accounts
              WHERE tenant_id = :tenant_id ORDER BY sort_order, code',
            [':tenant_id' => $tenantId]
        ) as $a) {
            $out[] = [
                'id' => (int) $a['id'],
                'parent_id' => AccountingDb::int($a['parent_id']),
                'code' => (string) $a['code'],
                'name' => (string) $a['name'],
                'names' => LocalizedText::decode($a['names']),
                'type' => (string) $a['type'],
                'subtype' => (string) $a['subtype'],
                'role' => $a['role'] === null ? null : (string) $a['role'],
                'is_group' => DbBool::of($a['is_group']),
            ];
        }

        return $out;
    }

    private function currency(int $tenantId): string
    {
        return (string) $this->workspace->books($tenantId)['base_currency'];
    }

    /**
     * @param array{id: int, code: string, name: string, names: array<string, string>} $a
     * @return array<string, mixed>
     */
    private static function row(array $a, int $amount): array
    {
        return ['account_id' => $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'names' => $a['names'], 'amount_minor' => $amount];
    }

    /** @param array{type: string, subtype: string, is_group: bool} $a */
    private static function plSection(array $a): ?string
    {
        if ($a['is_group']) {
            return null;
        }
        if ($a['type'] === 'income') {
            return 'income';
        }
        if ($a['type'] === 'expense') {
            return $a['subtype'] === 'cost_of_sales' ? 'cost_of_sales' : 'running_costs';
        }

        return null;
    }

    /**
     * Income reads credit less debit; costs debit less credit.
     *
     * @param array{type: string} $a
     * @param array{0: int, 1: int} $sum
     */
    private static function plAmount(array $a, array $sum): int
    {
        return $a['type'] === 'income' ? $sum[1] - $sum[0] : $sum[0] - $sum[1];
    }

    /**
     * @param list<ReportAccount> $accounts
     * @param array<int, array{0: int, 1: int}> $sums
     * @return array{income_minor: int, cost_of_sales_minor: int, gross_profit_minor: int, running_costs_minor: int, net_profit_minor: int}
     */
    private static function plTotals(array $accounts, array $sums): array
    {
        $t = ['income' => 0, 'cost_of_sales' => 0, 'running_costs' => 0];
        foreach ($accounts as $a) {
            $section = self::plSection($a);
            if ($section !== null) {
                $t[$section] += self::plAmount($a, $sums[$a['id']] ?? [0, 0]);
            }
        }
        $gross = $t['income'] - $t['cost_of_sales'];

        return [
            'income_minor' => $t['income'],
            'cost_of_sales_minor' => $t['cost_of_sales'],
            'gross_profit_minor' => $gross,
            'running_costs_minor' => $t['running_costs'],
            'net_profit_minor' => $gross - $t['running_costs'],
        ];
    }

    /**
     * @param array<string, list<array<string, mixed>>> $sections
     * @return list<array{key: string, rows: list<array<string, mixed>>, total_minor: int}>
     */
    private static function sectionList(array $sections): array
    {
        $out = [];
        foreach ($sections as $key => $rows) {
            $out[] = ['key' => $key, 'rows' => $rows, 'total_minor' => array_sum(array_column($rows, 'amount_minor'))];
        }

        return $out;
    }

    /** @return array{0: string, 1: string} */
    private static function range(string $from, string $to): array
    {
        $from = Periods::date($from, 'from');
        $to = Periods::date($to, 'to');
        if ($from > $to) {
            throw AccountingRejectedException::field('from', 'from is on or before to')->because('dates_order');
        }
        if (count(self::monthsIn($from, $to)) > self::MAX_MONTHS) {
            throw AccountingRejectedException::field('to', 'A report covers at most ' . self::MAX_MONTHS . ' months')->because('report_months', ['limit' => self::MAX_MONTHS]);
        }

        return [$from, $to];
    }

    /**
     * The dates to compare with: the same length just before, or the same
     * dates a year earlier.
     *
     * @return array{0: string, 1: string}
     */
    private static function comparison(string $from, string $to, string $kind): array
    {
        if ($kind === 'previous_year') {
            return [self::yearBefore($from), self::yearBefore($to)];
        }
        if ($kind !== 'previous_period') {
            throw AccountingRejectedException::field('compare', 'compare is previous_period or previous_year');
        }
        $start = new \DateTimeImmutable($from);
        $end = new \DateTimeImmutable($to);
        // Whole months compare with the same number of whole months before.
        if ($start->format('d') === '01' && $end->format('Y-m-d') === $end->modify('last day of this month')->format('Y-m-d')) {
            $months = count(self::monthsIn($from, $to));
            $thenStart = $start->modify('-' . $months . ' months');

            return [$thenStart->format('Y-m-d'), $start->modify('-1 day')->format('Y-m-d')];
        }
        $days = (int) $start->diff($end)->days + 1;

        return [$start->modify('-' . $days . ' days')->format('Y-m-d'), $start->modify('-1 day')->format('Y-m-d')];
    }

    /** @return list<array{0: string, 1: string}> each month's first and last day inside the range */
    private static function monthsIn(string $from, string $to): array
    {
        $out = [];
        $cursor = new \DateTimeImmutable(substr($from, 0, 8) . '01');
        $guard = 0;
        while ($cursor->format('Y-m-d') <= $to && $guard++ < 1200) {
            $first = max($from, $cursor->format('Y-m-d'));
            $last = min($to, $cursor->modify('last day of this month')->format('Y-m-d'));
            $out[] = [$first, $last];
            $cursor = $cursor->modify('first day of next month');
        }

        return $out;
    }

    private static function yearBefore(string $date): string
    {
        $d = new \DateTimeImmutable($date);
        $then = $d->modify('-1 year');
        // 29 February a year back is 28 February, not 1 March.
        if ($then->format('m') !== $d->format('m')) {
            $then = $then->modify('last day of previous month');
        }

        return $then->format('Y-m-d');
    }

    private static function monthsBack(string $monthStart, int $months): string
    {
        return (new \DateTimeImmutable($monthStart))->modify('-' . $months . ' months')->format('Y-m-d');
    }

    private static function dayBefore(string $date): string
    {
        return (new \DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
    }
}
