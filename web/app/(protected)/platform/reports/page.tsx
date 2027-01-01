'use client';

/**
 * Platform › Reports (design section 45 §4.4, §4.5): one report at a time over
 * chosen days, from core and from plugins. A report says its own columns and
 * what each one holds; this page only draws them.
 */

import { useState } from 'react';
import { FieldSelect } from '@/components/field-select';
import { LoadProblem } from '@/components/load-problem';
import { BasisPoints, Labelled, useLocalName, usePlatformErrorText } from '@/components/platform/bits';
import { PlatformPage, usePlatform } from '@/components/platform/platform-frame';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { useFetch } from '@/hooks/useFetch';
import { PlatformRequestError, platformApi, type PlatformReport } from '@/lib/platform/api';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { Money } from '@whity/ui/money/money';

type Row = Record<string, unknown>;

export default function PlatformReportsPage() {
  const t = useTranslation('admin');
  const name = useLocalName();
  const errorText = usePlatformErrorText();
  const [chosen, setChosen] = useState<string | null>(null);
  const [from, setFrom] = useState('');
  const [until, setUntil] = useState('');
  const reports = useFetch(() => platformApi.reports(), []);
  const key = chosen ?? reports.data?.[0]?.key ?? null;
  const report = useFetch(() => (key === null ? Promise.resolve(null) : platformApi.report(key, from, until)), [key, from, until]);
  const failed = reports.error !== null || report.error !== null;
  const why = reports.failure ?? report.failure;
  // While another report loads, the old rows don't belong under its name.
  const shown = report.data?.key === key ? report.data : null;

  return (
    <PlatformPage tab="reports" description={t('marketplace.reports.description', 'Your platform in figures. Leave the days empty for the last year.')}>
      <div className="flex flex-wrap items-end gap-3">
        <div className="w-full sm:w-72">
          <Labelled id="report-key" label={t('marketplace.report.which', 'Report')}>
            <FieldSelect id="report-key" value={key ?? ''} onChange={setChosen} options={(reports.data ?? []).map((one) => ({ value: one.key, label: name(one.label) }))} />
          </Labelled>
        </div>
        <div className="w-full sm:w-48">
          <Input id="report-from" type="date" label={t('marketplace.report.from', 'From')} value={from} onChange={(e) => setFrom(e.target.value)} />
        </div>
        <div className="w-full sm:w-48">
          <Input id="report-until" type="date" label={t('marketplace.report.until', 'To')} value={until} onChange={(e) => setUntil(e.target.value)} />
        </div>
      </div>
      {failed ? (
        <LoadProblem
          forbidden={reports.forbidden || report.forbidden}
          message={why instanceof PlatformRequestError && why.code !== null ? errorText(why) : t('marketplace.error.report', 'This report could not be made. Choose up to two years, or try again.')}
          onRetry={() => void (reports.error ? reports.refetch() : report.refetch())}
          area={t('marketplace.area', 'the platform')}
        />
      ) : (
        <ReportTable report={shown} loading={reports.loading || shown === null} />
      )}
    </PlatformPage>
  );
}

function ReportTable({ report, loading }: { report: PlatformReport | null; loading: boolean }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const columns: DataTableColumn<Row>[] = (report?.columns ?? []).map((column) => ({
    id: column.key,
    phoneHide: (row) => row[column.key] === null || row[column.key] === undefined || row[column.key] === '',
    header: name(column.label),
    cell: (row) => <ReportCell kind={column.kind} value={row[column.key]} />,
  }));

  return (
    <DataTable
      columns={columns}
      data={(report?.rows ?? []) as Row[]}
      isLoading={loading}
      getRowId={(row) => JSON.stringify(row)}
      emptyState={{ title: t('marketplace.report.empty', 'Nothing in these days'), description: t('marketplace.report.emptyHint', 'Choose other days.') }}
    />
  );
}

function ReportCell({ kind, value }: { kind: PlatformReport['columns'][number]['kind']; value: unknown }) {
  const dates = useDateDisplay();
  const { platform } = usePlatform();
  if (value === null || value === undefined || value === '') return <span className="text-muted-foreground">–</span>;
  if (kind === 'money') return <Money minor={Number(value)} currency={platform.currency} />;
  if (kind === 'percent') return <BasisPoints value={Number(value)} />;
  if (kind === 'date') return <>{dates.date(String(value)) ?? '–'}</>;
  if (kind === 'number') {
    return (
      <bdi dir="ltr" className="font-mono tabular-nums">
        {String(value)}
      </bdi>
    );
  }
  return <UserText>{String(value)}</UserText>;
}
