'use client';

/**
 * Sales › Reports (WHIT-1460, design section 42 §9): one report at a time,
 * picked from the eight, for a period (or chosen dates) in the workspace's
 * time zone, a pipeline and a person, with a trend against the period before.
 * Pipeline by stage and Forecast describe now, so they take no period.
 *
 * `deals:reports` sees everyone and may pick a person; anyone else with
 * `deals:read` always sees their own figures. Amounts stay in their own
 * currency, one line each; bars measure counts, rates and days only. The one
 * main button downloads the report as a spreadsheet in the reader's language.
 */

import { useState } from 'react';
import { AdminHeader } from '@/components/admin/admin-header';
import { FigureCell, phoneBody, phoneHead, phoneName, phoneRow, phoneTable } from '@/components/money/phone-figures';
import { DealOwner, useDealPeople, useLocalName, useSourceLabel } from '@/components/crm/deal-bits';
import { BarCell, MoneyLines, Tile, useReportTrend } from '@/components/crm/report-bits';
import { FieldSelect } from '@/components/field-select';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { Input } from '@/components/ui/input';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useCrmErrorText } from '@/components/crm/use-crm-refusal';
import { CrmRequestError, DEALS_READ, LEADS_READ, crmApi } from '@/lib/crm/api';
import {
  DEALS_REPORTS,
  REPORT_KEYS,
  REPORT_PERIODS,
  SNAPSHOT_REPORTS,
  days,
  percent,
  reportCsvUrl,
  reportsApi,
  type CrmReport,
  type MoneyLine,
  type ReportKey,
  type ReportPeriod,
  type ReportQuery,
  type ReportRow,
  type WinRateBy,
} from '@/lib/crm/reports';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Icon } from '@whity/ui/icon';
import { Skeleton } from '@whity/ui/skeleton';
import { ToggleGroup } from '@whity/ui/toggle-group';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';

const CHOSEN = 'chosen';
const ALL = 'all';

export default function SalesReportsPage() {
  const t = useTranslation('admin');
  const errorText = useCrmErrorText();
  const language = useLanguageCode() ?? 'en';
  const { has, loading: accessLoading } = useCapabilities();
  const everyone = has(DEALS_REPORTS);
  const people = useDealPeople();
  const pipelines = useFetch(() => (has(DEALS_READ) ? crmApi.pipelines() : Promise.resolve([])), [has(DEALS_READ)]);
  const name = useLocalName();
  const [key, setKey] = useState<ReportKey>('by_stage');
  const [period, setPeriod] = useState<string>('this_month');
  const [fromDay, setFromDay] = useState('');
  const [toDay, setToDay] = useState('');
  const [pipelineId, setPipelineId] = useState<string>(ALL);
  const [person, setPerson] = useState<string>(ALL);
  const [by, setBy] = useState<WinRateBy>('owner');

  const snapshot = SNAPSHOT_REPORTS.includes(key);
  const chosen = !snapshot && period === CHOSEN;
  const waitingForDates = chosen && (!/^\d{4}-\d{2}-\d{2}$/.test(fromDay) || !/^\d{4}-\d{2}-\d{2}$/.test(toDay));
  const query: ReportQuery = {
    period: chosen ? null : (period as ReportPeriod),
    from: chosen ? fromDay : null,
    to: chosen ? toDay : null,
    pipelineId: pipelineId === ALL ? null : Number(pipelineId),
    owner: everyone && person !== ALL ? Number(person) : null,
    by: key === 'win_rate' ? by : null,
  };
  const report = useFetch<CrmReport | null>(
    () => (has(DEALS_READ) && !waitingForDates ? reportsApi.report(key, query) : Promise.resolve(null)),
    [key, period, fromDay, toDay, pipelineId, person, by, waitingForDates, has(DEALS_READ)]
  );

  if (!accessLoading && !has(DEALS_READ)) {
    return <NoAccess area={t('reports.area', 'sales reports')} permission={DEALS_READ} />;
  }

  const titles: Record<ReportKey, string> = {
    by_stage: t('reports.key.byStage', 'Pipeline by stage'),
    forecast: t('reports.key.forecast', 'Forecast'),
    win_rate: t('reports.key.winRate', 'Win rate'),
    lost_reasons: t('reports.key.lostReasons', 'Why deals are lost'),
    sales_cycle: t('reports.key.salesCycle', 'How long a sale takes'),
    stage_conversion: t('reports.key.stageConversion', 'Stage to stage'),
    activity: t('reports.key.activity', 'Activity'),
    leads: t('reports.key.leads', 'Leads'),
  };
  const hints: Record<ReportKey, string> = {
    by_stage: t('reports.hint.byStage', 'Open deals in each stage now: how many, what they are worth, and worth weighted by their chance.'),
    forecast: t('reports.hint.forecast', 'Open deals by the month they should close, and what was won in each month so far.'),
    win_rate: t('reports.hint.winRate', 'Of the deals closed in the period, how many were won.'),
    lost_reasons: t('reports.hint.lostReasons', 'Deals lost in the period, by the reason given.'),
    sales_cycle: t('reports.hint.salesCycle', 'Days from adding a deal to winning it, and days spent in each stage.'),
    stage_conversion: t('reports.hint.stageConversion', 'Of the deals that entered each stage in the period, how many moved on and how many were won.'),
    activity: t('reports.hint.activity', 'Notes, calls, emails, meetings and tasks logged in the period, by person.'),
    leads: t('reports.hint.leads', 'Leads added in the period, by where they came from, and how many became customers.'),
  };
  const periodLabels: Record<string, string> = {
    this_month: t('reports.period.thisMonth', 'This month'),
    last_month: t('reports.period.lastMonth', 'Last month'),
    last_3_months: t('reports.period.last3', 'Last 3 months'),
    last_6_months: t('reports.period.last6', 'Last 6 months'),
    last_12_months: t('reports.period.last12', 'Last 12 months'),
    [CHOSEN]: t('reports.period.chosen', 'Choose dates'),
  };
  const available = REPORT_KEYS.filter((k) => k !== 'leads' || has(LEADS_READ));
  const pipelineList = pipelines.data ?? [];

  return (
    <div className="space-y-4 pb-16">
      <AdminHeader
        title={t('sales.title', 'Sales')}
        description={
          report.data?.own
            ? t('reports.descriptionOwn', 'Your own deals and leads, in figures.')
            : t('reports.description', 'How the pipeline is doing, in figures. Worked out from the deals each time.')
        }
        action={
          <Button asChild data-testid="reports-csv">
            <a href={reportCsvUrl(key, query, language)} download>
              <Icon name="download" />
              {t('reports.csv', 'Download as a spreadsheet')}
            </a>
          </Button>
        }
      />
      <SalesTabs current="reports" />

      <Card>
        <CardContent className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <div className="flex flex-col gap-1">
            <label htmlFor="reports-key" className="text-xs font-semibold text-foreground">
              {t('reports.which', 'Report')}
            </label>
            <FieldSelect id="reports-key" value={key} onChange={(v) => setKey(v as ReportKey)} options={available.map((k) => ({ value: k, label: titles[k] }))} />
          </div>
          {!snapshot && (
            <div className="flex flex-col gap-1">
              <label htmlFor="reports-period" className="text-xs font-semibold text-foreground">
                {t('reports.period.label', 'Period')}
              </label>
              <FieldSelect id="reports-period" value={period} onChange={setPeriod} options={[...REPORT_PERIODS, CHOSEN].map((p) => ({ value: p, label: periodLabels[p] }))} />
            </div>
          )}
          {chosen && (
            <>
              <Input id="reports-from" type="date" dir="ltr" label={t('reports.from', 'From')} value={fromDay} onChange={(e) => setFromDay(e.target.value)} />
              <Input id="reports-to" type="date" dir="ltr" label={t('reports.to', 'To')} value={toDay} onChange={(e) => setToDay(e.target.value)} />
            </>
          )}
          {pipelineList.length > 1 && key !== 'activity' && key !== 'leads' && (
            <div className="flex flex-col gap-1">
              <label htmlFor="reports-pipeline" className="text-xs font-semibold text-foreground">
                {t('deals.filter.pipeline', 'Pipeline')}
              </label>
              <FieldSelect
                id="reports-pipeline"
                value={pipelineId}
                onChange={setPipelineId}
                options={[
                  ...(key === 'by_stage' || key === 'stage_conversion' ? [] : [{ value: ALL, label: t('deals.filter.allPipelines', 'All pipelines') }]),
                  ...pipelineList.map((p) => ({ value: String(p.id), label: name(p.names, p.name) })),
                ]}
              />
            </div>
          )}
          {everyone && (
            <div className="flex flex-col gap-1">
              <label htmlFor="reports-person" className="text-xs font-semibold text-foreground">
                {t('reports.person', 'Person')}
              </label>
              <FieldSelect
                id="reports-person"
                value={person}
                onChange={setPerson}
                options={[{ value: ALL, label: t('reports.everyone', 'Everyone') }, ...(people.data ?? []).map((p) => ({ value: String(p.id), label: p.display_name }))]}
              />
            </div>
          )}
        </CardContent>
      </Card>

      {report.error ? (
        <LoadProblem forbidden={report.forbidden} message={report.failure instanceof CrmRequestError && report.failure.code !== null ? errorText(report.failure) : t('reports.error', 'The report could not be loaded.')} onRetry={report.refetch} area={t('reports.area', 'sales reports')} />
      ) : waitingForDates ? (
        <p className="text-sm text-muted-foreground">{t('reports.chooseDates', 'Choose the first and last day.')}</p>
      ) : report.data === null || report.data.key !== key ? (
        <div role="status" aria-busy="true" aria-label={t('reports.loading', 'Loading the report')} className="space-y-3">
          <Skeleton className="h-24 w-full rounded-card" />
          <Skeleton className="h-64 w-full rounded-card" />
        </div>
      ) : (
        <ReportBody report={report.data} title={titles[key]} hint={hints[key]} by={by} onBy={setBy} />
      )}
    </div>
  );
}

function ReportBody({ report, title, hint, by, onBy }: { report: CrmReport; title: string; hint: string; by: WinRateBy; onBy: (by: WinRateBy) => void }) {
  const t = useTranslation('admin');
  const trend = useReportTrend();
  const name = useLocalName();
  const sourceLabel = useSourceLabel();
  const totals = (report.totals ?? {}) as Record<string, unknown>;
  const previous = (report.previous ?? null) as Record<string, unknown> | null;
  const rows = (report.rows ?? []) as ReportRow[];
  const num = (v: unknown): number => (typeof v === 'number' ? v : 0);
  const rate = (v: unknown): number | null => (typeof v === 'number' ? v : null);
  const label = (row: ReportRow): string => {
    if (report.key === 'leads' || (report.key === 'win_rate' && report.by === 'source')) return sourceLabel(row.key);
    if (report.key === 'forecast') return row.key;
    return typeof row.label === 'string' ? row.label : name(row.label, row.key);
  };
  const max = (field: string): number => Math.max(1, ...rows.map((r) => num(r[field])));

  let tiles: React.ReactNode = null;
  let head: string[] = [];
  let cells: (row: ReportRow) => React.ReactNode[] = () => [];

  switch (report.key) {
    case 'by_stage':
      tiles = (
        <>
          <Tile id="count" label={t('reports.openDeals', 'Open deals')}>{num(totals.count)}</Tile>
          <Tile id="value" label={t('deals.column.value', 'Value')}><MoneyLines lines={totals.money as MoneyLine[]} /></Tile>
          <Tile id="weighted" label={t('deals.weighted', 'Weighted value')}><MoneyLines lines={totals.money as MoneyLine[]} field="weighted_minor" /></Tile>
        </>
      );
      head = [t('deals.column.stage', 'Stage'), t('reports.deals', 'Deals'), t('deals.column.chance', 'Chance'), t('deals.column.value', 'Value'), t('deals.weighted', 'Weighted value')];
      cells = (r) => [<BarCell key="n" text={String(num(r.count))} share={num(r.count) / max('count')} />, <bdi key="p" dir="ltr">{num(r.probability)}%</bdi>, <MoneyLines key="v" lines={r.money} />, <MoneyLines key="w" lines={r.money} field="weighted_minor" />];
      break;
    case 'forecast':
      tiles = (
        <>
          <Tile id="count" label={t('reports.expectedToClose', 'Expected to close')}>{num(totals.count)}</Tile>
          <Tile id="weighted" label={t('deals.weighted', 'Weighted value')}><MoneyLines lines={totals.money as MoneyLine[]} field="weighted_minor" /></Tile>
          <Tile id="overdue" label={t('reports.overdue', 'Past their expected close')} hint={t('reports.overdueHint', 'Open, with a close date already gone')}>
            {num((report.overdue as Record<string, unknown> | undefined)?.count)}
          </Tile>
        </>
      );
      head = [t('reports.month', 'Month'), t('reports.deals', 'Deals'), t('reports.fullValue', 'Full value'), t('deals.weighted', 'Weighted value'), t('reports.wonSoFar', 'Won so far')];
      cells = (r) => [<BarCell key="n" text={String(num(r.count))} share={num(r.count) / max('count')} />, <MoneyLines key="v" lines={r.money} />, <MoneyLines key="w" lines={r.money} field="weighted_minor" />, <MoneyLines key="won" lines={(r.money ?? []).filter((m) => (m.won_minor ?? 0) > 0)} field="won_minor" />];
      break;
    case 'win_rate':
      tiles = (
        <>
          <Tile id="rate" label={t('reports.key.winRate', 'Win rate')} hint={trend.rate(rate(totals.rate), rate(previous?.rate))}><bdi dir="ltr">{percent(rate(totals.rate))}</bdi></Tile>
          <Tile id="won" label={t('deals.status.won', 'Won')} hint={trend.count(num(totals.won), num(previous?.won))}>{num(totals.won)}</Tile>
          <Tile id="lost" label={t('deals.status.lost', 'Lost')}>{num(totals.lost)}</Tile>
        </>
      );
      head = [
        by === 'source' ? t('reports.by.source', 'Where it came from') : by === 'pipeline' ? t('deals.filter.pipeline', 'Pipeline') : t('deals.column.owner', 'Owner'),
        t('reports.key.winRate', 'Win rate'),
        t('deals.status.won', 'Won'),
        t('deals.status.lost', 'Lost'),
        t('reports.wonValue', 'Won value'),
      ];
      cells = (r) => [<BarCell key="r" text={percent(rate(r.rate))} share={rate(r.rate) ?? 0} />, num(r.won), num(r.lost), <MoneyLines key="v" lines={r.money} field="won_minor" />];
      break;
    case 'lost_reasons':
      tiles = (
        <>
          <Tile id="count" label={t('reports.lostDeals', 'Deals lost')} hint={trend.count(num(totals.count), num(previous?.count))}>{num(totals.count)}</Tile>
          <Tile id="value" label={t('reports.lostValue', 'What they were worth')}><MoneyLines lines={totals.money as MoneyLine[]} /></Tile>
        </>
      );
      head = [t('reports.reason', 'Reason'), t('reports.deals', 'Deals'), t('reports.lostValue', 'What they were worth')];
      cells = (r) => [<BarCell key="n" text={String(num(r.count))} share={num(r.count) / max('count')} />, <MoneyLines key="v" lines={r.money} />];
      break;
    case 'sales_cycle':
      tiles = (
        <>
          <Tile id="won" label={t('reports.wonDeals', 'Deals won')}>{num(totals.count)}</Tile>
          <Tile id="average" label={t('reports.averageDays', 'Average days')} hint={trend.days(rate(totals.average_days), rate(previous?.average_days))}><bdi dir="ltr">{days(rate(totals.average_days))}</bdi></Tile>
          <Tile id="median" label={t('reports.medianDays', 'Median days')}><bdi dir="ltr">{days(rate(totals.median_days))}</bdi></Tile>
        </>
      );
      head = [t('deals.column.stage', 'Stage'), t('reports.averageDaysInStage', 'Average days in it'), t('reports.medianDays', 'Median days'), t('reports.deals', 'Deals')];
      cells = (r) => [<BarCell key="a" text={days(rate(r.average_days))} share={num(r.average_days) / max('average_days')} />, <bdi key="m" dir="ltr">{days(rate(r.median_days))}</bdi>, num(r.count)];
      break;
    case 'stage_conversion':
      tiles = <Tile id="entered" label={t('reports.enteredAStage', 'Deals that entered a stage')}>{num(totals.entered)}</Tile>;
      head = [t('deals.column.stage', 'Stage'), t('reports.movedOnRate', 'Moved on'), t('reports.entered', 'Entered'), t('reports.wonRate', 'Won')];
      cells = (r) => [<BarCell key="m" text={percent(rate(r.moved_on_rate))} share={rate(r.moved_on_rate) ?? 0} />, num(r.entered), <bdi key="w" dir="ltr">{percent(rate(r.won_rate))}</bdi>];
      break;
    case 'activity':
      tiles = (
        <>
          <Tile id="total" label={t('reports.logged', 'Logged')} hint={trend.count(num(totals.total), num(previous?.total))}>{num(totals.total)}</Tile>
          <Tile id="no-next" label={t('reports.noNextStep', 'Open deals with no next step')}>{num(totals.no_next_step)}</Tile>
          <Tile id="quiet" label={t('reports.goingQuiet', 'Deals going quiet')}>{num(totals.going_quiet)}</Tile>
        </>
      );
      head = [t('reports.person', 'Person'), t('activity.filter.all', 'All'), t('activity.filter.notes', 'Notes'), t('activity.filter.calls', 'Calls'), t('activity.filter.emails', 'Emails'), t('activity.filter.meetings', 'Meetings'), t('activity.filter.tasks', 'Tasks')];
      cells = (r) => [<BarCell key="t" text={String(num(r.total))} share={num(r.total) / max('total')} />, num(r.note), num(r.call), num(r.email), num(r.meeting), num(r.task)];
      break;
    case 'leads':
      tiles = (
        <>
          <Tile id="new" label={t('reports.newLeads', 'New leads')} hint={trend.count(num(totals.new), num(previous?.new))}>{num(totals.new)}</Tile>
          <Tile id="converted" label={t('leads.status.converted', 'Converted')}>{num(totals.converted)}</Tile>
          <Tile id="rate" label={t('reports.conversionRate', 'Conversion rate')} hint={trend.rate(rate(totals.conversion_rate), rate(previous?.conversion_rate))}><bdi dir="ltr">{percent(rate(totals.conversion_rate))}</bdi></Tile>
          <Tile id="days" label={t('reports.daysToConvert', 'Average days to convert')}><bdi dir="ltr">{days(rate(totals.average_days_to_convert))}</bdi></Tile>
        </>
      );
      head = [t('leads.column.source', 'From'), t('reports.conversionRate', 'Conversion rate'), t('reports.newLeads', 'New leads'), t('leads.status.converted', 'Converted'), t('leads.status.disqualified', 'Not a fit'), t('reports.stillOpen', 'Still open')];
      cells = (r) => [<BarCell key="r" text={percent(rate(r.conversion_rate))} share={rate(r.conversion_rate) ?? 0} />, num(r.new), num(r.converted), num(r.disqualified), num(r.open)];
      break;
  }

  return (
    <>
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-testid="reports-totals">
        {tiles}
      </div>
      <Card>
        <CardHeader className="gap-3">
          <CardTitle>{title}</CardTitle>
          <CardDescription>{hint}</CardDescription>
          {report.key === 'win_rate' && (
            <div data-testid="reports-by">
              <ToggleGroup
                label={t('reports.breakdown', 'Broken down by')}
                className="flex-wrap"
                required
                value={by}
                onChange={(value) => typeof value === 'string' && onBy(value as WinRateBy)}
                options={[
                  { value: 'owner', label: t('deals.column.owner', 'Owner') },
                  { value: 'pipeline', label: t('deals.filter.pipeline', 'Pipeline') },
                  { value: 'source', label: t('reports.by.source', 'Where it came from') },
                ]}
              />
            </div>
          )}
        </CardHeader>
        <CardContent>
          {rows.length === 0 ? (
            <p className="text-sm text-muted-foreground" data-testid="reports-empty">
              {t('reports.empty', 'Nothing in this period yet.')}
            </p>
          ) : (
            <div className="overflow-x-auto">
              <table className={`${phoneTable} w-full text-sm`} data-testid="reports-table">
                <thead className={phoneHead}>
                  <tr className="h-12 border-b border-border text-muted-foreground">
                    {head.map((h, i) => (
                      <th key={h + i} className={i === 0 ? 'pe-4 text-start font-medium' : 'px-2 text-start font-medium'}>
                        {h}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody className={phoneBody}>
                  {rows.map((row) => (
                    <tr key={row.key} className={`${phoneRow} h-12 border-b border-divider max-sm:px-0`} data-testid={`reports-row-${row.key}`}>
                      <td className={`${phoneName} pe-4`}>
                        {report.key === 'win_rate' && report.by === 'owner' && row.key !== 'none' ? <DealOwner name={label(row)} personId={row.key} /> : report.key === 'forecast' ? <bdi dir="ltr">{label(row)}</bdi> : label(row)}
                      </td>
                      {cells(row).map((cell, i) => (
                        <FigureCell key={i} label={head[i + 1]} className="px-2 text-start tabular-nums">
                          {cell}
                        </FigureCell>
                      ))}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </CardContent>
      </Card>
    </>
  );
}
