'use client';

/**
 * /sales/loyalty (WHIT-1522, design section 45 §11, MK.29): the Loyalty tab of
 * Operations › Sales. Who collects stamps or points, the latest first, with
 * what they have. The main button finds the customer at the counter; a row
 * opens the same page. Section 21's list page until the brand team's card
 * arrives.
 */

import Link from 'next/link';
import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { FindCustomerDialog } from '@/components/loyalty/find-customer-dialog';
import { LoyaltyNav } from '@/components/loyalty/staff-bits';
import { useCount } from '@/components/loyalty/words';
import { NoAccess } from '@/components/no-access';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { SearchField } from '@whity/ui/search-field';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { LOYALTY_MANAGE, LOYALTY_READ, LOYALTY_WRITE, loyaltyApi, type LoyaltyMember } from '@/lib/loyalty/api';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

const ALL = '__all';
const PAGE = 50;

export default function LoyaltyPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const dates = useDateDisplay();
  const name = useLocalName();
  const count = useCount();
  const { has, loading: accessLoading } = useCapabilities();
  const [q, setQ] = useState('');
  const [programId, setProgramId] = useState<number | null>(null);
  const [page, setPage] = useState(0);
  const [finding, setFinding] = useState(false);
  const programs = useFetch(() => loyaltyApi.programs(), []);
  const members = useFetch(() => loyaltyApi.members({ q, programId, limit: PAGE, offset: page * PAGE }), [q, programId, page]);

  if (!accessLoading && !has(LOYALTY_READ)) {
    return <NoAccess area={t('loyalty.area', 'loyalty')} permission={LOYALTY_READ} />;
  }

  const list = programs.data ?? [];
  const total = members.data?.meta.total ?? 0;
  const filtered = q !== '' || programId !== null;
  const program = (id: number) => list.find((p) => p.id === id);
  const live = list.some((p) => p.status === 'live');

  const columns: DataTableColumn<LoyaltyMember>[] = [
    {
      id: 'customer',
      header: t('loyalty.column.customer', 'Customer'),
      cell: (row) => (
        <span className="block">
          <UserText className="block font-medium">{row.contact.name}</UserText>
          {row.contact.mobile !== '' && (
            <bdi dir="ltr" className="text-sm text-muted-foreground">
              {row.contact.mobile}
            </bdi>
          )}
        </span>
      ),
    },
    { id: 'program', phone: 'second', header: t('loyalty.column.program', 'Programme'), cell: (row) => <UserText>{name(program(row.program_id)?.names, program(row.program_id)?.name)}</UserText> },
    { id: 'balance', phone: 'top-end', header: t('loyalty.column.balance', 'Has now'), cell: (row) => <span className="font-medium">{count(row.kind, row.balance)}</span> },
    {
      id: 'tier', phone: 'second-end', phoneHide: (row) => !row.tier,
      header: t('loyalty.column.tier', 'Level'),
      cell: (row) => (row.tier ? <UserText>{name(row.tier.names)}</UserText> : <span className="text-muted-foreground">–</span>),
    },
    {
      id: 'code',
      header: t('loyalty.column.code', 'Code'),
      cell: (row) => (
        <bdi dir="ltr" className="font-mono">
          {row.code}
        </bdi>
      ),
    },
    { id: 'last', phoneHide: (row) => !row.last_entry_at, header: t('loyalty.column.last', 'Last time'), cell: (row) => <span>{(row.last_entry_at && dates.date(row.last_entry_at)) || '–'}</span> },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('sales.title', 'Sales')}
        description={t('loyalty.description', 'Stamps and points your customers collect, and the rewards you give them.')}
        action={
          has(LOYALTY_WRITE) && (programs.data === null || live) ? (
            <Button onClick={() => setFinding(true)} data-testid="loyalty-serve">
              <Icon name="search" />
              {t('loyalty.serve', 'Find a customer')}
            </Button>
          ) : undefined
        }
      />

      <SalesTabs current="loyalty" />
      <LoyaltyNav current="customers" />

      {programs.data !== null && list.length === 0 ? (
        <div className="rounded-lg border border-border px-6 py-12 text-center" data-testid="loyalty-none">
          <h2 className="text-lg font-semibold">{t('loyalty.none', 'No loyalty programme yet')}</h2>
          <p className="mx-auto mt-2 max-w-prose text-muted-foreground">
            {t('loyalty.noneHint', 'A programme is what your customers collect, such as a stamp for each coffee, with the tenth one free.')}
          </p>
          {has(LOYALTY_MANAGE) && (
            <Button asChild className="mt-5">
              <Link href="/sales/loyalty/programs/new">
                <Icon name="plus" />
                {t('loyalty.program.new', 'New programme')}
              </Link>
            </Button>
          )}
        </div>
      ) : (
        <>
          <div className="flex flex-wrap items-end gap-3">
            <div className="w-full sm:w-72">
              <SearchField
                value={q}
                onValueChange={(words) => {
                  setQ(words);
                  setPage(0);
                }}
                label={t('loyalty.find.label', 'Code, name or mobile')}
                placeholder={t('loyalty.find.label', 'Code, name or mobile')}
                clearLabel={t('tenants.searchClear', 'Clear search')}
              />
            </div>
            {list.length > 1 && (
              <div className="flex w-full flex-col gap-1 sm:w-56">
                <label htmlFor="loyalty-program-filter" className="text-xs font-semibold text-foreground">
                  {t('loyalty.column.program', 'Programme')}
                </label>
                <Select
                  value={programId === null ? ALL : String(programId)}
                  onValueChange={(v) => {
                    setProgramId(v === ALL ? null : Number(v));
                    setPage(0);
                  }}
                >
                  <SelectTrigger id="loyalty-program-filter" className="w-full">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value={ALL}>{t('loyalty.filter.all', 'Every programme')}</SelectItem>
                    {list.map((p) => (
                      <SelectItem key={p.id} value={String(p.id)}>
                        {name(p.names, p.name)}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            )}
          </div>

          {members.error || programs.error ? (
            <LoadProblem
              forbidden={members.forbidden || programs.forbidden}
              message={t('loyalty.error.list', 'The customers could not be loaded.')}
              onRetry={() => {
                void members.refetch();
                void programs.refetch();
              }}
              area={t('loyalty.area', 'loyalty')}
            />
          ) : (
            <>
              <DataTable
                columns={columns}
                data={members.data?.data ?? []}
                isLoading={members.loading && members.data === null}
                getRowId={(row) => String(row.id)}
                onRowClick={(row) => router.push(`/sales/loyalty/customers/${row.contact.id}`)}
                emptyState={{
                  title: filtered ? t('loyalty.emptyFiltered', 'Nobody like that') : t('loyalty.empty', 'Nobody collects yet'),
                  description: filtered
                    ? t('loyalty.emptyFilteredHint', 'Someone who hasn’t collected before isn’t here. Use Find a customer.')
                    : t('loyalty.emptyHint', 'Find a customer and give them their first stamp or points. That joins them.'),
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
        </>
      )}

      {finding && <FindCustomerDialog onOpenChange={setFinding} onFound={(id) => router.push(`/sales/loyalty/customers/${id}`)} />}
    </div>
  );
}
