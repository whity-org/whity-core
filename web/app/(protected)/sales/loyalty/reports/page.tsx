'use client';

/**
 * /sales/loyalty/reports (WHIT-1524, design section 45 §12, MK.30): how loyalty
 * is doing, one report at a time, for any dates up to a year: by programme, by
 * day, by branch and by staff member, the rewards, who joined, and what expires
 * next, and referrals by month (WHIT-1551). The same table saves as Excel, and as a PDF for someone who may make
 * documents.
 *
 * Staff are listed by name and never ranked, and only people who manage loyalty
 * see them. What customers spent isn't kept by loyalty, and the page says so.
 */

import { useState } from 'react';
import { AdminHeader } from '@/components/admin/admin-header';
import { FieldSelect } from '@/components/field-select';
import { LoadProblem } from '@/components/load-problem';
import { LoyaltyNav } from '@/components/loyalty/staff-bits';
import { countText } from '@/components/loyalty/words';
import { DateRange, thisMonth } from '@/components/money/ledger-bits';
import { NoAccess } from '@/components/no-access';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { isoDay, saveFile } from '@/lib/accounting/api';
import { LOYALTY_MANAGE, LOYALTY_READ } from '@/lib/loyalty/api';
import { ReportRequestError, workspaceReportsApi, type ReportDates, type ReportTableColumn } from '@/lib/reports/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

const REPORTS = ['loyalty_programs', 'loyalty_days', 'loyalty_branches', 'loyalty_staff', 'loyalty_rewards', 'loyalty_customers', 'loyalty_expiring', 'loyalty_referrals'] as const;
type Report = (typeof REPORTS)[number];
type Row = Record<string, unknown>;

function nextDays(days: number): ReportDates {
  const now = new Date();
  return { from: isoDay(now), to: isoDay(new Date(now.getFullYear(), now.getMonth(), now.getDate() + days)) };
}

export default function LoyaltyReportsPage() {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const { has, loading: accessLoading } = useCapabilities();
  const [report, setReport] = useState<Report>('loyalty_programs');
  // What expires lies ahead; the rest is what happened.
  const [past, setPast] = useState(thisMonth);
  const [ahead, setAhead] = useState(() => nextDays(30));
  const [busy, setBusy] = useState<'pdf' | 'xlsx' | null>(null);
  const [note, setNote] = useState<{ text: string; problem: boolean } | null>(null);
  const [range, setRange] = report === 'loyalty_expiring' ? [ahead, setAhead] : [past, setPast];
  const canRead = has(LOYALTY_READ);
  const asked = `${report} ${range.from} ${range.to}`;
  const table = useFetch(
    async () => {
      if (!canRead) return null;
      try {
        return { asked, data: await workspaceReportsApi.table(report, range), refused: null };
      } catch (e) {
        if (e instanceof ReportRequestError && e.serverMessage !== null) return { asked, data: null, refused: e.serverMessage };
        throw e;
      }
    },
    [canRead, asked]
  );

  if (!accessLoading && !canRead) {
    return <NoAccess area={t('loyalty.area', 'loyalty')} permission={LOYALTY_READ} />;
  }

  const titles: Record<Report, string> = {
    loyalty_programs: t('report.loyalty.programs', 'Loyalty by programme'),
    loyalty_days: t('report.loyalty.days', 'Loyalty by day'),
    loyalty_branches: t('report.loyalty.branches', 'Loyalty by branch'),
    loyalty_staff: t('report.loyalty.staff', 'Loyalty by staff member'),
    loyalty_rewards: t('report.loyalty.rewards', 'Loyalty rewards'),
    loyalty_customers: t('report.loyalty.customers', 'Customers who joined'),
    loyalty_expiring: t('report.loyalty.expiring', 'Stamps and points that expire'),
    loyalty_referrals: t('report.referrals.title', 'Referrals by month'),
  };
  const came = t('loyalty.report.came', 'Came back counts customers who had collected or used something before these dates.');
  const hints: Record<Report, string> = {
    loyalty_programs: came,
    loyalty_days: t('loyalty.report.cameDay', 'Came back counts customers who had collected or used something before that day. Days when nothing happened are left out.'),
    loyalty_branches: t('loyalty.report.branches', 'The branch is the one the staff member belonged to at the time.'),
    loyalty_staff: t('loyalty.report.staff', 'Listed by name. Who gave stamps and points, and who handed over rewards.'),
    loyalty_rewards: t('loyalty.report.rewards', 'Every reward you give now, also when nobody took it.'),
    loyalty_customers: t('loyalty.report.customers', 'Who joined between these dates, and everything they did since.'),
    loyalty_expiring: t('loyalty.report.expiring', 'What each customer loses next if they don’t use it by its last day.'),
    loyalty_referrals: t('loyalty.report.referrals', 'Invites are links opened and codes typed. The cost is what the perks were worth when they were given.'),
  };

  const shown = table.data?.asked === asked ? table.data : null;
  const cell = (column: ReportTableColumn, value: unknown) => {
    if (value === null || value === undefined || value === '') return <span className="text-muted-foreground">–</span>;
    if (column.type === 'number') return <bdi dir="ltr" className="tabular-nums">{countText(Number(value))}</bdi>;
    if (column.type === 'date') return <span className="whitespace-nowrap">{dates.date(String(value))}</span>;
    if (column.key === 'mobile') return <bdi dir="ltr" className="whitespace-nowrap">{String(value)}</bdi>;
    return <UserText>{String(value)}</UserText>;
  };
  const columns: DataTableColumn<Row>[] = (shown?.data?.columns ?? []).map((column) => ({
    id: column.key,
    header: column.label,
    enableSorting: false,
    cell: (row) => cell(column, row[column.key]),
  }));

  const save = async (kind: 'pdf' | 'xlsx') => {
    setBusy(kind);
    setNote(null);
    const name = `${report.replace(/_/g, '-')}-${range.to}`;
    try {
      const file = kind === 'xlsx' ? await workspaceReportsApi.workbook(report, range) : await workspaceReportsApi.pdf(report, range);
      if (file) saveFile(file, `${name}.${kind}`);
      else setNote({ text: t('money.report.pdfLater', 'The PDF is being made. You’ll find it in Documents in a moment.'), problem: false });
    } catch (e) {
      const words = e instanceof ReportRequestError ? e.serverMessage : null;
      setNote({ text: words ?? t('loyalty.report.saveFailed', 'The file wasn’t made. Try again.'), problem: true });
    } finally {
      setBusy(null);
    }
  };

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('sales.title', 'Sales')}
        description={t('loyalty.description', 'Stamps and points your customers collect, and the rewards you give them.')}
        action={
          <div className="flex flex-wrap gap-2">
            {has('documents:render') && (
              <Button variant="outline" loading={busy === 'pdf'} onClick={() => void save('pdf')} data-testid="loyalty-report-pdf">
                <Icon name="download" />
                {t('money.report.savePdf', 'PDF')}
              </Button>
            )}
            <Button loading={busy === 'xlsx'} onClick={() => void save('xlsx')} data-testid="loyalty-report-xlsx">
              <Icon name="download" />
              {t('money.report.saveExcel', 'Excel')}
            </Button>
          </div>
        }
      />
      <SalesTabs current="loyalty" />
      <LoyaltyNav current="reports" />

      <div className="flex flex-wrap items-end gap-3">
        <div className="flex w-full flex-col gap-1 sm:w-72">
          <label htmlFor="loyalty-report" className="text-xs font-semibold text-foreground">
            {t('reports.which', 'Report')}
          </label>
          <FieldSelect
            id="loyalty-report"
            value={report}
            onChange={(v) => {
              setReport(v as Report);
              setNote(null);
            }}
            options={REPORTS.filter((r) => r !== 'loyalty_staff' || has(LOYALTY_MANAGE)).map((r) => ({ value: r, label: titles[r] }))}
          />
        </div>
        <DateRange from={range.from} to={range.to} onChange={setRange} />
      </div>
      {note && (
        <Alert variant={note.problem ? 'destructive' : 'default'} role={note.problem ? 'alert' : 'status'}>
          <AlertDescription>{note.text}</AlertDescription>
        </Alert>
      )}

      <section className="space-y-3" aria-label={titles[report]}>
        <div className="space-y-1">
          <h2 className="text-base font-semibold">{titles[report]}</h2>
          <p className="text-sm text-muted-foreground">{hints[report]}</p>
        </div>
        {table.error ? (
          <LoadProblem forbidden={table.forbidden} message={t('reports.error', 'The report could not be loaded.')} onRetry={table.refetch} area={t('loyalty.area', 'loyalty')} />
        ) : shown?.refused ? (
          <Alert variant="destructive" role="alert">
            <AlertDescription>{t('loyalty.report.dates', 'Choose dates at most a year apart, the first one before the last.')}</AlertDescription>
          </Alert>
        ) : (
          <DataTable
            key={asked}
            ariaLabel={titles[report]}
            columns={columns}
            data={(shown?.data?.rows ?? []) as Row[]}
            isLoading={shown === null}
            getRowId={(_, i) => String(i)}
            emptyState={{
              title: t('loyalty.report.none', 'Nothing between these dates'),
              description: t('loyalty.report.noneHint', 'Choose other dates, or come back when customers have collected something.'),
            }}
          />
        )}
        {shown?.data?.truncated && (
          <p className="text-sm">{t('loyalty.report.cut', 'Showing the first {shown} of {total}. Choose fewer days to see the rest.', { shown: countText(shown.data.rows.length), total: countText(shown.data.total_rows) })}</p>
        )}
      </section>

      <p className="max-w-prose text-sm text-muted-foreground" data-testid="loyalty-report-about">
        {t(
          'loyalty.report.about',
          'These reports count stamps, points and rewards. Anything undone is left out, and so are corrections. What customers spent isn’t kept here: your sales are in Money.'
        )}
      </p>
    </div>
  );
}
