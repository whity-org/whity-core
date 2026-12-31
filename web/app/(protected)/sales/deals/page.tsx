'use client';

/**
 * /sales/deals (design section 42 §7.3, CR.20): the Deals tab of Operations ›
 * Sales. A table of deals with the pipeline, status and owner as filters,
 * search over title, number and customer, and the main button New deal. Each
 * row shows the stage, the value in its own currency (CU.1-CU.4), the chance,
 * the expected close (red when past), the owner and how long it has been
 * quiet. The board (Pipeline tab) arrives with P2. The brand team's card is an
 * ask; this follows section 21's list page meanwhile.
 */

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { DealFormDialog } from '@/components/crm/deal-dialogs';
import { DealOwner, DealStatusBadge, Percent, useDealStatusLabel, useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { SearchField } from '@whity/ui/search-field';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { DEAL_STATUSES, DEALS_READ, DEALS_WRITE, crmApi, type CrmDeal, type DealStatus } from '@/lib/crm/api';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

const ALL = '__all';
const PAGE = 50;

export default function DealsPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const dates = useDateDisplay();
  const name = useLocalName();
  const statusLabel = useDealStatusLabel();
  const { has, loading: accessLoading } = useCapabilities();
  const [pipelineId, setPipelineId] = useState<number | null>(null);
  const [status, setStatus] = useState<DealStatus | null>('open');
  const [mine, setMine] = useState(false);
  const [q, setQ] = useState('');
  const [page, setPage] = useState(0);
  const [adding, setAdding] = useState(false);
  const pipelines = useFetch(() => crmApi.pipelines(), []);
  const deals = useFetch(
    () => crmApi.deals({ pipelineId, status, owner: mine ? 'me' : null, q, limit: PAGE, offset: page * PAGE }),
    [pipelineId, status, mine, q, page]
  );

  if (!accessLoading && !has(DEALS_READ)) {
    return <NoAccess area={t('deals.area', 'deals')} permission={DEALS_READ} />;
  }

  const pipelineList = pipelines.data ?? [];
  const total = deals.data?.total ?? 0;

  const columns: DataTableColumn<CrmDeal>[] = [
    {
      id: 'title',
      header: t('deals.column.deal', 'Deal'),
      cell: (row) => (
        <span className="block">
          <UserText className="block font-medium">{row.title}</UserText>
          <bdi dir="ltr" className="font-mono text-sm text-muted-foreground">
            {row.number}
          </bdi>
        </span>
      ),
    },
    {
      id: 'customer',
      phone: 'second',
      header: t('deals.column.customer', 'Customer'),
      cell: (row) =>
        row.company_name || row.contact_name ? (
          <UserText>{row.company_name && row.contact_name && row.company_name !== row.contact_name ? `${row.company_name} · ${row.contact_name}` : (row.company_name ?? row.contact_name ?? '')}</UserText>
        ) : (
          <span className="text-muted-foreground">{t('deals.noCustomer', 'No customer yet')}</span>
        ),
    },
    {
      id: 'stage',
      phone: 'top-end',
      header: t('deals.column.stage', 'Stage'),
      cell: (row) => (row.status === 'open' ? <span>{name(row.stage_names, row.stage_name)}</span> : <DealStatusBadge status={row.status} />),
    },
    { id: 'value', phone: 'second-end', header: t('deals.column.value', 'Value'), cell: (row) => <Money minor={row.value_minor} currency={row.currency} /> },
    { id: 'chance', header: t('deals.column.chance', 'Chance'), cell: (row) => <Percent value={row.probability} /> },
    {
      id: 'close',
      phoneHide: (row) => !row.expected_close_on,
      header: t('deals.column.close', 'Expected close'),
      cell: (row) =>
        row.expected_close_on ? (
          <span className={row.is_overdue ? 'text-destructive' : undefined}>{dates.date(row.expected_close_on) ?? ''}</span>
        ) : (
          <span className="text-muted-foreground">{t('deals.noDate', 'Not set')}</span>
        ),
    },
    { id: 'owner', header: t('deals.column.owner', 'Owner'), cell: (row) => <DealOwner name={row.owner_name} personId={row.owner_profile_id} /> },
    {
      id: 'quiet',
      phoneHide: (row) => !row.is_stale,
      header: '',
      cell: (row) =>
        row.is_stale ? (
          <span className="text-sm text-warning-text" data-testid="deal-stale">
            {t('deals.quiet', 'Quiet for {days} days', { days: row.quiet_days ?? 0 })}
          </span>
        ) : null,
    },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('sales.title', 'Sales')}
        description={t('deals.description', 'Every chance to sell: what it is worth, where it stands and who looks after it.')}
        action={
          has(DEALS_WRITE) ? (
            <Button onClick={() => setAdding(true)} data-testid="deal-new" disabled={pipelineList.length === 0}>
              <Icon name="plus" />
              {t('deals.new', 'New deal')}
            </Button>
          ) : undefined
        }
      />

      <SalesTabs current="deals" />

      <div className="flex flex-wrap items-end gap-3">
        <div className="w-full sm:w-72">
          <SearchField
            value={q}
            onValueChange={(words) => {
              setQ(words);
              setPage(0);
            }}
            label={t('deals.filter.searchHint', 'Title, number or customer')}
            placeholder={t('deals.filter.searchHint', 'Title, number or customer')}
            clearLabel={t('tenants.searchClear', 'Clear search')}
          />
        </div>
        {pipelineList.length > 1 && (
          <div className="w-full flex flex-col gap-1 sm:w-56">
            <label htmlFor="deal-pipeline-filter" className="text-xs font-semibold text-foreground">
              {t('deals.filter.pipeline', 'Pipeline')}
            </label>
            <Select
              value={pipelineId !== null ? String(pipelineId) : ALL}
              onValueChange={(v) => {
                setPipelineId(v === ALL ? null : Number(v));
                setPage(0);
              }}
            >
              <SelectTrigger id="deal-pipeline-filter" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={ALL}>{t('deals.filter.allPipelines', 'All pipelines')}</SelectItem>
                {pipelineList.map((p) => (
                  <SelectItem key={p.id} value={String(p.id)}>
                    {name(p.names, p.name)}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        )}
        <div className="w-full flex flex-col gap-1 sm:w-44">
          <label htmlFor="deal-status-filter" className="text-xs font-semibold text-foreground">
            {t('deals.filter.status', 'Show')}
          </label>
          <Select
            value={status ?? ALL}
            onValueChange={(v) => {
              setStatus(v === ALL ? null : (v as DealStatus));
              setPage(0);
            }}
          >
            <SelectTrigger id="deal-status-filter" data-testid="deal-status-filter" className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value={ALL}>{t('deals.filter.all', 'All deals')}</SelectItem>
              {DEAL_STATUSES.map((s) => (
                <SelectItem key={s} value={s}>
                  {statusLabel(s)}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
        <Button
          variant="outline"
          aria-pressed={mine}
          className={mine ? 'border-primary text-primary' : undefined}
          onClick={() => {
            setMine((m) => !m);
            setPage(0);
          }}
          data-testid="deal-mine"
        >
          <Icon name={mine ? 'check' : 'user'} />
          {t('deals.filter.mine', 'Mine')}
        </Button>
      </div>

      {deals.error ? (
        <LoadProblem
          forbidden={deals.forbidden}
          message={t('deals.error.list', 'The deals could not be loaded.')}
          onRetry={deals.refetch}
          area={t('deals.area', 'deals')}
        />
      ) : (
        <>
          <DataTable
            columns={columns}
            data={deals.data?.data ?? []}
            isLoading={deals.loading && deals.data === null}
            getRowId={(row) => String(row.id)}
            onRowClick={(row) => router.push(`/sales/deals/${row.id}`)}
            emptyState={{
              title: q === '' && status === 'open' && !mine ? t('deals.empty', 'No open deals yet') : t('deals.emptyFiltered', 'No deals like that'),
              description: t('deals.emptyHint', 'Add a deal for each chance to sell, and move it along as it gets closer.'),
            }}
          />
          {total > PAGE && (
            <div className="flex items-center justify-between gap-3 text-sm">
              <span className="text-muted-foreground">
                {t('deals.pageOf', '{from}–{to} of {total}', {
                  from: page * PAGE + 1,
                  to: Math.min(total, (page + 1) * PAGE),
                  total,
                })}
              </span>
              <div className="flex gap-2">
                <Button variant="outline" size="sm" disabled={page === 0} onClick={() => setPage((p) => p - 1)}>
                  {t('action.previous', 'Previous')}
                </Button>
                <Button variant="outline" size="sm" disabled={(page + 1) * PAGE >= total} onClick={() => setPage((p) => p + 1)}>
                  {t('action.next', 'Next')}
                </Button>
              </div>
            </div>
          )}
        </>
      )}

      {adding && (
        <DealFormDialog
          pipelines={pipelineList}
          defaultPipelineId={pipelineId}
          onOpenChange={setAdding}
          onSaved={(deal) => {
            setAdding(false);
            router.push(`/sales/deals/${deal.id}`);
          }}
        />
      )}
    </div>
  );
}
