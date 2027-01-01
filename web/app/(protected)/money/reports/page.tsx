'use client';

/**
 * /money/reports (WHIT-1318, design section 32 §8, `TplReports`): the money
 * reports, always up to date, in plain words.
 *
 * - Profit and loss for any dates (at most two years), against the period
 *   before or the same dates a year earlier, with the change.
 * - Balance sheet at a date, against a year earlier.
 * - Cash flow: money in and out of cash and bank by month.
 * - Who owes you and whom you owe, by how late (not due, 1-30, 31-60, 61-90,
 *   over 90 days).
 * - Export for your accountant: the entries and the trial balance as CSV for
 *   the same dates; the trial balance also has its own page.
 * - Every report saves as PDF (the workspace's report layout, needs
 *   `documents:render` too) or Excel, for the choices on screen (WHIT-1461).
 * - A branch picker when the workspace has more than one branch (profit and
 *   loss, balance sheet, cash flow). Someone who works with some branches
 *   picks among theirs, and a note says which the figures cover. The aged reports count from the due
 *   date or from the invoice date (WHIT-1461).
 *
 * One row of controls under Money's tabs (WHIT-1822): the report, its dates, what
 * it is compared with, the branch, and Save. The report is in the address
 * (`?report=bs`), so a link or a reload lands on the same one.
 *
 * Every account opens its statement. Reading needs `accounting:read`.
 */

import { useState, type ReactNode } from 'react';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { CHOICE_BUTTON, ChoiceMenu } from '@/components/choice-menu';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { DatePicker } from '@/components/ui/date-picker';
import { UserText } from '@/components/ui/user-text';
import { CoversNote } from '@/components/money/covers-note';
import { MoneyTabs } from '@/components/money/money-tabs';
import { FigureCell, phoneBody, phoneHead, phoneName, phonePair, phonePairName, phoneRow, phoneTable } from '@/components/money/phone-figures';
import { Code, DateRange, accountName, thisMonth } from '@/components/money/ledger-bits';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuRadioGroup, DropdownMenuRadioItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Popover, PopoverContent, PopoverTrigger } from '@whity/ui/popover';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useAccountingErrorText, useAccountingLoadProblem } from '@/components/money/use-accounting-error-text';
import {
  ACCOUNTING_READ,
  accountingApi,
  isoDay,
  today,
  saveFile,
  type AgedBasis,
  type AgedReceivables,
  type BalanceSheet,
  type MoneyReportKey,
  type MoneyReportQuery,
  type ProfitAndLoss,
} from '@/lib/accounting/api';

const REPORTS = ['pl', 'bs', 'cash', 'owed', 'owing'] as const;
type Report = (typeof REPORTS)[number];
const isReport = (value: string | null): value is Report => REPORTS.some((report) => report === value);
type Compare = 'none' | 'previous_period' | 'previous_year';
type Section = ProfitAndLoss['sections'][number];

export default function ReportsPage() {
  const t = useTranslation('admin');
  const { has, loading: accessLoading } = useCapabilities();
  const asked = useSearchParams().get('report');
  const report: Report = isReport(asked) ? asked : 'pl';
  const [branch, setBranch] = useState<number | null>(null);
  const canRead = !accessLoading && has(ACCOUNTING_READ);
  const branches = useFetch(() => (canRead ? accountingApi.branches() : Promise.resolve(null)), [canRead]);
  const branchList = branches.data?.list ?? [];
  if (!accessLoading && !has(ACCOUNTING_READ)) {
    return <NoAccess area={t('money.reports.area', 'the money reports')} permission={ACCOUNTING_READ} />;
  }

  const picker = <ReportPicker value={report} />;
  const controls: Controls = {
    picker,
    branch:
      branchList.length > 1 ? (
        <ChoiceMenu
          label={t('money.report.branch', 'Branch')}
          plain
          value={branch === null ? 'all' : String(branch)}
          options={[{ value: 'all', label: branches.data?.limited ? t('money.report.yourBranches', 'Your branches') : t('money.report.allBranches', 'All branches') }, ...branchList.map((b) => ({ value: String(b.id), label: b.name }))]}
          onChange={(v) => setBranch(v === 'all' ? null : Number(v))}
          narrowed={branch !== null}
          testId="report-branch"
        />
      ) : null,
  };

  return (
    <div className="space-y-6">
      <AdminHeader title={t('money.title', 'Money')} />
      <MoneyTabs current="reports" />
      {report === 'pl' && <ProfitAndLossReport ouId={branch} controls={controls} />}
      {report === 'bs' && <BalanceSheetReport ouId={branch} controls={controls} />}
      {report === 'cash' && <CashFlowReport ouId={branch} controls={controls} />}
      {report === 'owed' && <AgedReport side="sale" picker={picker} />}
      {report === 'owing' && <AgedReport side="purchase" picker={picker} />}
    </div>
  );
}

// ── the row of controls ────────────────────────────────────────────────────

/** What the page gives every report's row: which report, and which branch. */
interface Controls {
  picker: ReactNode;
  branch: ReactNode;
}

function ReportBar({ picker, children, save }: { picker: ReactNode; children: ReactNode; save: ReactNode }) {
  return (
    <div className="flex flex-wrap items-center gap-2" data-testid="report-bar">
      {picker}
      {/* On a phone the report and Save share the first line, and these the next. */}
      <div className="flex flex-wrap items-center gap-2 max-sm:order-1 max-sm:w-full sm:contents">{children}</div>
      {save}
    </div>
  );
}

/** Which report: the name on screen is the button that changes it. */
function ReportPicker({ value }: { value: Report }) {
  const t = useTranslation('admin');
  const router = useRouter();
  const label: Record<Report, string> = {
    pl: t('money.report.pl', 'Profit and loss'),
    bs: t('money.report.bs', 'Balance sheet'),
    cash: t('money.report.cash', 'Cash flow'),
    owed: t('money.report.owed', 'Who owes you'),
    owing: t('money.report.owing', 'Whom you owe'),
  };
  return (
    <DropdownMenu>
      <DropdownMenuTrigger
        className="inline-flex h-10 items-center gap-2 rounded-control pe-2 text-lg font-semibold outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring max-sm:h-11"
        aria-label={t('money.report.pick', 'Report: {name}', { name: label[value] })}
        data-testid="report-picker"
      >
        {label[value]}
        <Icon name="chevron-down" size={20} />
      </DropdownMenuTrigger>
      <DropdownMenuContent align="start" className="min-w-64">
        <DropdownMenuRadioGroup value={value} onValueChange={(next) => router.replace(next === 'pl' ? '/money/reports' : `/money/reports?report=${next}`, { scroll: false })}>
          {REPORTS.map((report) => (
            <DropdownMenuRadioItem key={report} value={report} className="min-h-10 max-sm:min-h-11">
              {label[report]}
            </DropdownMenuRadioItem>
          ))}
        </DropdownMenuRadioGroup>
        <DropdownMenuSeparator />
        <DropdownMenuItem asChild className="min-h-10 max-sm:min-h-11">
          <Link href="/money/trial-balance">{t('money.trialBalance.title', 'Trial balance')}</Link>
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}

/** The dates, written on a button that opens the date fields. */
function DatesButton({ text, children }: { text: string | null; children: ReactNode }) {
  const t = useTranslation('admin');
  const name = t('money.report.dates', 'Dates');
  return (
    <Popover>
      <PopoverTrigger className={CHOICE_BUTTON} aria-label={text === null ? name : `${name}: ${text}`} data-testid="report-dates">
        <Icon name="calendar" size={16} />
        <span className="truncate max-sm:whitespace-normal max-sm:text-start">{text ?? name}</span>
        <Icon name="chevron-down" size={16} />
      </PopoverTrigger>
      <PopoverContent align="start" className="w-auto max-w-[calc(100vw-2rem)]">
        {children}
      </PopoverContent>
    </Popover>
  );
}

function RangeButton({ range, onChange }: { range: { from: string; to: string }; onChange: (range: { from: string; to: string }) => void }) {
  const dates = useDateDisplay();
  // The year once, when both dates are in it.
  const from = range.from.slice(0, 4) === range.to.slice(0, 4) ? dates.calendarLabel(`${range.from}T12:00:00Z`, 'dayMonth') : dates.date(range.from);
  const to = dates.date(range.to);
  return (
    <DatesButton text={from !== null && to !== null ? `${from} – ${to}` : null}>
      <DateRange from={range.from} to={range.to} onChange={onChange} />
    </DatesButton>
  );
}

// ── profit and loss ────────────────────────────────────────────────────────

function ProfitAndLossReport({ ouId, controls }: { ouId: number | null; controls: Controls }) {
  const t = useTranslation('admin');
  const loadProblem = useAccountingLoadProblem();
  const [range, setRange] = useState(thisMonth);
  const [compare, setCompare] = useState<Compare>('previous_period');
  const pl = useFetch(() => accountingApi.profitAndLoss({ ...range, compare: compare === 'none' ? null : compare, ouId }), [range.from, range.to, compare, ouId]);
  const d = pl.data;
  const withCompare = d?.compare !== undefined;
  const label: Record<string, string> = {
    income: t('money.report.income', 'Income'),
    cost_of_sales: t('money.report.costOfSales', 'Cost of what you sold'),
    running_costs: t('money.report.runningCosts', 'Running costs'),
  };

  return (
    <div className="space-y-4">
      <ReportBar picker={controls.picker} save={<SaveMenu report="profit_and_loss" query={{ ...range, ouId }} books={range} partial={d?.covers !== undefined} />}>
        <RangeButton range={range} onChange={setRange} />
        <ChoiceMenu
          label={t('money.report.compareWith', 'Compare with')}
          value={compare}
          options={[
            { value: 'previous_period', label: t('money.report.previousPeriod', 'The period before'), alone: t('money.report.previousPeriodAlone', 'vs the period before') },
            { value: 'previous_year', label: t('money.report.previousYear', 'A year earlier'), alone: t('money.report.previousYearAlone', 'vs a year earlier') },
            { value: 'none', label: t('money.report.noCompare', 'Nothing'), alone: t('money.report.noCompareAlone', 'No comparison') },
          ]}
          onChange={(v) => setCompare(v as Compare)}
          testId="report-compare"
        />
        {controls.branch}
      </ReportBar>
      {pl.error ? (
        <LoadProblem forbidden={pl.forbidden} message={loadProblem(pl.failure, t('money.error.report', 'The report could not be loaded.'))} onRetry={pl.refetch} area={t('money.reports.area', 'the money reports')} />
      ) : (
        d && (
          <>
          <CoversNote covers={d.covers} />
          <ReportTable compareHeader={withCompare ? compareLabel(t, compare) : null} testId="pl">
            {d.sections.map((s) => (
              <SectionRows key={s.key} title={label[s.key] ?? s.key} section={s} currency={d.currency} withCompare={withCompare} />
            ))}
            <TotalLine label={t('money.report.grossProfit', 'Gross profit')} minor={d.totals.gross_profit_minor} compare={d.compare?.totals.gross_profit_minor} currency={d.currency} withCompare={withCompare} />
            <TotalLine
              label={d.totals.net_profit_minor >= 0 ? t('money.report.netProfit', 'Net profit') : t('money.report.netLoss', 'Net loss')}
              minor={d.totals.net_profit_minor}
              compare={d.compare?.totals.net_profit_minor}
              currency={d.currency}
              withCompare={withCompare}
              strong
              testId="pl-net"
            />
          </ReportTable>
          </>
        )
      )}
    </div>
  );
}

// ── balance sheet ──────────────────────────────────────────────────────────

function BalanceSheetReport({ ouId, controls }: { ouId: number | null; controls: Controls }) {
  const t = useTranslation('admin');
  const loadProblem = useAccountingLoadProblem();
  const dates = useDateDisplay();
  const [asOf, setAsOf] = useState(today());
  const [compare, setCompare] = useState(true);
  const bs = useFetch(() => accountingApi.balanceSheet({ asOf, compare, ouId }), [asOf, compare, ouId]);
  const d: BalanceSheet | null = bs.data;
  const label: Record<string, string> = {
    assets: t('money.accountType.asset', 'What we own'),
    liabilities: t('money.accountType.liability', 'What we owe'),
    equity: t('money.accountType.equity', 'Owners’ money'),
  };

  return (
    <div className="space-y-4">
      <ReportBar picker={controls.picker} save={<SaveMenu report="balance_sheet" query={{ asOf, ouId }} />}>
        <DatesButton text={dates.date(asOf)}>
          <DatePicker label={t('money.report.asOf', 'On')} value={asOf} onChange={(v) => v && setAsOf(isoDay(v))} />
        </DatesButton>
        <ChoiceMenu
          label={t('money.report.compareWith', 'Compare with')}
          value={compare ? 'previous_year' : 'none'}
          options={[
            { value: 'previous_year', label: t('money.report.previousYear', 'A year earlier'), alone: t('money.report.previousYearAlone', 'vs a year earlier') },
            { value: 'none', label: t('money.report.noCompare', 'Nothing'), alone: t('money.report.noCompareAlone', 'No comparison') },
          ]}
          onChange={(v) => setCompare(v === 'previous_year')}
          testId="report-compare"
        />
        {controls.branch}
      </ReportBar>
      {bs.error ? (
        <LoadProblem forbidden={bs.forbidden} message={loadProblem(bs.failure, t('money.error.report', 'The report could not be loaded.'))} onRetry={bs.refetch} area={t('money.reports.area', 'the money reports')} />
      ) : (
        d && (
          <>
            <CoversNote covers={d.covers} />
            {/* Part of the books needn't balance: an entry's other side can be in another branch or none. */}
            {!d.balanced && !d.covers && (
              <Alert variant="destructive">
                <AlertDescription>{t('money.trialBalance.unbalanced', 'The books don’t balance. Ask your accountant, or Whity support, before closing this month.')}</AlertDescription>
              </Alert>
            )}
            <ReportTable compareHeader={d.compare ? t('money.report.yearEarlier', 'A year earlier') : null} testId="bs">
              {d.sections.map((s) => (
                <SectionRows key={s.key} title={label[s.key] ?? s.key} section={s} currency={d.currency} withCompare={d.compare !== undefined} />
              ))}
              <TotalLine
                label={t('money.report.oweAndOwners', 'What we owe and owners’ money')}
                minor={d.totals.liabilities_and_equity}
                compare={d.compare?.totals.liabilities_and_equity}
                currency={d.currency}
                withCompare={d.compare !== undefined}
                strong
              />
            </ReportTable>
          </>
        )
      )}
    </div>
  );
}

// ── cash flow ──────────────────────────────────────────────────────────────

function CashFlowReport({ ouId, controls }: { ouId: number | null; controls: Controls }) {
  const t = useTranslation('admin');
  const loadProblem = useAccountingLoadProblem();
  const dates = useDateDisplay();
  const [range, setRange] = useState(() => {
    const now = new Date();
    const from = new Date(now.getFullYear(), now.getMonth() - 5, 1);
    return { from: `${from.getFullYear()}-${String(from.getMonth() + 1).padStart(2, '0')}-01`, to: today() };
  });
  const cf = useFetch(() => accountingApi.cashFlow({ ...range, ouId }), [range.from, range.to, ouId]);
  const d = cf.data;

  return (
    <div className="space-y-4">
      <ReportBar picker={controls.picker} save={<SaveMenu report="cash_flow" query={{ ...range, ouId }} />}>
        <RangeButton range={range} onChange={setRange} />
        {controls.branch}
      </ReportBar>
      {cf.error ? (
        <LoadProblem forbidden={cf.forbidden} message={loadProblem(cf.failure, t('money.error.report', 'The report could not be loaded.'))} onRetry={cf.refetch} area={t('money.reports.area', 'the money reports')} />
      ) : (
        d && (
          <>
          <CoversNote covers={d.covers} />
          <div className="overflow-x-auto rounded-lg border border-border">
            <table className={`w-full text-sm ${phoneTable}`} data-testid="cash-flow">
              <thead className={`bg-muted/50 ${phoneHead}`}>
                <tr>
                  <th className="px-4 py-3 text-start font-medium">{t('money.report.month', 'Month')}</th>
                  <th className="px-4 py-3 text-end font-medium">{t('money.report.start', 'At the start')}</th>
                  <th className="px-4 py-3 text-end font-medium">{t('money.overview.in', 'In')}</th>
                  <th className="px-4 py-3 text-end font-medium">{t('money.overview.out', 'Out')}</th>
                  <th className="px-4 py-3 text-end font-medium">{t('money.report.end', 'At the end')}</th>
                </tr>
              </thead>
              <tbody className={`divide-y divide-border ${phoneBody}`}>
                {d.months.map((m) => (
                  <tr key={m.month} className={`h-12 ${phoneRow}`}>
                    <td className={`px-4 ${phoneName}`}>{dates.calendarLabel(`${m.from}T12:00:00Z`, 'monthYear') ?? ''}</td>
                    <FigureCell label={t('money.report.start', 'At the start')}>
                      <Money minor={m.opening_minor ?? 0} currency={d.currency} />
                    </FigureCell>
                    <FigureCell label={t('money.overview.in', 'In')}>
                      <Money minor={m.in_minor} currency={d.currency} />
                    </FigureCell>
                    <FigureCell label={t('money.overview.out', 'Out')}>
                      <Money minor={m.out_minor} currency={d.currency} />
                    </FigureCell>
                    <FigureCell label={t('money.report.end', 'At the end')}>
                      <Money minor={m.closing_minor ?? 0} currency={d.currency} />
                    </FigureCell>
                  </tr>
                ))}
              </tbody>
              <tfoot className={`border-t border-border ${phoneBody}`}>
                <tr className={`h-12 font-semibold ${phoneRow}`}>
                  <td className={`px-4 ${phoneName}`}>{t('money.invoice.total', 'Total')}</td>
                  <FigureCell label={t('money.report.start', 'At the start')}>
                    <Money minor={d.opening_minor} currency={d.currency} />
                  </FigureCell>
                  <FigureCell label={t('money.overview.in', 'In')}>
                    <Money minor={d.in_minor} currency={d.currency} />
                  </FigureCell>
                  <FigureCell label={t('money.overview.out', 'Out')}>
                    <Money minor={d.out_minor} currency={d.currency} />
                  </FigureCell>
                  <FigureCell label={t('money.report.end', 'At the end')}>
                    <Money minor={d.closing_minor} currency={d.currency} />
                  </FigureCell>
                </tr>
              </tfoot>
            </table>
          </div>
          </>
        )
      )}
    </div>
  );
}

// ── aged receivables and payables ──────────────────────────────────────────

function AgedReport({ side, picker }: { side: 'sale' | 'purchase'; picker: ReactNode }) {
  const t = useTranslation('admin');
  const loadProblem = useAccountingLoadProblem();
  const { has } = useCapabilities();
  const allowed = has(side === 'sale' ? 'invoices:read' : 'bills:read');
  const [basis, setBasis] = useState<AgedBasis>('due_date');
  const aged = useFetch(
    () => (allowed ? (side === 'sale' ? accountingApi.agedReceivables({ basis }) : accountingApi.agedPayables({ basis })) : Promise.resolve(null)),
    [allowed, side, basis]
  );
  const d: AgedReceivables | null = aged.data;
  if (!allowed) {
    // The picker stays, or there would be no way back to a report this person may read.
    return (
      <div className="space-y-4">
        {picker}
        <NoAccess area={side === 'sale' ? t('money.invoices.area', 'invoices') : t('money.bills.area', 'bills')} permission={side === 'sale' ? 'invoices:read' : 'bills:read'} />
      </div>
    );
  }
  const byInvoiceDate = basis === 'invoice_date';
  const buckets: { key: keyof AgedReceivables['totals']; label: string }[] = [
    ...(byInvoiceDate ? [] : [{ key: 'not_due' as const, label: t('money.aged.notDue', 'Not due yet') }]),
    { key: 'days_1_30', label: byInvoiceDate ? t('money.aged.d0', '0–30 days') : t('money.aged.d1', '1–30 days') },
    { key: 'days_31_60', label: t('money.aged.d31', '31–60 days') },
    { key: 'days_61_90', label: t('money.aged.d61', '61–90 days') },
    { key: 'days_over_90', label: t('money.aged.d90', 'Over 90 days') },
    { key: 'balance_minor', label: t('money.invoice.total', 'Total') },
  ];

  const controls = (
    <ReportBar picker={picker} save={<SaveMenu report={side === 'sale' ? 'aged_receivables' : 'aged_payables'} query={{ basis }} />}>
      <ChoiceMenu
        label={t('money.aged.countFrom', 'Count from')}
        value={basis}
        options={[
          { value: 'due_date', label: t('money.aged.fromDueDate', 'The due date') },
          { value: 'invoice_date', label: t('money.aged.fromInvoiceDate', 'The invoice date') },
        ]}
        onChange={(v) => setBasis(v as AgedBasis)}
        testId="aged-basis"
      />
    </ReportBar>
  );

  return aged.error ? (
    <div className="space-y-4">
      {controls}
      <LoadProblem forbidden={aged.forbidden} message={loadProblem(aged.failure, t('money.error.report', 'The report could not be loaded.'))} onRetry={aged.refetch} area={t('money.reports.area', 'the money reports')} />
    </div>
  ) : (
    <div className="space-y-4">
      {controls}
      <CoversNote covers={d?.covers} />
      {d && (
      <div className="overflow-x-auto rounded-lg border border-border">
        <table className={`w-full text-sm ${phoneTable}`} data-testid={side === 'sale' ? 'aged-receivables' : 'aged-payables'}>
          <thead className={`bg-muted/50 ${phoneHead}`}>
            <tr>
              <th className="px-4 py-3 text-start font-medium">{side === 'sale' ? t('money.column.customer', 'Customer') : t('money.column.supplier', 'Supplier')}</th>
              {buckets.map((b) => (
                <th key={b.key} className="px-4 py-3 text-end font-medium">
                  {b.label}
                </th>
              ))}
            </tr>
          </thead>
          <tbody className={`divide-y divide-border ${phoneBody}`}>
            {d.rows.length === 0 && (
              <tr className={`h-12 ${phoneRow}`}>
                <td className="px-4 text-muted-foreground max-sm:px-0" colSpan={buckets.length + 1}>
                  {side === 'sale' ? t('money.aged.noneOwed', 'Nobody owes you anything.') : t('money.aged.noneOwing', 'You owe nobody anything.')}
                </td>
              </tr>
            )}
            {d.rows.map((r) => (
              <tr key={r.contact_id} className={`h-12 ${phoneRow}`}>
                <td className={`px-4 ${phoneName}`}>
                  <Link href={`/contacts/${r.contact_id}`} className="hover:underline">
                    <UserText>{r.contact_name}</UserText>
                  </Link>
                </td>
                {buckets.map((b) => {
                  const v = (r as Record<string, unknown>)[b.key];
                  const minor = typeof v === 'number' ? v : 0;
                  return (
                    <FigureCell key={b.key} label={b.label} empty={minor === 0} className={b.key !== 'not_due' && b.key !== 'balance_minor' && minor > 0 ? 'text-destructive' : undefined}>
                      {minor !== 0 ? <Money minor={minor} currency={d.currency} className={b.key === 'balance_minor' ? 'font-semibold' : undefined} /> : null}
                    </FigureCell>
                  );
                })}
              </tr>
            ))}
          </tbody>
          <tfoot className={`border-t border-border ${phoneBody}`}>
            <tr className={`h-12 font-semibold ${phoneRow}`}>
              <td className={`px-4 ${phoneName}`}>{t('money.invoice.total', 'Total')}</td>
              {buckets.map((b) => (
                <FigureCell key={b.key} label={b.label} empty={(d.totals[b.key] ?? 0) === 0 && b.key !== 'balance_minor'}>
                  <Money minor={d.totals[b.key] ?? 0} currency={d.currency} />
                </FigureCell>
              ))}
            </tr>
          </tfoot>
        </table>
      </div>
      )}
    </div>
  );
}

// ── shared pieces ──────────────────────────────────────────────────────────

function compareLabel(t: ReturnType<typeof useTranslation>, compare: Compare): string {
  return compare === 'previous_year' ? t('money.report.yearEarlier', 'A year earlier') : t('money.report.periodBefore', 'The period before');
}

function ReportTable({ compareHeader, testId, children }: { compareHeader: string | null; testId: string; children: React.ReactNode }) {
  const t = useTranslation('admin');
  return (
    <div className="overflow-x-auto rounded-lg border border-border">
      <table className="w-full text-sm max-sm:block max-sm:[&_td]:px-3 max-sm:[&_td]:py-2 max-sm:[&_th]:px-3" data-testid={testId}>
        <thead className="bg-muted/50 max-sm:block">
          <tr className="max-sm:flex max-sm:items-center max-sm:justify-between">
            <th className="px-4 py-3 text-start font-medium">{t('money.accounts.account', 'Account')}</th>
            <th className="px-4 py-3 text-end font-medium">
              {t('money.report.amount', 'Amount')}
              {compareHeader && <span className="block text-xs font-normal text-muted-foreground sm:hidden">{compareHeader}</span>}
            </th>
            {compareHeader && <th className="px-4 py-3 text-end font-medium max-sm:hidden">{compareHeader}</th>}
            {compareHeader && <th className="px-4 py-3 text-end font-medium max-sm:hidden">{t('money.report.change', 'Change')}</th>}
          </tr>
        </thead>
        {children}
      </table>
    </div>
  );
}

function SectionRows({ title, section, currency, withCompare }: { title: string; section: Section; currency: string; withCompare: boolean }) {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const lineLabel = (line: string) =>
    line === 'profit_this_year'
      ? t('money.report.profitThisYear', 'This year’s profit')
      : line === 'profit_past_years'
        ? t('money.report.profitPastYears', 'Profit from past years not yet closed')
        : line;
  return (
    <tbody className="divide-y divide-border border-b border-border max-sm:block">
      <tr className="h-10 bg-muted/20 max-sm:block max-sm:h-auto">
        <th colSpan={withCompare ? 4 : 2} className="px-4 text-start max-sm:block max-sm:py-2.5 font-semibold">
          {title}
        </th>
      </tr>
      {section.rows.map((r, i) => (
        <tr key={r.account_id ?? r.line ?? i} className={ROW}>
          <td className={NAME}>
            {r.account_id ? (
              <Link href={`/money/accounts/${r.account_id}`} className="hover:underline">
                <span className="me-2">
                  <Code>{r.code ?? ''}</Code>
                </span>
                {accountName({ name: r.name ?? '', names: r.names }, language)}
              </Link>
            ) : (
              <span className="italic">{lineLabel(r.line ?? '')}</span>
            )}
          </td>
          <FigureCells minor={r.amount_minor} compare={r.compare_minor ?? 0} currency={currency} withCompare={withCompare} />
        </tr>
      ))}
      <tr className={`${ROW} font-semibold`}>
        <td className={NAME}>{t('money.report.totalOf', 'Total {what}', { what: title.toLowerCase() })}</td>
        <FigureCells
          minor={section.total_minor}
          compare={section.compare_minor ?? section.rows.reduce((s, r) => s + (r.compare_minor ?? 0), 0)}
          currency={currency}
          withCompare={withCompare}
          change={false}
        />
      </tr>
    </tbody>
  );
}

function TotalLine({
  label,
  minor,
  compare,
  currency,
  withCompare,
  strong = false,
  testId,
}: {
  label: string;
  minor: number;
  compare?: number;
  currency: string;
  withCompare: boolean;
  strong?: boolean;
  testId?: string;
}) {
  return (
    <tbody className="max-sm:block">
      <tr className={`${ROW} ${strong ? 'font-semibold' : ''}`} data-testid={testId}>
        <td className={NAME}>{label}</td>
        <FigureCells minor={minor} compare={compare ?? 0} currency={currency} withCompare={withCompare} />
      </tr>
    </tbody>
  );
}

/** On a phone the amount stands beside the name, or under it when the two don't fit: both stay whole. */
const ROW = `h-12 ${phonePair}`;
const NAME = `px-4 ${phonePairName}`;

/**
 * The amount, what it is compared with, and the change. A phone has room for one
 * column of amounts, so there the other two stand under the first (WHIT-1842).
 */
function FigureCells({ minor, compare, currency, withCompare, change = true }: { minor: number; compare: number; currency: string; withCompare: boolean; change?: boolean }) {
  const changed = change ? <Change now={minor} then={compare} /> : null;
  return (
    <>
      <td className="px-4 text-end max-sm:ms-auto">
        <Money minor={minor} currency={currency} />
        {withCompare && (
          <span className="flex flex-wrap justify-end gap-x-2 text-xs font-normal text-muted-foreground sm:hidden">
            {changed}
            <Money minor={compare} currency={currency} />
          </span>
        )}
      </td>
      {withCompare && (
        <td className="px-4 text-end text-muted-foreground max-sm:hidden">
          <Money minor={compare} currency={currency} />
        </td>
      )}
      {withCompare && <td className="px-4 text-end max-sm:hidden">{changed}</td>}
    </>
  );
}

/** The change in percent, in words beside the number; nothing when there was nothing before. */
function Change({ now, then }: { now: number; then: number }) {
  if (then === 0) return null;
  const pct = Math.round(((now - then) / Math.abs(then)) * 100);
  return (
    <bdi dir="ltr" className="font-mono">
      {pct > 0 ? '+' : ''}
      {pct}%
    </bdi>
  );
}

/**
 * One Save menu: the report on screen as PDF (the workspace's report layout) or
 * Excel, for the same choices, and with `books` the accountant's two files for
 * the same dates. PDF prints through the documents, so it shows only to people
 * who may render documents; the rest needs nothing more than the report.
 */
function SaveMenu({ report, query, books, partial = false }: { report: MoneyReportKey; query: MoneyReportQuery; books?: { from: string; to: string }; partial?: boolean }) {
  const accountingErrorText = useAccountingErrorText();
  const t = useTranslation('admin');
  const { has } = useCapabilities();
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState<{ text: string; problem: boolean } | null>(null);
  // The accountant's files have no title inside, so their names say they are part of the company's.
  const part = partial ? 'some-branches-' : '';
  const name = `${report.replace(/_/g, '-')}-${query.to ?? query.asOf ?? today()}`;

  const save = async (make: () => Promise<void>) => {
    setBusy(true);
    setNote(null);
    try {
      await make();
    } catch (e) {
      setNote({ text: accountingErrorText(e), problem: true });
    } finally {
      setBusy(false);
    }
  };
  const pdf = async () => {
    const file = await accountingApi.reportPdf(report, query);
    if (file) saveFile(file, `${name}.pdf`);
    else setNote({ text: t('money.report.pdfLater', 'The PDF is being made. You’ll find it in Documents in a moment.'), problem: false });
  };
  const item = 'min-h-10 max-sm:min-h-11';

  return (
    <>
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <Button variant="outline" loading={busy} className="ms-auto max-sm:h-11" data-testid="report-save">
            <Icon name="download" />
            {t('money.report.save', 'Save')}
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" className="min-w-64">
          {has('documents:render') && (
            <DropdownMenuItem className={item} onSelect={() => void save(pdf)} data-testid={`save-pdf-${report}`}>
              {t('money.report.savePdf', 'PDF')}
            </DropdownMenuItem>
          )}
          <DropdownMenuItem
            className={item}
            onSelect={() => void save(async () => saveFile(await accountingApi.reportWorkbook(report, query), `${name}.xlsx`))}
            data-testid={`save-xlsx-${report}`}
          >
            {t('money.report.saveExcel', 'Excel')}
          </DropdownMenuItem>
          {books && (
            <>
              <DropdownMenuSeparator />
              <DropdownMenuItem
                className={item}
                onSelect={() => void save(async () => saveFile(await accountingApi.exportCsv('entries', books), `${part}entries-${books.from}-to-${books.to}.csv`))}
                data-testid="export-entries"
              >
                {t('money.report.exportEntries', 'Entries for your accountant (CSV)')}
              </DropdownMenuItem>
              <DropdownMenuItem
                className={item}
                onSelect={() => void save(async () => saveFile(await accountingApi.exportCsv('trial-balance', books), `${part}trial-balance-${books.from}-to-${books.to}.csv`))}
                data-testid="export-tb"
              >
                {t('money.report.exportTb', 'Trial balance (CSV)')}
              </DropdownMenuItem>
            </>
          )}
        </DropdownMenuContent>
      </DropdownMenu>
      <p role="status" className={note === null ? 'sr-only' : `order-2 w-full text-sm ${note.problem ? 'text-destructive' : 'text-muted-foreground'}`}>
        {note?.text}
      </p>
    </>
  );
}
