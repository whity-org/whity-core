'use client';

/**
 * /money/takings (WHIT-1518, design section 45 §7): what customers pay through
 * a gateway, or in cash when they get what they ordered. Newest first, each
 * with who, what for, how and where it is now. Needs you shows the ones a
 * person has to decide about. Payments recorded by hand are the Payments tab.
 */

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { MoneyTabs } from '@/components/money/money-tabs';
import { TakePaymentDialog } from '@/components/money/taking-dialogs';
import { TakingStatus, useTakingWords } from '@/components/money/taking-words';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useWorkspaceCurrency } from '@/lib/branding-context';
import { PAYMENTS_READ, PAYMENTS_WRITE } from '@/lib/accounting/api';
import { PAYMENTS_SETTINGS, takingsApi, type Taking, type TakingState } from '@/lib/payments/api';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

type Show = 'all' | 'problem' | TakingState;

export default function TakingsPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const dates = useDateDisplay();
  const currency = useWorkspaceCurrency();
  const words = useTakingWords();
  const { has, loading: accessLoading } = useCapabilities();
  const [show, setShow] = useState<Show>('all');
  const [q, setQ] = useState('');
  const [page, setPage] = useState({ index: 0, size: 25 });
  const [asking, setAsking] = useState(false);
  const allowed = !accessLoading && has(PAYMENTS_READ);
  const query = q.trim().length >= 2 ? q.trim() : '';
  const takings = useFetch(
    () =>
      allowed
        ? takingsApi.list({
            ...(show === 'problem' ? { problem: true } : show !== 'all' ? { state: show } : {}),
            ...(query !== '' ? { q: query } : {}),
            limit: page.size,
            offset: page.index * page.size,
          })
        : Promise.resolve(null),
    [allowed, show, query, page]
  );

  if (!accessLoading && !has(PAYMENTS_READ)) {
    return <NoAccess area={t('takings.area', 'takings')} permission={PAYMENTS_READ} />;
  }

  const columns: DataTableColumn<Taking>[] = [
    {
      id: 'who',
      header: t('money.column.who', 'Who'),
      cell: (row) =>
        row.customer !== '' ? <UserText>{row.customer}</UserText> : <span className="text-muted-foreground">{t('takings.noCustomer', 'No one in particular')}</span>,
    },
    { id: 'about', phone: 'second', header: t('takings.column.about', 'What for'), cell: (row) => <UserText>{words.about(row)}</UserText> },
    { id: 'date', header: t('money.column.date', 'Date'), cell: (row) => dates.date(row.created_at) ?? '' },
    { id: 'how', header: t('money.column.how', 'How'), cell: (row) => words.gateway(row.gateway_label) },
    {
      id: 'amount',
      phone: 'second-end',
      header: t('money.column.amount', 'Amount'),
      cell: (row) => <Money minor={row.captured_minor > 0 ? row.captured_minor : row.amount_minor} currency={row.currency} />,
    },
    { id: 'state', phone: 'top-end', header: t('takings.column.state', 'Now'), cell: (row) => <TakingStatus taking={row} /> },
  ];
  const filters: { id: Show; label: string }[] = [
    { id: 'all', label: t('takings.filter.all', 'All takings') },
    { id: 'problem', label: t('takings.needsYou', 'Needs you') },
    { id: 'requires_action', label: t('takings.state.waiting', 'Waiting for the customer') },
    { id: 'authorised', label: t('takings.filter.toTake', 'Reserved, or cash to collect') },
    { id: 'captured', label: t('takings.state.paid', 'Paid') },
    { id: 'partly_refunded', label: t('takings.state.partlyRefunded', 'Partly refunded') },
    { id: 'refunded', label: t('takings.state.refunded', 'Refunded') },
    { id: 'failed', label: t('takings.state.failed', 'Not paid') },
  ];
  const total = takings.data?.meta.total ?? 0;
  const first = () => setPage((p) => ({ ...p, index: 0 }));

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('money.title', 'Money')}
        description={t('takings.description', 'What customers pay you online, or in cash when they get what they ordered.')}
        action={
          has(PAYMENTS_WRITE) ? (
            <Button onClick={() => setAsking(true)} data-testid="taking-new">
              <Icon name="plus" />
              {t('takings.take', 'Take a payment')}
            </Button>
          ) : undefined
        }
      />

      <MoneyTabs current="takings" />

      <div className="flex flex-wrap items-end gap-3">
        <div className="w-full space-y-1.5 sm:w-60">
          <label htmlFor="takings-filter" className="text-sm font-medium">
            {t('money.filter.show', 'Show')}
          </label>
          <Select
            value={show}
            onValueChange={(v) => {
              setShow(v as Show);
              first();
            }}
          >
            <SelectTrigger id="takings-filter" className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {filters.map((f) => (
                <SelectItem key={f.id} value={f.id}>
                  {f.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
        <div className="w-full sm:w-72">
          <Input
            id="takings-search"
            dir="auto"
            label={t('money.filter.find', 'Find')}
            placeholder={t('takings.find', 'Name, what for or reference')}
            value={q}
            onChange={(e) => {
              setQ(e.target.value);
              first();
            }}
          />
        </div>
      </div>

      {takings.error ? (
        <LoadProblem
          forbidden={takings.forbidden}
          message={t('takings.loadFailed', 'The takings could not be loaded.')}
          onRetry={takings.refetch}
          area={t('takings.area', 'takings')}
        />
      ) : (
        <DataTable
          columns={columns}
          data={takings.data?.data ?? []}
          isLoading={takings.loading && takings.data === null}
          getRowId={(row) => String(row.id)}
          onRowClick={(row) => router.push(`/money/takings/${row.id}`)}
          pagination={{
            pageIndex: page.index,
            pageSize: page.size,
            pageCount: Math.max(1, Math.ceil(total / page.size)),
            total,
            onPaginationChange: (index, size) => setPage({ index, size }),
          }}
          emptyState={{
            title: show === 'all' && query === '' ? t('takings.empty', 'No takings yet') : t('takings.emptyFiltered', 'No takings like that'),
            description: t('takings.emptyHint', 'Booking deposits come here by themselves. You can also take a payment and send the customer its link.'),
          }}
        />
      )}

      {asking && (
        <TakePaymentDialog
          currency={currency}
          canSet={has(PAYMENTS_SETTINGS)}
          onOpenChange={setAsking}
          onMade={(made) => {
            setAsking(false);
            router.push(`/money/takings/${made.id}`);
          }}
        />
      )}
    </div>
  );
}
