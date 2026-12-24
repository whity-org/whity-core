'use client';

/**
 * Platform › Vendors (design section 45 §4.4, MK.4): the workspaces that sell on
 * the platform, applied to it, or were invited. Section 21's list page until the
 * brand team's card arrives.
 */

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { FieldSelect } from '@/components/field-select';
import { LoadProblem } from '@/components/load-problem';
import { BasisPoints, Labelled, PaymentState, VendorStatusBadge, useLocalName, useVendorStatusLabel } from '@/components/platform/bits';
import { PlatformPage, usePlatform } from '@/components/platform/platform-frame';
import { InviteVendorDialog } from '@/components/platform/vendor-dialogs';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { SearchField } from '@whity/ui/search-field';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { PLATFORM_VENDORS, VENDOR_STATUSES, platformApi, type PlatformVendor, type VendorStatus } from '@/lib/platform/api';
import { useToast } from '@/lib/toast-context';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';

const ALL = '__all';
const PAGE = 50;

export default function VendorsPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const toast = useToast();
  const dates = useDateDisplay();
  const name = useLocalName();
  const statusLabel = useVendorStatusLabel();
  const { has } = useCapabilities();
  const { platform, refetch } = usePlatform();
  const [status, setStatus] = useState<VendorStatus | null>(null);
  const [q, setQ] = useState('');
  const [page, setPage] = useState(0);
  const [inviting, setInviting] = useState(false);
  const vendors = useFetch(() => platformApi.vendors({ status, q, limit: PAGE, offset: page * PAGE }), [status, q, page]);
  const total = vendors.data?.total ?? 0;
  const filtered = q !== '' || status !== null;
  const rows = vendors.data?.data ?? [];
  const nothing = <span className="text-muted-foreground">–</span>;

  const columns: DataTableColumn<PlatformVendor>[] = [
    {
      id: 'name',
      header: t('marketplace.column.vendor', 'Vendor'),
      cell: (row) => (
        <span className="block">
          <UserText className="block w-fit font-medium">{row.name}</UserText>
          <bdi dir="ltr" className="block w-fit text-sm text-muted-foreground">
            @{row.handle}
          </bdi>
        </span>
      ),
    },
    { id: 'status', phone: 'top-end', header: t('marketplace.column.status', 'Status'), cell: (row) => <VendorStatusBadge status={row.status} /> },
    {
      id: 'plan', phone: 'second', phoneHide: (row) => !row.plan,
      header: t('marketplace.column.plan', 'Plan'),
      cell: (row) => (row.plan ? <span dir="auto">{name(row.plan.name)}</span> : <span className="text-muted-foreground">{t('marketplace.terms.noPlan', 'No plan')}</span>),
    },
    { id: 'commission', header: t('marketplace.column.commission', 'Commission'), cell: (row) => <BasisPoints value={row.commission_bp} /> },
    ...(rows.some((row) => row.payment !== null)
      ? [
          {
            id: 'payment', phoneHide: (row: PlatformVendor) => !row.payment,
            header: t('marketplace.column.payment', 'Payment'),
            cell: (row: PlatformVendor) => (row.payment ? <PaymentState payment={row.payment} /> : nothing),
          },
        ]
      : []),
    { id: 'applied', phoneHide: (row) => !row.applied_at, header: t('marketplace.column.applied', 'Applied'), cell: (row) => (row.applied_at ? dates.date(row.applied_at) : nothing) },
  ];

  return (
    <PlatformPage
      tab="vendors"
      description={t('marketplace.vendors.description', 'The workspaces that sell on your platform. You see their place here, never their books, staff or customers.')}
      action={
        has(PLATFORM_VENDORS) ? (
          <Button onClick={() => setInviting(true)} data-testid="vendor-invite">
            <Icon name="plus" />
            {t('marketplace.invite.title', 'Invite a vendor')}
          </Button>
        ) : undefined
      }
    >
      <div className="flex flex-wrap items-end gap-3">
        <div className="w-full sm:w-72">
          <SearchField
            value={q}
            onValueChange={(words) => {
              setQ(words);
              setPage(0);
            }}
            label={t('marketplace.filter.searchHint', 'Name or @handle')}
            placeholder={t('marketplace.filter.searchHint', 'Name or @handle')}
            clearLabel={t('tenants.searchClear', 'Clear search')}
          />
        </div>
        <div className="w-full sm:w-60">
          <Labelled id="vendor-status-filter" label={t('marketplace.filter.status', 'Show')}>
            <FieldSelect
              id="vendor-status-filter"
              value={status ?? ALL}
              onChange={(v) => {
                setStatus(v === ALL ? null : (v as VendorStatus));
                setPage(0);
              }}
              options={[
                { value: ALL, label: t('marketplace.filter.all', 'All vendors') },
                ...VENDOR_STATUSES.map((s) => ({ value: s, label: `${statusLabel(s)} (${platform.vendors[s] ?? 0})` })),
              ]}
            />
          </Labelled>
        </div>
      </div>

      {vendors.error ? (
        <LoadProblem
          forbidden={vendors.forbidden}
          message={t('marketplace.error.vendors', 'The vendors could not be loaded.')}
          onRetry={() => void vendors.refetch()}
          area={t('marketplace.area', 'the platform')}
        />
      ) : (
        <>
          <DataTable
            columns={columns}
            data={rows}
            isLoading={vendors.loading && vendors.data === null}
            getRowId={(row) => String(row.id)}
            onRowClick={(row) => router.push(`/platform/vendors/${row.id}`)}
            emptyState={{
              title: filtered ? t('marketplace.vendors.emptyFiltered', 'No vendors like that') : t('marketplace.vendors.empty', 'No vendors yet'),
              description: filtered
                ? t('marketplace.vendors.emptyFilteredHint', 'Try other words, or show all vendors.')
                : t('marketplace.vendors.emptyHint', 'Invite a workspace by its @handle, or open your platform and share its page.'),
            }}
          />
          {total > PAGE && (
            <div className="flex items-center justify-between gap-3 text-sm">
              <span className="text-muted-foreground">
                {t('marketplace.pageOf', '{from}–{to} of {total}', { from: page * PAGE + 1, to: Math.min(total, (page + 1) * PAGE), total })}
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

      {inviting && (
        <InviteVendorDialog
          onClose={() => setInviting(false)}
          onDone={() => {
            setInviting(false);
            toast.addToast(t('marketplace.invite.done', 'Invitation sent.'), 'success');
            void vendors.refetch();
            refetch();
          }}
        />
      )}
    </PlatformPage>
  );
}
