'use client';

/**
 * What people told the workspace is not working, newest first (WHIT-2180).
 * The open ones and the closed ones, and which page is shown, are in the
 * address, so a link, a reload and the Back button keep them.
 */

import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { EmptyFirstTime } from '@whity/ui/page-states';
import { TabsCard, TabsCardList, TabsContent, TabsTrigger } from '@whity/ui/tabs';
import { useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { PROBLEM_REPORTS_MANAGE } from '@/lib/capabilities';
import { throwUnlessOk } from '@/lib/forbidden';
import { usePageName } from '@/lib/problem-reports/names';
import { useWhen } from '@/lib/problem-reports/use-when';
import { StatusBadge } from './report-parts';
import { useReporter } from './use-reporter';

type Summary = components['schemas']['ProblemReportSummary'];

const PER_PAGE = 25;

export function ReportsList() {
  const t = useTranslation('admin');
  const router = useRouter();
  const pathname = usePathname() ?? '/admin/problem-reports';
  const params = useSearchParams();
  const { has, loading: accessLoading } = useCapabilities();
  const when = useWhen();
  const reporter = useReporter();
  const status = params?.get('status') === 'closed' ? 'closed' : 'open';
  const page = Math.max(1, Number(params?.get('page') ?? 1) || 1);
  const area = t('problemReports.area', 'problem reports');
  const canRead = has(PROBLEM_REPORTS_MANAGE);

  const list = useFetch(async () => {
    if (!canRead) return null;
    const { data, response } = await api.GET('/api/v1/problem-reports', { params: { query: { status, page, per_page: PER_PAGE } } });
    throwUnlessOk(response, 'failed');
    return data ?? null;
  }, [canRead, status, page]);
  const rows = list.data?.data ?? [];
  const pageName = usePageName(rows.map((row) => row.page));

  if (!accessLoading && !canRead) return <NoAccess area={area} permission={PROBLEM_REPORTS_MANAGE} />;

  const show = (next: { status: 'open' | 'closed'; page: number }) => {
    const query = new URLSearchParams();
    if (next.status === 'closed') query.set('status', 'closed');
    if (next.page > 1) query.set('page', String(next.page));
    router.replace(query.size === 0 ? pathname : `${pathname}?${query}`, { scroll: false });
  };

  const columns: DataTableColumn<Summary>[] = [
    {
      id: 'words',
      header: t('problemReports.column.words', 'What went wrong'),
      enableSorting: false,
      cell: (row) => (
        <span dir="auto" className="line-clamp-2 max-w-lg font-medium whitespace-normal max-sm:text-start">
          {row.words === '' ? t('problemReports.noWords', 'Nothing was written') : row.words}
        </span>
      ),
    },
    {
      id: 'who',
      header: t('problemReports.column.who', 'Who'),
      enableSorting: false,
      phone: 'second',
      cell: (row) => {
        const who = reporter(row.reporter);
        return (
          <span className="grid">
            <bdi className="break-words">{who.name}</bdi>
            {who.kind !== null && <span className="text-sm text-muted-foreground max-sm:hidden">{who.kind}</span>}
          </span>
        );
      },
    },
    { id: 'where', header: t('problemReports.column.where', 'Where'), enableSorting: false, phoneHide: () => true, cell: (row) => pageName(row.page) },
    {
      id: 'when',
      header: t('problemReports.column.when', 'When'),
      enableSorting: false,
      phone: 'second-end',
      cell: (row) => <span className="whitespace-nowrap text-muted-foreground">{when(row.sent_at, true) ?? '—'}</span>,
    },
    { id: 'status', header: t('problemReports.column.status', 'Status'), enableSorting: false, phone: 'top-end', cell: (row) => <StatusBadge status={row.status} /> },
  ];

  const counts = list.data?.counts;
  return (
    <div className="space-y-4" data-testid="problem-reports">
      <AdminHeader title={t('problemReports.title', 'Problem reports')} description={t('problemReports.description', 'What people told you is not working, newest first.')} />
      <TabsCard value={status} onValueChange={(next) => show({ status: next === 'closed' ? 'closed' : 'open', page: 1 })}>
        <TabsCardList aria-label={t('problemReports.title', 'Problem reports')}>
          <TabsTrigger value="open">
            {t('problemReports.tab.open', 'Open')}
            {counts && <span className="ms-2 font-mono text-xs">{counts.open}</span>}
          </TabsTrigger>
          <TabsTrigger value="closed">
            {t('problemReports.tab.closed', 'Closed')}
            {counts && <span className="ms-2 font-mono text-xs">{counts.closed}</span>}
          </TabsTrigger>
        </TabsCardList>
        <TabsContent value={status}>
          {list.error !== null ? (
            <LoadProblem forbidden={list.forbidden} message={t('problemReports.error.load', 'The reports could not be loaded.')} onRetry={list.refetch} area={area} />
          ) : list.data !== null && rows.length === 0 && page === 1 ? (
            <EmptyFirstTime
              icon="check"
              title={status === 'open' ? t('problemReports.empty.open', 'Nothing is waiting') : t('problemReports.empty.closed', 'No closed reports')}
              description={
                status === 'open'
                  ? t('problemReports.empty.openHint', 'When somebody reports a problem, it shows here and in your Inbox.')
                  : t('problemReports.empty.closedHint', 'A report you close stays here for 90 days, then it is deleted by itself.')
              }
            />
          ) : (
            <DataTable
              columns={columns}
              data={rows}
              isLoading={list.loading && list.data === null}
              getRowId={(row) => String(row.number)}
              onRowClick={(row) => router.push(`/admin/problem-reports/${row.number}`)}
              pagination={
                list.data === null || list.data.total <= PER_PAGE
                  ? undefined
                  : {
                      pageIndex: page - 1,
                      pageSize: PER_PAGE,
                      pageCount: Math.max(1, Math.ceil(list.data.total / PER_PAGE)),
                      total: list.data.total,
                      onPaginationChange: (index) => show({ status, page: index + 1 }),
                    }
              }
            />
          )}
        </TabsContent>
      </TabsCard>
    </div>
  );
}
