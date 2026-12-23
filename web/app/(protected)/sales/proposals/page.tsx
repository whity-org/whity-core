'use client';

/**
 * /sales/proposals (WHIT-1481, design section 44 §5): the Proposals tab of
 * Operations › Sales, between Leads and Quotes. Newest first: what each is
 * for, its customer, how long it can be accepted, its total with tax and its
 * state; a row opens it. Questions sent to customers and not answered yet are
 * above it. Section 21's list page until the brand team's card.
 */

import { useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { ProposalStatusBadge, useProposalStatusLabel } from '@/components/proposals/proposal-bits';
import { SentQuestions } from '@/components/proposals/sent-questions';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { PROPOSALS_READ } from '@/lib/proposals/api';
import { PROPOSALS_WRITE, PROPOSAL_STATUSES, proposalDocumentsApi, type ProposalStatus, type ProposalSummary } from '@/lib/proposals/documents';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

const ALL = '__all';
const PAGE = 50;

export default function ProposalsPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const dates = useDateDisplay();
  const statusLabel = useProposalStatusLabel();
  const { has, loading: accessLoading } = useCapabilities();
  const [status, setStatus] = useState<ProposalStatus | null>(null);
  const [limit, setLimit] = useState(PAGE);
  const proposals = useFetch(() => proposalDocumentsApi.list({ status, limit }), [status, limit]);

  if (!accessLoading && !has(PROPOSALS_READ)) {
    return <NoAccess area={t('proposals.pageArea', 'proposals')} permission={PROPOSALS_READ} />;
  }

  const columns: DataTableColumn<ProposalSummary>[] = [
    {
      id: 'title',
      header: t('proposals.column.title', 'Proposal'),
      cell: (row) => (
        <span className="block min-w-0">
          <UserText className="block font-medium">{row.title}</UserText>
          {row.number && (
            <bdi dir="ltr" className="font-mono text-sm text-muted-foreground">
              {row.number}
            </bdi>
          )}
        </span>
      ),
    },
    { id: 'customer', phone: 'second', header: t('sales.column.customer', 'Customer'), cell: (row) => <UserText>{row.company_name ?? row.contact_name}</UserText> },
    { id: 'valid', phoneHide: (row) => !row.valid_until, header: t('sales.column.validUntil', 'Valid until'), cell: (row) => dates.date(row.valid_until) ?? '' },
    { id: 'total', phone: 'second-end', header: t('proposals.total.total', 'Total with tax'), cell: (row) => <Money minor={row.total_minor} currency={row.currency} /> },
    {
      id: 'state',
      phone: 'top-end',
      header: t('proposals.column.state', 'State'),
      cell: (row) => (
        <span className="flex flex-wrap items-center gap-2">
          <ProposalStatusBadge status={row.status} />
          {row.phase_count > 1 && row.accepted_count > 0 && row.accepted_count < row.phase_count && (
            <span className="text-sm text-muted-foreground">
              {t('proposals.phasesAccepted', 'Phases accepted: {accepted} of {all}', { accepted: row.accepted_count, all: row.phase_count })}
            </span>
          )}
        </span>
      ),
    },
  ];
  const rows = proposals.data?.data ?? [];

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('sales.title', 'Sales')}
        description={t('proposals.description', 'Pick options from your catalog, and send your customer a proposal with its scope and its price.')}
        action={
          <div className="flex flex-wrap items-center gap-2">
            <Button variant="outline" asChild data-testid="proposal-calibration">
              <Link href="/sales/proposals/calibration">{t('proposals.calibration.title', 'Calibration')}</Link>
            </Button>
            {has(PROPOSALS_WRITE) && (
              <Button asChild data-testid="proposal-new">
                <Link href="/sales/proposals/new">
                  <Icon name="plus" />
                  {t('proposals.new', 'New proposal')}
                </Link>
              </Button>
            )}
          </div>
        }
      />

      <SalesTabs current="proposals" />

      <SentQuestions canWrite={has(PROPOSALS_WRITE)} />

      <div className="w-60 flex flex-col gap-1">
        <label htmlFor="proposal-status-filter" className="text-xs font-semibold text-foreground">
          {t('sales.filter.status', 'Show')}
        </label>
        <Select
          value={status ?? ALL}
          onValueChange={(v) => {
            setStatus(v === ALL ? null : (v as ProposalStatus));
            setLimit(PAGE);
          }}
        >
          <SelectTrigger id="proposal-status-filter" className="w-full">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value={ALL}>{t('proposals.filter.all', 'All proposals')}</SelectItem>
            {PROPOSAL_STATUSES.map((s) => (
              <SelectItem key={s} value={s}>
                {statusLabel(s)}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </div>

      {proposals.error ? (
        <LoadProblem
          forbidden={proposals.forbidden}
          message={t('proposals.error.list', 'The proposals could not be loaded.')}
          onRetry={proposals.refetch}
          area={t('proposals.pageArea', 'proposals')}
        />
      ) : (
        <>
          <DataTable
            columns={columns}
            data={rows}
            isLoading={proposals.loading && proposals.data === null}
            getRowId={(row) => String(row.id)}
            onRowClick={(row) => router.push(`/sales/proposals/${row.id}`)}
            emptyState={{
              title: status === null ? t('proposals.empty', 'No proposals yet') : t('proposals.emptyFiltered', 'No proposals like that'),
              description: t('proposals.emptyHint', 'Start one for a customer: pick what they need and the price works itself out.'),
            }}
          />
          {rows.length < (proposals.data?.total ?? 0) && limit < 200 && (
            <Button variant="outline" loading={proposals.loading} onClick={() => setLimit(limit + PAGE)}>
              {t('proposals.showMore', 'Show more')}
            </Button>
          )}
        </>
      )}
    </div>
  );
}
