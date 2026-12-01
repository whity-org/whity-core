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
 *   loss, balance sheet, cash flow), and the aged reports count from the due
 *   date or from the invoice date (WHIT-1461).
 *
 * Every account opens its statement. Reading needs `accounting:read`.
 */

import { useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { DatePicker } from '@/components/ui/date-picker';
import { UserText } from '@/components/ui/user-text';
import { MoneyTabs } from '@/components/money/money-tabs';
import { Code, DateRange, accountName, thisMonth } from '@/components/money/ledger-bits';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Tabs, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import {
  ACCOUNTING_READ,
  accountingApi,
  accountingErrorText,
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

type Report = 'pl' | 'bs' | 'cash' | 'owed' | 'owing';
type Compare = 'none' | 'previous_period' | 'previous_year';
type Section = ProfitAndLoss['sections'][number];

export default function ReportsPage() {
  const t = useTranslation('admin');
  const { has, loading: accessLoading } = useCapabilities();
  const [report, setReport] = useState<Report>('pl');
  const [branch, setBranch] = useState<number | null>(null);
  const canRead = !accessLoading && has(ACCOUNTING_READ);
  const branches = useFetch(() => (canRead ? accountingApi.branches() : Promise.resolve([])), [canRead]);
  const branchList = branches.data ?? [];
  const byBranch = report === 'pl' || report === 'bs' || report === 'cash';

  if (!accessLoading && !has(ACCOUNTING_READ)) {
    return <NoAccess area={t('money.reports.area', 'the money reports')} permission={ACCOUNTING_READ} />;
  }

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('money.title', 'Money')}
        description={t('money.reports.description', 'Profit and loss, what you own and owe, money in and out, and who is late. Always up to date.')}
        action={
          <Button variant="outline" asChild>
            <Link href="/money/trial-balance">{t('money.trialBalance.title', 'Trial balance')}</Link>
          </Button>
        }
      />
      <MoneyTabs current="reports" />
      <Tabs value={report} onValueChange={(v) => setReport(v as Report)}>
        <TabsList className="max-w-full overflow-x-auto" data-testid="report-tabs">
          <TabsTrigger value="pl">{t('money.report.pl', 'Profit and loss')}</TabsTrigger>
          <TabsTrigger value="bs">{t('money.report.bs', 'Balance sheet')}</TabsTrigger>
          <TabsTrigger value="cash">{t('money.report.cash', 'Cash flow')}</TabsTrigger>
          <TabsTrigger value="owed">{t('money.report.owed', 'Who owes you')}</TabsTrigger>
          <TabsTrigger value="owing">{t('money.report.owing', 'Whom you owe')}</TabsTrigger>
        </TabsList>
      </Tabs>
      {byBranch && branchList.length > 1 && (
        <div className="w-full space-y-1.5 sm:w-72">
          <label htmlFor="report-branch" className="text-sm font-medium">
            {t('money.report.branch', 'Branch')}
          </label>
          <Select value={branch === null ? 'all' : String(branch)} onValueChange={(v) => setBranch(v === 'all' ? null : Number(v))}>
            <SelectTrigger id="report-branch" className="w-full" data-testid="report-branch">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">{t('money.report.allBranches', 'All branches')}</SelectItem>
              {branchList.map((b) => (
                <SelectItem key={b.id} value={String(b.id)}>
                  {b.name}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
      )}
      {report === 'pl' && <ProfitAndLossReport ouId={branch} />}
      {report === 'bs' && <BalanceSheetReport ouId={branch} />}
      {report === 'cash' && <CashFlowReport ouId={branch} />}
      {report === 'owed' && <AgedReport side="sale" />}
      {report === 'owing' && <AgedReport side="purchase" />}
    </div>
  );
}

// ── profit and loss ────────────────────────────────────────────────────────

function ProfitAndLossReport({ ouId }: { ouId: number | null }) {
  const t = useTranslation('admin');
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
      <div className="flex flex-wrap items-end gap-3">
        <DateRange from={range.from} to={range.to} onChange={setRange} />
        <div className="w-full space-y-1.5 sm:w-60">
          <label htmlFor="pl-compare" className="text-sm font-medium">
            {t('money.report.compareWith', 'Compare with')}
          </label>
          <Select value={compare} onValueChange={(v) => setCompare(v as Compare)}>
            <SelectTrigger id="pl-compare" className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="previous_period">{t('money.report.previousPeriod', 'The period before')}</SelectItem>
              <SelectItem value="previous_year">{t('money.report.previousYear', 'A year earlier')}</SelectItem>
              <SelectItem value="none">{t('money.report.noCompare', 'Nothing')}</SelectItem>
            </SelectContent>
          </Select>
        </div>
        <SaveButtons report="profit_and_loss" query={{ ...range, ouId }} />
        <ExportButtons range={range} />
      </div>
      {pl.error ? (
        <LoadProblem forbidden={pl.forbidden} message={t('money.error.report', 'The report could not be loaded.')} onRetry={pl.refetch} area={t('money.reports.area', 'the money reports')} />
      ) : (
        d && (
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
        )
      )}
    </div>
  );
}

// ── balance sheet ──────────────────────────────────────────────────────────

function BalanceSheetReport({ ouId }: { ouId: number | null }) {
  const t = useTranslation('admin');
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
      <div className="flex flex-wrap items-end gap-3">
        <div className="w-full sm:w-52">
          <DatePicker label={t('money.report.asOf', 'On')} value={asOf} onChange={(v) => v && setAsOf(isoDay(v))} />
        </div>
        <label className="flex items-center gap-2 pb-2 text-sm">
          <Checkbox checked={compare} onCheckedChange={(v) => setCompare(v === true)} />
          {t('money.report.besideYearEarlier', 'Beside a year earlier')}
        </label>
        <SaveButtons report="balance_sheet" query={{ asOf, ouId }} />
      </div>
      {bs.error ? (
        <LoadProblem forbidden={bs.forbidden} message={t('money.error.report', 'The report could not be loaded.')} onRetry={bs.refetch} area={t('money.reports.area', 'the money reports')} />
      ) : (
        d && (
          <>
            {!d.balanced && (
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

function CashFlowReport({ ouId }: { ouId: number | null }) {
  const t = useTranslation('admin');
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
      <div className="flex flex-wrap items-end gap-3">
        <DateRange from={range.from} to={range.to} onChange={setRange} />
        <SaveButtons report="cash_flow" query={{ ...range, ouId }} />
      </div>
      {cf.error ? (
        <LoadProblem forbidden={cf.forbidden} message={t('money.error.report', 'The report could not be loaded.')} onRetry={cf.refetch} area={t('money.reports.area', 'the money reports')} />
      ) : (
        d && (
          <div className="overflow-x-auto rounded-lg border border-border">
            <table className="w-full text-sm" data-testid="cash-flow">
              <thead className="bg-muted/50">
                <tr>
                  <th className="px-4 py-3 text-start font-medium">{t('money.report.month', 'Month')}</th>
                  <th className="px-4 py-3 text-end font-medium">{t('money.report.start', 'At the start')}</th>
                  <th className="px-4 py-3 text-end font-medium">{t('money.overview.in', 'In')}</th>
                  <th className="px-4 py-3 text-end font-medium">{t('money.overview.out', 'Out')}</th>
                  <th className="px-4 py-3 text-end font-medium">{t('money.report.end', 'At the end')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {d.months.map((m) => (
                  <tr key={m.month} className="h-12">
                    <td className="px-4">{dates.calendarLabel(`${m.from}T12:00:00Z`, 'monthYear') ?? ''}</td>
                    <td className="px-4 text-end">
                      <Money minor={m.opening_minor ?? 0} currency={d.currency} />
                    </td>
                    <td className="px-4 text-end">
                      <Money minor={m.in_minor} currency={d.currency} />
                    </td>
                    <td className="px-4 text-end">
                      <Money minor={m.out_minor} currency={d.currency} />
                    </td>
                    <td className="px-4 text-end">
                      <Money minor={m.closing_minor ?? 0} currency={d.currency} />
                    </td>
                  </tr>
                ))}
              </tbody>
              <tfoot className="border-t border-border">
                <tr className="h-12 font-semibold">
                  <td className="px-4">{t('money.invoice.total', 'Total')}</td>
                  <td className="px-4 text-end">
                    <Money minor={d.opening_minor} currency={d.currency} />
                  </td>
                  <td className="px-4 text-end">
                    <Money minor={d.in_minor} currency={d.currency} />
                  </td>
                  <td className="px-4 text-end">
                    <Money minor={d.out_minor} currency={d.currency} />
                  </td>
                  <td className="px-4 text-end">
                    <Money minor={d.closing_minor} currency={d.currency} />
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>
        )
      )}
    </div>
  );
}

// ── aged receivables and payables ──────────────────────────────────────────

function AgedReport({ side }: { side: 'sale' | 'purchase' }) {
  const t = useTranslation('admin');
  const { has } = useCapabilities();
  const allowed = has(side === 'sale' ? 'invoices:read' : 'bills:read');
  const [basis, setBasis] = useState<AgedBasis>('due_date');
  const aged = useFetch(
    () => (allowed ? (side === 'sale' ? accountingApi.agedReceivables({ basis }) : accountingApi.agedPayables({ basis })) : Promise.resolve(null)),
    [allowed, side, basis]
  );
  const d: AgedReceivables | null = aged.data;
  if (!allowed) {
    return <NoAccess area={side === 'sale' ? t('money.invoices.area', 'invoices') : t('money.bills.area', 'bills')} permission={side === 'sale' ? 'invoices:read' : 'bills:read'} />;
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
    <div className="flex flex-wrap items-end gap-3">
      <div className="w-full space-y-1.5 sm:w-60">
        <label htmlFor={`aged-basis-${side}`} className="text-sm font-medium">
          {t('money.aged.countFrom', 'Count from')}
        </label>
        <Select value={basis} onValueChange={(v) => setBasis(v as AgedBasis)}>
          <SelectTrigger id={`aged-basis-${side}`} className="w-full" data-testid="aged-basis">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="due_date">{t('money.aged.fromDueDate', 'The due date')}</SelectItem>
            <SelectItem value="invoice_date">{t('money.aged.fromInvoiceDate', 'The invoice date')}</SelectItem>
          </SelectContent>
        </Select>
      </div>
      <SaveButtons report={side === 'sale' ? 'aged_receivables' : 'aged_payables'} query={{ basis }} />
    </div>
  );

  return aged.error ? (
    <div className="space-y-4">
      {controls}
      <LoadProblem forbidden={aged.forbidden} message={t('money.error.report', 'The report could not be loaded.')} onRetry={aged.refetch} area={t('money.reports.area', 'the money reports')} />
    </div>
  ) : d ? (
    <div className="space-y-4">
      {controls}
      <div className="overflow-x-auto rounded-lg border border-border">
        <table className="w-full text-sm" data-testid={side === 'sale' ? 'aged-receivables' : 'aged-payables'}>
          <thead className="bg-muted/50">
            <tr>
              <th className="px-4 py-3 text-start font-medium">{side === 'sale' ? t('money.column.customer', 'Customer') : t('money.column.supplier', 'Supplier')}</th>
              {buckets.map((b) => (
                <th key={b.key} className="px-4 py-3 text-end font-medium">
                  {b.label}
                </th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-border">
            {d.rows.length === 0 && (
              <tr className="h-12">
                <td className="px-4 text-muted-foreground" colSpan={buckets.length + 1}>
                  {side === 'sale' ? t('money.aged.noneOwed', 'Nobody owes you anything.') : t('money.aged.noneOwing', 'You owe nobody anything.')}
                </td>
              </tr>
            )}
            {d.rows.map((r) => (
              <tr key={r.contact_id} className="h-12">
                <td className="px-4">
                  <Link href={`/contacts/${r.contact_id}`} className="hover:underline">
                    <UserText>{r.contact_name}</UserText>
                  </Link>
                </td>
                {buckets.map((b) => {
                  const v = (r as Record<string, unknown>)[b.key];
                  const minor = typeof v === 'number' ? v : 0;
                  return (
                    <td key={b.key} className={`px-4 text-end ${b.key !== 'not_due' && b.key !== 'balance_minor' && minor > 0 ? 'text-destructive' : ''}`}>
                      {minor !== 0 ? <Money minor={minor} currency={d.currency} className={b.key === 'balance_minor' ? 'font-semibold' : undefined} /> : null}
                    </td>
                  );
                })}
              </tr>
            ))}
          </tbody>
          <tfoot className="border-t border-border">
            <tr className="h-12 font-semibold">
              <td className="px-4">{t('money.invoice.total', 'Total')}</td>
              {buckets.map((b) => (
                <td key={b.key} className="px-4 text-end">
                  <Money minor={d.totals[b.key] ?? 0} currency={d.currency} />
                </td>
              ))}
            </tr>
          </tfoot>
        </table>
      </div>
    </div>
  ) : null;
}

// ── shared pieces ──────────────────────────────────────────────────────────

function compareLabel(t: ReturnType<typeof useTranslation>, compare: Compare): string {
  return compare === 'previous_year' ? t('money.report.yearEarlier', 'A year earlier') : t('money.report.periodBefore', 'The period before');
}

function ReportTable({ compareHeader, testId, children }: { compareHeader: string | null; testId: string; children: React.ReactNode }) {
  const t = useTranslation('admin');
  return (
    <div className="overflow-x-auto rounded-lg border border-border">
      <table className="w-full text-sm" data-testid={testId}>
        <thead className="bg-muted/50">
          <tr>
            <th className="px-4 py-3 text-start font-medium">{t('money.accounts.account', 'Account')}</th>
            <th className="px-4 py-3 text-end font-medium">{t('money.report.amount', 'Amount')}</th>
            {compareHeader && <th className="px-4 py-3 text-end font-medium">{compareHeader}</th>}
            {compareHeader && <th className="px-4 py-3 text-end font-medium">{t('money.report.change', 'Change')}</th>}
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
    <tbody className="divide-y divide-border border-b border-border">
      <tr className="h-10 bg-muted/20">
        <th colSpan={withCompare ? 4 : 2} className="px-4 text-start font-semibold">
          {title}
        </th>
      </tr>
      {section.rows.map((r, i) => (
        <tr key={r.account_id ?? r.line ?? i} className="h-12">
          <td className="px-4">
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
          <td className="px-4 text-end">
            <Money minor={r.amount_minor} currency={currency} />
          </td>
          {withCompare && (
            <td className="px-4 text-end text-muted-foreground">
              <Money minor={r.compare_minor ?? 0} currency={currency} />
            </td>
          )}
          {withCompare && <Change now={r.amount_minor} then={r.compare_minor ?? 0} />}
        </tr>
      ))}
      <tr className="h-12 font-semibold">
        <td className="px-4">{t('money.report.totalOf', 'Total {what}', { what: title.toLowerCase() })}</td>
        <td className="px-4 text-end">
          <Money minor={section.total_minor} currency={currency} />
        </td>
        {withCompare && (
          <td className="px-4 text-end text-muted-foreground">
            <Money minor={section.compare_minor ?? section.rows.reduce((s, r) => s + (r.compare_minor ?? 0), 0)} currency={currency} />
          </td>
        )}
        {withCompare && <td />}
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
    <tbody>
      <tr className={`h-12 ${strong ? 'font-semibold' : ''}`} data-testid={testId}>
        <td className="px-4">{label}</td>
        <td className="px-4 text-end">
          <Money minor={minor} currency={currency} />
        </td>
        {withCompare && (
          <td className="px-4 text-end text-muted-foreground">
            <Money minor={compare ?? 0} currency={currency} />
          </td>
        )}
        {withCompare && <Change now={minor} then={compare ?? 0} />}
      </tr>
    </tbody>
  );
}

/** The change in percent, in words beside the number; nothing when there was nothing before. */
function Change({ now, then }: { now: number; then: number }) {
  if (then === 0) return <td className="px-4 text-end text-muted-foreground" />;
  const pct = Math.round(((now - then) / Math.abs(then)) * 100);
  return (
    <td className="px-4 text-end">
      <bdi dir="ltr" className="font-mono">
        {pct > 0 ? '+' : ''}
        {pct}%
      </bdi>
    </td>
  );
}

/**
 * Save the report on screen as PDF (the workspace's report layout) or Excel,
 * for the same choices. PDF prints through the documents, so it shows only to
 * people who may render documents; Excel needs nothing more than the report.
 */
function SaveButtons({ report, query }: { report: MoneyReportKey; query: MoneyReportQuery }) {
  const t = useTranslation('admin');
  const { has } = useCapabilities();
  const [busy, setBusy] = useState<'pdf' | 'xlsx' | null>(null);
  const [note, setNote] = useState<{ text: string; problem: boolean } | null>(null);
  const name = `${report.replace(/_/g, '-')}-${query.to ?? query.asOf ?? today()}`;
  const save = async (kind: 'pdf' | 'xlsx') => {
    setBusy(kind);
    setNote(null);
    try {
      if (kind === 'xlsx') {
        saveFile(await accountingApi.reportWorkbook(report, query), `${name}.xlsx`);
      } else {
        const pdf = await accountingApi.reportPdf(report, query);
        if (pdf) {
          saveFile(pdf, `${name}.pdf`);
        } else {
          setNote({ text: t('money.report.pdfLater', 'The PDF is being made. You’ll find it in Documents in a moment.'), problem: false });
        }
      }
    } catch (e) {
      setNote({ text: accountingErrorText(e), problem: true });
    } finally {
      setBusy(null);
    }
  };
  return (
    <div className="flex flex-wrap items-center gap-2">
      {has('documents:render') && (
        <Button variant="outline" loading={busy === 'pdf'} onClick={() => void save('pdf')} data-testid={`save-pdf-${report}`}>
          <Icon name="download" />
          {t('money.report.savePdf', 'PDF')}
        </Button>
      )}
      <Button variant="outline" loading={busy === 'xlsx'} onClick={() => void save('xlsx')} data-testid={`save-xlsx-${report}`}>
        <Icon name="download" />
        {t('money.report.saveExcel', 'Excel')}
      </Button>
      {note && <p className={`text-sm ${note.problem ? 'text-destructive' : 'text-muted-foreground'}`}>{note.text}</p>}
    </div>
  );
}

function ExportButtons({ range }: { range: { from: string; to: string } }) {
  const t = useTranslation('admin');
  const [busy, setBusy] = useState<string | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const save = async (kind: 'entries' | 'trial-balance') => {
    setBusy(kind);
    setProblem(null);
    try {
      const blob = await accountingApi.exportCsv(kind, range);
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `${kind}-${range.from}-to-${range.to}.csv`;
      a.click();
      URL.revokeObjectURL(url);
    } catch (e) {
      setProblem(accountingErrorText(e));
    } finally {
      setBusy(null);
    }
  };
  return (
    <div className="flex flex-wrap items-center gap-2">
      <Button variant="outline" loading={busy === 'entries'} onClick={() => void save('entries')} data-testid="export-entries">
        <Icon name="download" />
        {t('money.report.exportEntries', 'Entries for your accountant (CSV)')}
      </Button>
      <Button variant="outline" loading={busy === 'trial-balance'} onClick={() => void save('trial-balance')} data-testid="export-tb">
        <Icon name="download" />
        {t('money.report.exportTb', 'Trial balance (CSV)')}
      </Button>
      {problem && <p className="text-sm text-destructive">{problem}</p>}
    </div>
  );
}
