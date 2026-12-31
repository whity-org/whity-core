<?php

declare(strict_types=1);

namespace Whity\Core\Accounting;

use Whity\Core\Branch\BranchScope;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\Money\Currency;
use Whity\Core\Report\BranchAwareReports;
use Whity\Core\Report\InvalidReportQueryException;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Accounting\ReportQuery;
use Whity\Sdk\Accounting\ReportSheet;
use Whity\Sdk\Contribute\WorkspaceReports;

/**
 * Core's money reports as tables (WHIT-1461, design section 32 §8, §10.3):
 * the default {@see WorkspaceReports}. The same figures Money › Reports shows,
 * laid out for a printed page and a spreadsheet: profit and loss, balance
 * sheet, cash flow, who owes you, whom you owe, and the trial balance.
 *
 * Every figure comes from the services the screens read (FinancialReports,
 * Receivables, AccountingReports), so a PDF or a workbook never disagrees
 * with the screen it was made from. Amounts are exact decimals in the books'
 * currency.
 *
 * The workspace is the one the call runs in (TenantContext), never an
 * argument; with none, there are no books and the report refuses.
 *
 * @i18n-keys admin
 *   money.aged.d0 = 0–30 days
 *   money.aged.credit = Paid ahead
 *   money.aged.byInvoiceDate = by invoice date
 *   money.aged.byDueDate = by due date
 *   money.column.code = Code
 *   money.trialBalance.openingDebit = Opening debit
 *   money.trialBalance.openingCredit = Opening credit
 *   money.trialBalance.debit = Debit
 *   money.trialBalance.credit = Credit
 *   money.trialBalance.closingDebit = Closing debit
 *   money.trialBalance.closingCredit = Closing credit
 *   money.report.onlyBranches = only {branches}
 */
final class MoneyReports implements BranchAwareReports
{
    public const PROFIT_AND_LOSS = 'profit_and_loss';
    public const BALANCE_SHEET = 'balance_sheet';
    public const CASH_FLOW = 'cash_flow';
    public const AGED_RECEIVABLES = 'aged_receivables';
    public const AGED_PAYABLES = 'aged_payables';
    public const TRIAL_BALANCE = 'trial_balance';

    private const DOMAIN = 'admin';

    public function __construct(
        private readonly FinancialReports $financial,
        private readonly Receivables $receivables,
        private readonly AccountingReports $reports,
        private readonly ServerLabels $labels,
    ) {
    }

    public function keys(): array
    {
        return [self::PROFIT_AND_LOSS, self::BALANCE_SHEET, self::CASH_FLOW, self::AGED_RECEIVABLES, self::AGED_PAYABLES, self::TRIAL_BALANCE];
    }

    public function label(string $key, string $language): string
    {
        unset($language); // ServerLabels answers in the request's language, which is $language.

        return match ($key) {
            self::PROFIT_AND_LOSS => $this->t('money.report.pl', 'Profit and loss'),
            self::BALANCE_SHEET => $this->t('money.report.bs', 'Balance sheet'),
            self::CASH_FLOW => $this->t('money.report.cash', 'Cash flow'),
            self::AGED_RECEIVABLES => $this->t('money.report.owed', 'Who owes you'),
            self::AGED_PAYABLES => $this->t('money.report.owing', 'Whom you owe'),
            self::TRIAL_BALANCE => $this->t('money.trialBalance.title', 'Trial balance'),
            default => throw AccountingRejectedException::notFound('Report'),
        };
    }

    /**
     * "Profit and loss, 2026-12-01 – 2026-12-06": the report's name and its
     * dates. In Arabic the dates are a left-to-right run inside right-to-left
     * text, so they sit between Unicode isolates (LRI ... PDI); without them the
     * bidi algorithm reorders the two dates around the dash and the range
     * reads backwards on the PDF (WHIT-1537). Arabic also takes its own comma.
     */
    public static function heading(string $label, string $dates, string $language): string
    {
        if (!str_starts_with(strtolower($language), 'ar')) {
            return $label . ', ' . $dates;
        }

        return $label . '، ' . "\u{2066}" . $dates . "\u{2069}";
    }

    public function permission(string $key): string
    {
        return match ($key) {
            self::AGED_RECEIVABLES => 'invoices:read',
            self::AGED_PAYABLES => 'bills:read',
            default => 'accounting:read',
        };
    }

    public function queryKeys(string $key): array
    {
        return match ($key) {
            self::PROFIT_AND_LOSS, self::CASH_FLOW, self::TRIAL_BALANCE => ['from', 'to', 'ou_id'],
            self::BALANCE_SHEET => ['as_of', 'ou_id'],
            self::AGED_RECEIVABLES, self::AGED_PAYABLES => ['as_of', 'basis'],
            default => [],
        };
    }

    public function sheet(string $key, ReportQuery $query, string $language): ReportSheet
    {
        return $this->sheetFor($key, $query, $language, BranchScope::branch($query->ouId));
    }

    public function sheetFor(string $key, ReportQuery $query, string $language, BranchScope $branches): ReportSheet
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null || $tenantId === 0) {
            throw new AccountingRejectedException('A workspace is needed for accounting', 403);
        }
        try {
            return $this->named($this->run($tenantId, $key, $query, $language, $branches), $branches, $language);
        } catch (AccountingRejectedException $e) {
            // A date the books cannot report on (too long a range, a bad
            // basis) is the reader's to fix, so it reads as a bad query.
            if ($e->status === 422) {
                $field = $e->extra['field'] ?? 'from';
                $why = $e->extra['why'] ?? null;
                throw new InvalidReportQueryException($e->clientMessage, is_string($field) ? $field : 'from', is_string($why) ? $why : null);
            }
            throw $e;
        }
    }

    private function run(int $tenantId, string $key, ReportQuery $query, string $language, BranchScope $branches): ReportSheet
    {
        $today = gmdate('Y-m-d');

        return match ($key) {
            self::PROFIT_AND_LOSS => $this->profitAndLoss($tenantId, $query->from ?? substr($today, 0, 8) . '01', $query->to ?? $today, $branches, $language),
            self::BALANCE_SHEET => $this->balanceSheet($tenantId, $query->asOf ?? $today, $branches, $language),
            self::CASH_FLOW => $this->cashFlow($tenantId, $query->from ?? (new \DateTimeImmutable(substr($today, 0, 8) . '01'))->modify('-5 months')->format('Y-m-d'), $query->to ?? $today, $branches, $language),
            self::AGED_RECEIVABLES => $this->aged($tenantId, 'sale', $query->asOf ?? $today, $query->basis, $branches, $language),
            self::AGED_PAYABLES => $this->aged($tenantId, 'purchase', $query->asOf ?? $today, $query->basis, $branches, $language),
            self::TRIAL_BALANCE => $this->trialBalance($tenantId, $query->from ?? substr($today, 0, 8) . '01', $query->to ?? $today, $branches, $language),
            default => throw AccountingRejectedException::notFound('Report'),
        };
    }

    // ── the reports ──────────────────────────────────────────────────────

    private function profitAndLoss(int $tenantId, string $from, string $to, BranchScope $branches, string $language): ReportSheet
    {
        $d = $this->financial->profitAndLoss($tenantId, $from, $to, $branches);
        $currency = (string) $d['currency'];
        $titles = [
            'income' => $this->t('money.report.income', 'Income'),
            'cost_of_sales' => $this->t('money.report.costOfSales', 'Cost of what you sold'),
            'running_costs' => $this->t('money.report.runningCosts', 'Running costs'),
        ];
        $rows = $this->sectionRows($d['sections'], $titles, $currency, $language);
        $totals = $d['totals'];
        $rows[] = ['account' => $this->t('money.report.grossProfit', 'Gross profit'), 'amount' => self::decimal((int) $totals['gross_profit_minor'], $currency)];
        $net = (int) $totals['net_profit_minor'];
        $rows[] = [
            'account' => $net >= 0 ? $this->t('money.report.netProfit', 'Net profit') : $this->t('money.report.netLoss', 'Net loss'),
            'amount' => self::decimal($net, $currency),
        ];

        return new ReportSheet(self::heading($this->label(self::PROFIT_AND_LOSS, $language), $d['from'] . ' – ' . $d['to'], $language), $this->accountColumns(), $rows, $currency);
    }

    private function balanceSheet(int $tenantId, string $asOf, BranchScope $branches, string $language): ReportSheet
    {
        $d = $this->financial->balanceSheet($tenantId, $asOf, $branches);
        $currency = (string) $d['currency'];
        $titles = [
            'assets' => $this->t('money.accountType.asset', 'What we own'),
            'liabilities' => $this->t('money.accountType.liability', 'What we owe'),
            'equity' => $this->t('money.accountType.equity', 'Owners’ money'),
        ];
        $rows = $this->sectionRows($d['sections'], $titles, $currency, $language);
        $rows[] = [
            'account' => $this->t('money.report.oweAndOwners', 'What we owe and owners’ money'),
            'amount' => self::decimal((int) $d['totals']['liabilities_and_equity'], $currency),
        ];

        return new ReportSheet(self::heading($this->label(self::BALANCE_SHEET, $language), (string) $d['as_of'], $language), $this->accountColumns(), $rows, $currency);
    }

    private function cashFlow(int $tenantId, string $from, string $to, BranchScope $branches, string $language): ReportSheet
    {
        $d = $this->financial->cashFlow($tenantId, $from, $to, $branches);
        $currency = (string) $d['currency'];
        $rows = [];
        foreach ($d['months'] as $m) {
            $rows[] = [
                'month' => (string) $m['month'],
                'start' => self::decimal((int) $m['opening_minor'], $currency),
                'in' => self::decimal((int) $m['in_minor'], $currency),
                'out' => self::decimal((int) $m['out_minor'], $currency),
                'end' => self::decimal((int) $m['closing_minor'], $currency),
            ];
        }
        $rows[] = [
            'month' => $this->t('money.invoice.total', 'Total'),
            'start' => self::decimal((int) $d['opening_minor'], $currency),
            'in' => self::decimal((int) $d['in_minor'], $currency),
            'out' => self::decimal((int) $d['out_minor'], $currency),
            'end' => self::decimal((int) $d['closing_minor'], $currency),
        ];

        return new ReportSheet(self::heading($this->label(self::CASH_FLOW, $language), $d['from'] . ' – ' . $d['to'], $language), [
            ['key' => 'month', 'label' => $this->t('money.report.month', 'Month'), 'type' => 'text'],
            ['key' => 'start', 'label' => $this->t('money.report.start', 'At the start'), 'type' => 'amount'],
            ['key' => 'in', 'label' => $this->t('money.overview.in', 'In'), 'type' => 'amount'],
            ['key' => 'out', 'label' => $this->t('money.overview.out', 'Out'), 'type' => 'amount'],
            ['key' => 'end', 'label' => $this->t('money.report.end', 'At the end'), 'type' => 'amount'],
        ], $rows, $currency);
    }

    private function aged(int $tenantId, string $side, string $asOf, string $basis, BranchScope $branches, string $language): ReportSheet
    {
        $d = $this->receivables->aged($tenantId, $asOf, $branches, null, $side, $basis);
        $currency = (string) $d['currency'];
        $byInvoiceDate = $basis === Receivables::BASIS_INVOICE_DATE;
        $columns = [['key' => 'contact', 'label' => $side === 'sale' ? $this->t('money.column.customer', 'Customer') : $this->t('money.column.supplier', 'Supplier'), 'type' => 'text']];
        if (!$byInvoiceDate) {
            $columns[] = ['key' => 'not_due', 'label' => $this->t('money.aged.notDue', 'Not due yet'), 'type' => 'amount'];
        }
        $columns[] = ['key' => 'days_1_30', 'label' => $byInvoiceDate ? $this->t('money.aged.d0', '0–30 days') : $this->t('money.aged.d1', '1–30 days'), 'type' => 'amount'];
        $columns[] = ['key' => 'days_31_60', 'label' => $this->t('money.aged.d31', '31–60 days'), 'type' => 'amount'];
        $columns[] = ['key' => 'days_61_90', 'label' => $this->t('money.aged.d61', '61–90 days'), 'type' => 'amount'];
        $columns[] = ['key' => 'days_over_90', 'label' => $this->t('money.aged.d90', 'Over 90 days'), 'type' => 'amount'];
        $columns[] = ['key' => 'credit', 'label' => $this->t('money.aged.credit', 'Paid ahead'), 'type' => 'amount'];
        $columns[] = ['key' => 'balance', 'label' => $this->t('money.invoice.total', 'Total'), 'type' => 'amount'];

        $line = static function (string $name, array $r) use ($currency): array {
            $out = ['contact' => $name];
            foreach ([...Receivables::BUCKETS, 'credit_minor', 'balance_minor'] as $k) {
                $out[str_replace('_minor', '', $k)] = self::decimal((int) ($r[$k] ?? 0), $currency);
            }

            return $out;
        };
        $rows = [];
        foreach ($d['rows'] as $r) {
            $rows[] = $line((string) $r['contact_name'], $r);
        }
        $rows[] = $line($this->t('money.invoice.total', 'Total'), $d['totals']);
        $basisWords = $byInvoiceDate ? $this->t('money.aged.byInvoiceDate', 'by invoice date') : $this->t('money.aged.byDueDate', 'by due date');

        return new ReportSheet(self::heading($this->label($side === 'sale' ? self::AGED_RECEIVABLES : self::AGED_PAYABLES, $language), (string) $d['as_of'], $language) . ' (' . $basisWords . ')', $columns, $rows, $currency);
    }

    private function trialBalance(int $tenantId, string $from, string $to, BranchScope $branches, string $language): ReportSheet
    {
        $d = $this->reports->trialBalance($tenantId, $from, $to, $branches);
        $currency = (string) $d['currency'];
        $keys = ['opening_debit', 'opening_credit', 'debit', 'credit', 'closing_debit', 'closing_credit'];
        $rows = [];
        foreach ($d['rows'] as $r) {
            $row = ['code' => (string) $r['code'], 'account' => self::accountName($r, $language)];
            foreach ($keys as $k) {
                $row[$k] = self::decimal((int) $r[$k . '_minor'], $currency);
            }
            $rows[] = $row;
        }
        $total = ['account' => $this->t('money.invoice.total', 'Total')];
        foreach ($keys as $k) {
            $total[$k] = self::decimal((int) $d['totals'][$k . '_minor'], $currency);
        }
        $rows[] = $total;

        return new ReportSheet(self::heading($this->label(self::TRIAL_BALANCE, $language), $d['from'] . ' – ' . $d['to'], $language), [
            ['key' => 'code', 'label' => $this->t('money.column.code', 'Code'), 'type' => 'text'],
            ['key' => 'account', 'label' => $this->t('money.accounts.account', 'Account'), 'type' => 'text'],
            ['key' => 'opening_debit', 'label' => $this->t('money.trialBalance.openingDebit', 'Opening debit'), 'type' => 'amount'],
            ['key' => 'opening_credit', 'label' => $this->t('money.trialBalance.openingCredit', 'Opening credit'), 'type' => 'amount'],
            ['key' => 'debit', 'label' => $this->t('money.trialBalance.debit', 'Debit'), 'type' => 'amount'],
            ['key' => 'credit', 'label' => $this->t('money.trialBalance.credit', 'Credit'), 'type' => 'amount'],
            ['key' => 'closing_debit', 'label' => $this->t('money.trialBalance.closingDebit', 'Closing debit'), 'type' => 'amount'],
            ['key' => 'closing_credit', 'label' => $this->t('money.trialBalance.closingCredit', 'Closing credit'), 'type' => 'amount'],
        ], $rows, $currency);
    }

    /** For a reader of some branches, the title says which, on the page and in the workbook. */
    private function named(ReportSheet $sheet, BranchScope $branches, string $language): ReportSheet
    {
        $covers = $branches->covers();
        if ($covers === null) {
            return $sheet;
        }
        $comma = str_starts_with(strtolower($language), 'ar') ? '، ' : ', ';
        $only = strtr($this->t('money.report.onlyBranches', 'only {branches}'), ['{branches}' => implode($comma, array_column($covers, 'name'))]);

        return new ReportSheet($sheet->title . ' (' . $only . ')', $sheet->columns, $sheet->rows, $sheet->currency);
    }

    // ── the pieces ───────────────────────────────────────────────────────

    /** @return list<array{key: string, label: string, type: string}> */
    private function accountColumns(): array
    {
        return [
            ['key' => 'code', 'label' => $this->t('money.column.code', 'Code'), 'type' => 'text'],
            ['key' => 'account', 'label' => $this->t('money.accounts.account', 'Account'), 'type' => 'text'],
            ['key' => 'amount', 'label' => $this->t('money.report.amount', 'Amount'), 'type' => 'amount'],
        ];
    }

    /**
     * A section's heading, its accounts and its total, as rows.
     *
     * @param list<array<string, mixed>> $sections
     * @param array<string, string>      $titles
     * @return list<array<string, string|null>>
     */
    private function sectionRows(array $sections, array $titles, string $currency, string $language): array
    {
        $rows = [];
        foreach ($sections as $s) {
            $title = $titles[(string) $s['key']] ?? (string) $s['key'];
            $rows[] = ['account' => $title];
            foreach ($s['rows'] as $r) {
                $rows[] = [
                    'code' => isset($r['code']) ? (string) $r['code'] : null,
                    'account' => isset($r['account_id']) ? self::accountName($r, $language) : $this->lineLabel((string) ($r['line'] ?? '')),
                    'amount' => self::decimal((int) $r['amount_minor'], $currency),
                ];
            }
            $rows[] = [
                'account' => strtr($this->t('money.report.totalOf', 'Total {what}'), ['{what}' => mb_strtolower($title)]),
                'amount' => self::decimal((int) $s['total_minor'], $currency),
            ];
        }

        return $rows;
    }

    private function lineLabel(string $line): string
    {
        return match ($line) {
            'profit_this_year' => $this->t('money.report.profitThisYear', 'This year’s profit'),
            'profit_past_years' => $this->t('money.report.profitPastYears', 'Profit from past years not yet closed'),
            default => $line,
        };
    }

    /** @param array<string, mixed> $row */
    private static function accountName(array $row, string $language): string
    {
        $names = is_array($row['names'] ?? null) ? $row['names'] : [];
        $base = strtolower(explode('-', $language)[0]);
        $localized = $names[$base] ?? null;

        return is_string($localized) && $localized !== '' ? $localized : (string) ($row['name'] ?? '');
    }

    /** Minor units as an exact decimal in the currency's own decimals: 116500 JOD is 116.500. */
    public static function decimal(int $minor, string $currency): string
    {
        return explode(' ', Currency::format($minor, $currency))[0];
    }

    private function t(string $key, string $english): string
    {
        return $this->labels->label(self::DOMAIN, $key, $english);
    }
}
