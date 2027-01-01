'use client';

/**
 * Reports that workspaces passed on, for the people who run the installation
 * (WHIT-2180). Read only, and without who reported them or the answers: the
 * server never sends those here. The handler asks for `settings:manage` in the
 * system workspace; these pages refuse everybody else before asking.
 */

import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { Card } from '@whity/ui/card';
import { EmptyFirstTime } from '@whity/ui/page-states';
import { Skeleton } from '@whity/ui/skeleton';
import { useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { SETTINGS_MANAGE, SYSTEM_TENANT_ID } from '@/app/(protected)/admin/settings/settings-shared';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { useAuth } from '@/lib/auth-context';
import { throwUnlessOk } from '@/lib/forbidden';
import { usePageName } from '@/lib/problem-reports/names';
import { useWhen } from '@/lib/problem-reports/use-when';
import { PassedOnBy } from './passing-on';
import { ReportFactsList, ReportSteps } from './report-facts';
import { BackLink, ReportCard, ReportPicture, ReportTitle, ReportWords } from './report-parts';

type PassedOn = components['schemas']['PassedOnProblemReportWithId'];

const PER_PAGE = 25;

function usePlatformAdministrator(): { allowed: boolean; loading: boolean } {
  const { user, isLoading } = useAuth();
  const { has, loading } = useCapabilities();
  return { allowed: user?.tenant_id === SYSTEM_TENANT_ID && has(SETTINGS_MANAGE), loading: isLoading || loading };
}

export function PassedOnList() {
  const t = useTranslation('admin');
  const router = useRouter();
  const pathname = usePathname() ?? '/admin/passed-on-problem-reports';
  const page = Math.max(1, Number(useSearchParams()?.get('page') ?? 1) || 1);
  const { allowed, loading } = usePlatformAdministrator();
  const when = useWhen();
  const area = t('passedOnReports.area', 'the reports that were passed on');
  const list = useFetch(async () => {
    if (!allowed) return null;
    const { data, response } = await api.GET('/api/v1/passed-on-problem-reports', { params: { query: { page, per_page: PER_PAGE } } });
    throwUnlessOk(response, 'failed');
    return data ?? null;
  }, [allowed, page]);
  const rows = list.data?.data ?? [];
  const pageName = usePageName(rows.map((row) => row.page));

  if (!loading && !allowed) return <NoAccess area={area} permission={SETTINGS_MANAGE} />;

  const columns: DataTableColumn<PassedOn>[] = [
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
    { id: 'workspace', header: t('problemReports.from.workspace', 'Workspace'), enableSorting: false, phone: 'second', cell: (row) => <bdi>{row.passed_on.workspace}</bdi> },
    { id: 'where', header: t('problemReports.column.where', 'Where'), enableSorting: false, phoneHide: () => true, cell: (row) => pageName(row.page) },
    {
      id: 'when',
      header: t('problemReports.from.at', 'Passed on'),
      enableSorting: false,
      phone: 'second-end',
      cell: (row) => <span className="whitespace-nowrap text-muted-foreground">{when(row.passed_on.at, true) ?? '—'}</span>,
    },
  ];

  return (
    <div className="space-y-4" data-testid="passed-on-reports">
      <AdminHeader
        title={t('passedOnReports.title', 'Passed-on reports')}
        description={t('passedOnReports.description', 'Problems that workspaces here asked you to look at, newest first. You don’t see who reported them.')}
      />
      {list.error !== null ? (
        <LoadProblem forbidden={list.forbidden} message={t('problemReports.error.load', 'The reports could not be loaded.')} onRetry={list.refetch} area={area} />
      ) : list.data !== null && rows.length === 0 && page === 1 ? (
        <EmptyFirstTime
          icon="check"
          title={t('passedOnReports.empty', 'Nothing was passed on')}
          description={t('passedOnReports.emptyHint', 'When an administrator of a workspace passes a problem report on to you, it shows here and in your Inbox.')}
        />
      ) : (
        <Card className="p-0">
          <DataTable
            columns={columns}
            data={rows}
            isLoading={list.loading && list.data === null}
            getRowId={(row) => String(row.id)}
            onRowClick={(row) => router.push(`/admin/passed-on-problem-reports/${row.id}`)}
            pagination={
              list.data === null || list.data.total <= PER_PAGE
                ? undefined
                : {
                    pageIndex: page - 1,
                    pageSize: PER_PAGE,
                    pageCount: Math.max(1, Math.ceil(list.data.total / PER_PAGE)),
                    total: list.data.total,
                    onPaginationChange: (index) => router.replace(index === 0 ? pathname : `${pathname}?page=${index + 1}`, { scroll: false }),
                  }
            }
          />
        </Card>
      )}
    </div>
  );
}

export function PassedOnRecord({ id }: { id: number }) {
  const t = useTranslation('admin');
  const { allowed, loading } = usePlatformAdministrator();
  const area = t('passedOnReports.area', 'the reports that were passed on');
  const found = useFetch(async () => {
    if (!allowed) return null;
    const { data, response } = await api.GET('/api/v1/passed-on-problem-reports/{id}', { params: { path: { id } } });
    if (response.status === 404) return 'gone' as const;
    throwUnlessOk(response, 'failed');
    return data?.data ?? null;
  }, [allowed, id]);
  const report = found.data;

  if (!loading && !allowed) return <NoAccess area={area} permission={SETTINGS_MANAGE} />;

  return (
    <div className="grid gap-5" data-testid="passed-on-report">
      <div>
        <BackLink href="/admin/passed-on-problem-reports">{t('problemReports.back', 'All reports')}</BackLink>
      </div>
      {found.error !== null ? (
        <LoadProblem forbidden={found.forbidden} message={t('problemReports.error.loadOne', 'The report could not be loaded.')} onRetry={found.refetch} area={area} />
      ) : report === 'gone' ? (
        <EmptyFirstTime
          icon="flag"
          title={t('problemReports.gone', 'This report is no longer here')}
          description={t('problemReports.goneHint', 'The person who sent it deleted it, or it was deleted by itself after it was closed.')}
        />
      ) : report === null ? (
        <Skeleton className="h-72 w-full" aria-busy="true" />
      ) : (
        <>
          <ReportTitle title={t('problemReports.one', 'Report')} number={report.number} />
          <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <div className="grid gap-5">
              <ReportCard>
                <ReportWords words={report.words} />
              </ReportCard>
              <ReportCard title={t('problemReports.steps', 'Last steps')}>
                <ReportSteps steps={report.steps} />
              </ReportCard>
            </div>
            <div className="grid gap-5">
              <ReportCard>
                <PassedOnBy report={report} />
              </ReportCard>
              {report.picture && (
                <ReportCard title={t('problemReports.picture', 'Picture')}>
                  <ReportPicture src={`/api/v1/passed-on-problem-reports/${report.id}/picture`} />
                </ReportCard>
              )}
              <ReportCard title={t('problemReports.device', 'Page and device')}>
                <ReportFactsList facts={report} />
              </ReportCard>
            </div>
          </div>
        </>
      )}
    </div>
  );
}
