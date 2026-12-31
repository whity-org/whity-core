'use client';

/**
 * /sales/leads (design section 42 §5, CR.3-CR.5; owner, 1 Dec 2026, Q1): the
 * Leads tab of Operations › Sales. People who showed interest and are not
 * customers yet: open leads (New, Contacted) by default, with search, status,
 * and Mine as filters, and the main button New lead. Section 21's list page
 * until the brand team's card arrives.
 */

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { DealOwner, LeadStatusBadge, useLeadStatusLabel, useSourceLabel } from '@/components/crm/deal-bits';
import { LeadFormDialog } from '@/components/crm/lead-dialogs';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { SearchField } from '@whity/ui/search-field';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { LEAD_STATUSES, LEADS_READ, LEADS_WRITE, crmApi, type CrmLead, type LeadStatus } from '@/lib/crm/api';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useTranslation } from '@whity/features/i18n';

const OPEN = '__open';
const PAGE = 50;

export default function LeadsPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const statusLabel = useLeadStatusLabel();
  const sourceLabel = useSourceLabel();
  const { has, loading: accessLoading } = useCapabilities();
  const [status, setStatus] = useState<LeadStatus | null>(null);
  const [mine, setMine] = useState(false);
  const [q, setQ] = useState('');
  const [page, setPage] = useState(0);
  const [adding, setAdding] = useState(false);
  const leads = useFetch(() => crmApi.leads({ status, owner: mine ? 'me' : null, q, limit: PAGE, offset: page * PAGE }), [status, mine, q, page]);

  if (!accessLoading && !has(LEADS_READ)) {
    return <NoAccess area={t('leads.area', 'leads')} permission={LEADS_READ} />;
  }

  const total = leads.data?.total ?? 0;
  const filtered = q !== '' || status !== null || mine;

  const columns: DataTableColumn<CrmLead>[] = [
    {
      id: 'name',
      header: t('leads.column.lead', 'Lead'),
      cell: (row) => (
        <span className="block">
          <UserText className="block font-medium">{row.name}</UserText>
          {row.company_name !== '' && <UserText className="block text-sm text-muted-foreground">{row.company_name}</UserText>}
        </span>
      ),
    },
    {
      id: 'interest',
      phone: 'second',
      header: t('leads.column.interest', 'Interested in'),
      cell: (row) =>
        row.interest !== '' ? <UserText className="line-clamp-2">{row.interest}</UserText> : <span className="text-muted-foreground">{t('leads.noInterest', 'Not said')}</span>,
    },
    {
      id: 'reach',
      phoneHide: (row) => row.email === '' && row.mobile === '',
      header: t('leads.column.reach', 'Email or mobile'),
      cell: (row) =>
        row.email !== '' || row.mobile !== '' ? (
          <bdi dir="ltr" className="text-sm">
            {row.email !== '' ? row.email : row.mobile}
          </bdi>
        ) : (
          <span className="text-muted-foreground">–</span>
        ),
    },
    {
      id: 'value',
      phone: 'second-end',
      phoneHide: (row) => row.estimated_value_minor <= 0,
      header: t('leads.column.value', 'Might be worth'),
      cell: (row) => (row.estimated_value_minor > 0 ? <Money minor={row.estimated_value_minor} currency={row.currency} /> : <span className="text-muted-foreground">–</span>),
    },
    { id: 'source', header: t('leads.column.source', 'From'), cell: (row) => <span>{sourceLabel(row.source)}</span> },
    { id: 'status', phone: 'top-end', header: t('leads.column.status', 'Status'), cell: (row) => <LeadStatusBadge status={row.status as LeadStatus} /> },
    { id: 'owner', header: t('deals.column.owner', 'Owner'), cell: (row) => <DealOwner name={row.owner_name} personId={row.owner_profile_id} /> },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('sales.title', 'Sales')}
        description={t('leads.description', 'People who showed interest and are not customers yet. Convert them when they are ready.')}
        action={
          has(LEADS_WRITE) ? (
            <Button onClick={() => setAdding(true)} data-testid="lead-new">
              <Icon name="plus" />
              {t('leads.new', 'New lead')}
            </Button>
          ) : undefined
        }
      />

      <SalesTabs current="leads" />

      <div className="flex flex-wrap items-end gap-3">
        <div className="w-full sm:w-72">
          <SearchField
            value={q}
            onValueChange={(words) => {
              setQ(words);
              setPage(0);
            }}
            label={t('leads.filter.searchHint', 'Name, company, email or mobile')}
            placeholder={t('leads.filter.searchHint', 'Name, company, email or mobile')}
            clearLabel={t('tenants.searchClear', 'Clear search')}
          />
        </div>
        <div className="w-full flex flex-col gap-1 sm:w-48">
          <label htmlFor="lead-status-filter" className="text-xs font-semibold text-foreground">
            {t('deals.filter.status', 'Show')}
          </label>
          <Select
            value={status ?? OPEN}
            onValueChange={(v) => {
              setStatus(v === OPEN ? null : (v as LeadStatus));
              setPage(0);
            }}
          >
            <SelectTrigger id="lead-status-filter" data-testid="lead-status-filter" className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value={OPEN}>{t('leads.filter.open', 'Open leads')}</SelectItem>
              {LEAD_STATUSES.map((s) => (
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
          data-testid="lead-mine"
        >
          <Icon name={mine ? 'check' : 'user'} />
          {t('leads.filter.mine', 'Mine')}
        </Button>
      </div>

      {leads.error ? (
        <LoadProblem forbidden={leads.forbidden} message={t('leads.error.list', 'The leads could not be loaded.')} onRetry={leads.refetch} area={t('leads.area', 'leads')} />
      ) : (
        <>
          <DataTable
            columns={columns}
            data={leads.data?.data ?? []}
            isLoading={leads.loading && leads.data === null}
            getRowId={(row) => String(row.id)}
            onRowClick={(row) => router.push(`/sales/leads/${row.id}`)}
            emptyState={{
              title: filtered ? t('leads.emptyFiltered', 'No leads like that') : t('leads.empty', 'No open leads'),
              description: t('leads.emptyHint', 'Add someone who asked about what you sell. Forms and plugins can add them too.'),
            }}
          />
          {total > PAGE && (
            <div className="flex items-center justify-between gap-3 text-sm">
              <span className="text-muted-foreground">
                {t('deals.pageOf', '{from}–{to} of {total}', { from: page * PAGE + 1, to: Math.min(total, (page + 1) * PAGE), total })}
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
        <LeadFormDialog
          onOpenChange={setAdding}
          onSaved={(lead) => {
            setAdding(false);
            router.push(`/sales/leads/${lead.id}`);
          }}
        />
      )}
    </div>
  );
}
