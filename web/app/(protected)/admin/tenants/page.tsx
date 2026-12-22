'use client';

import { useCallback, useEffect, useState } from 'react';
import { NoAccess } from '@/components/no-access';
import { LoadProblem } from '@/components/load-problem';
import { throwUnlessOk } from '@/lib/forbidden';
import { useRouter } from 'next/navigation';
import { useAuth } from '@/lib/auth-context';
import { apiFetch } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { Badge } from '@whity/ui/badge';
import { useCapabilities } from '@/hooks/useCapabilities';
import { TENANTS_WRITE, TENANTS_DELETE } from '@/lib/capabilities';
import { AdminHeader } from '@/components/admin/admin-header';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { Button } from '@whity/ui/button';
import { SearchField } from '@whity/ui/search-field';
import { EmptyFiltered, EmptyFirstTime } from '@whity/ui/page-states';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@whity/ui/dropdown-menu';
import { IconMenu2, IconPlus } from '@tabler/icons-react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import { CreateTenantModal } from './create-modal';
import { DeleteTenantModal } from './delete-modal';

/**
 * The tenant row shape.
 *
 * Re-exported from the record screen, which derives it from the OpenAPI schema
 * (WC-168), rather than hand-mirrored here: this page used to declare `slug` and
 * `createdAt` as non-nullable while the published contract says both may be
 * null, and the delete dialog read the first of those straight into a sentence.
 */
import type { Tenant } from './record-screen';
import { localizedText } from '@whity/ui/localized-text';

const SYSTEM_TENANT_ID = 0;

export type { Tenant };

/** The card's four words for a workspace's status (TplTenants). */
function TenantStatus({ status, closing }: Pick<Tenant, 'status'> & { closing: boolean }) {
  const t = useTranslation('admin');
  if (closing) return <Badge variant="destructive">{t('tenants.status.closing', 'Closing')}</Badge>;
  switch (status.state) {
    case 'trial':
      return (
        <Badge variant="secondary">
          {status.daysLeft === null
            ? t('tenants.status.trial', 'Trial')
            : t('tenants.status.trialDays', 'Trial, {days} days left', { days: status.daysLeft })}
        </Badge>
      );
    case 'overdue':
      return <Badge variant="destructive">{t('tenants.status.overdue', 'Payment overdue')}</Badge>;
    case 'suspended':
      return <Badge variant="outline">{t('tenants.status.suspended', 'Suspended')}</Badge>;
    default:
      return <Badge variant="success">{t('tenants.status.active', 'Active')}</Badge>;
  }
}

export default function TenantsPage() {
  const { user } = useAuth();
  const { hasPermission } = useCapabilities();
  const t = useTranslation('admin');
  const currentLanguage = useLanguageCode();
  const dates = useDateDisplay();
  // The route refuses every other tenant whatever permissions they hold, so the
  // button would only lead to a 403.
  const canCreate = user?.tenant_id === SYSTEM_TENANT_ID && hasPermission(TENANTS_WRITE);
  const canEdit = hasPermission(TENANTS_WRITE);
  const canDelete = hasPermission(TENANTS_DELETE);

  const router = useRouter();

  const [isCreateModalOpen, setIsCreateModalOpen] = useState(false);
  const [isDeleteModalOpen, setIsDeleteModalOpen] = useState(false);
  const [selectedTenant, setSelectedTenant] = useState<Tenant | null>(null);

  // Search runs on the server (`q` matches name and slug, and the total it
  // reports is the filtered one), so the hundredth workspace is reachable by
  // typing its name. Sorting and paging of what comes back stay in the table.
  const [query, setQuery] = useState('');
  const [searched, setSearched] = useState('');
  useEffect(() => {
    const timer = setTimeout(() => setSearched(query.trim()), 300);
    return () => clearTimeout(timer);
  }, [query]);

  const { data, loading: isLoading, error, forbidden, refetch: fetchTenants } = useFetch(async () => {
    const params = new URLSearchParams({ per_page: '100' });
    if (searched !== '') params.set('q', searched);
    // apiFetch: the spec declares no query parameters for this list (`per_page` and `q` are honoured).
    const response = await apiFetch(`/api/v1/tenants?${params.toString()}`);
    throwUnlessOk(response, t('tenants.error.load', 'Failed to fetch tenants'));
    const data = await response.json();
    return (data.data ?? []) as Tenant[];
  }, [searched]);

  const tenants = data ?? [];

  /**
   * #882: open the workspace's RECORD PAGE.
   *
   * This is the whole of what "Edit" means on this screen now — there is no
   * edit dialog behind a flag to fall back to. #884 asked for a decision per
   * screen, and for tenants the decision is that the page SUPERSEDES the modal:
   * the dialog edited two fields and could show nothing else, while the record
   * page carries the workspace's plan and entitlement overrides beside them and
   * states the cross-tenant write rule instead of letting Save 403.
   */
  const openRecord = useCallback(
    (tenant: Tenant) => {
      router.push(`/admin/tenants/${tenant.id}`);
    },
    [router]
  );

  const handleDeleteClick = (tenant: Tenant) => {
    setSelectedTenant(tenant);
    setIsDeleteModalOpen(true);
  };

  const columns: DataTableColumn<Tenant>[] = [
    {
      accessorKey: 'name',
      header: t('tenants.table.name', 'Name'),
      enableSorting: true,
      enableColumnFilter: true,
      // #882: the row's own name opens the record — the affordance a list gets
      // once its records have addresses. Same treatment the users and roles
      // lists gained. Offered to every reader, not only writers: the record page
      // is READABLE without tenants:write, and it is the only place a
      // workspace's plan and entitlements are shown at all.
      cell: (tenant) => (
        <button
          type="button"
          onClick={() => openRecord(tenant)}
          className="text-start font-medium text-link underline-offset-4 hover:underline"
        >
          {/* #821: the reader's language, else the original name. */}
          {localizedText(tenant.names, currentLanguage, tenant.nameLanguage, tenant.name)}
        </button>
      ),
    },
    {
      accessorKey: 'slug',
      header: t('tenants.table.slug', 'Handle'),
      enableSorting: true,
      enableColumnFilter: true,
    },
    {
      id: 'plan',
      header: t('tenants.table.plan', 'Plan'),
      cell: (tenant) => tenant.plan?.name ?? t('tenants.table.noPlan', 'No plan'),
    },
    { accessorKey: 'userCount', header: t('tenants.table.userCount', 'Users'), enableSorting: true },
    {
      id: 'status',
      header: t('tenants.table.status', 'Status'),
      cell: (tenant) => <TenantStatus status={tenant.status} closing={tenant.closesAt !== null} />,
    },
    // #1068, and the same two changes the users list needed: gated on the
    // tenant preference, and formatted at all rather than rendered as the raw
    // wire string an `accessorKey` with no `cell` produces.
    ...dates.dateColumns<Tenant>([
      {
        id: 'createdAt',
        header: t('tenants.table.createdAt', 'Created'),
        value: (tenant) => tenant.createdAt,
        enableSorting: true,
      },
    ]),
  ];

  // Always rendered now: "open this workspace" is a READ, available to anyone
  // who can reach this page, and it is the only route to the plan and
  // entitlement panels the record page carries. The write controls inside it
  // stay gated on tenants:write separately — same reasoning as the users list's
  // always-present row menu (#797 §2).
  const rowActions = (tenant: Tenant) => {
    return (
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={t('tenants.rowActions.label', 'Row actions')}
          >
            <IconMenu2 size={16} />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          <DropdownMenuItem onClick={() => openRecord(tenant)}>
            {canEdit
              ? t('tenants.actions.edit', 'Edit')
              : t('tenants.actions.view', 'Open workspace')}
          </DropdownMenuItem>
          {canDelete && (
            <DropdownMenuItem
              onClick={() => handleDeleteClick(tenant)}
              className="text-destructive focus:text-destructive"
            >
              {t('tenants.actions.delete', 'Delete')}
            </DropdownMenuItem>
          )}
        </DropdownMenuContent>
      </DropdownMenu>
    );
  };

  // Workspaces are managed from the Platform group, which is the system tenant's
  // (design 2.9, W.2). A workspace's own name and basics are in its Settings.
  if (user && user.tenant_id !== 0) {
    return <NoAccess area={t('tenants.access.area', 'workspaces')} permission="tenants:read" />;
  }

  return (
    <div className="space-y-8">
      <AdminHeader
        title={t('tenants.title', 'Workspaces')}
        description={t('tenants.description', 'The workspaces on this installation.')}
        action={
          canCreate && !forbidden ? (
            <Button
              onClick={() => setIsCreateModalOpen(true)}
              className="gap-2"
            >
              <IconPlus size={18} />
              {t('tenants.createButton', 'Create tenant')}
            </Button>
          ) : undefined
        }
      />

      <SearchField
        value={query}
        onValueChange={setQuery}
        label={t('tenants.searchLabel', 'Search tenants')}
        clearLabel={t('tenants.searchClear', 'Clear search')}
        placeholder={t('tenants.searchPlaceholder', 'Search tenants…')}
        className="max-w-sm"
      />

      {error ? (
        <LoadProblem
          forbidden={forbidden}
          message={t('tenants.error.load', 'Failed to fetch tenants')}
          onRetry={fetchTenants}
          area={t('tenants.area', 'workspaces')}
        />
      ) : !isLoading && tenants.length === 0 ? (
        searched !== '' ? (
          <EmptyFiltered
            title={t('tenants.empty.filtered', 'No workspaces match “{query}”', { query: searched })}
            clearLabel={t('tenants.empty.clear', 'Clear search')}
            onClear={() => setQuery('')}
          />
        ) : (
          <EmptyFirstTime
            title={t('tenants.empty.title', 'No workspaces yet')}
            description={t('tenants.empty.description', 'Create the first workspace to get started.')}
            action={
              canCreate ? (
                <Button onClick={() => setIsCreateModalOpen(true)}>{t('tenants.createButton', 'Create tenant')}</Button>
              ) : undefined
            }
          />
        )
      ) : (
        <DataTable
          columns={columns}
          data={tenants}
          getRowId={(tenant) => String(tenant.id)}
          rowActions={rowActions}
          isLoading={isLoading}
          onRowClick={openRecord}
          pagination={{ pageSize: 10 }}
        />
      )}

      <CreateTenantModal
        isOpen={isCreateModalOpen}
        onOpenChange={setIsCreateModalOpen}
        onSuccess={() => {
          setIsCreateModalOpen(false);
          fetchTenants();
        }}
      />

      {/* Delete stays a dialog on the LIST. A confirmation is not a record
          surface — it has no fields, nothing to link to and nothing to come back
          to afterwards, because the record it names is about to stop existing. */}
      {selectedTenant && (
        <DeleteTenantModal
          isOpen={isDeleteModalOpen}
          onOpenChange={setIsDeleteModalOpen}
          tenant={selectedTenant}
          onSuccess={() => {
            setIsDeleteModalOpen(false);
            setSelectedTenant(null);
            fetchTenants();
          }}
        />
      )}
    </div>
  );
}
