'use client';

import { useCallback, useState } from 'react';
import { LoadProblem } from '@/components/load-problem';
import { isLastReportHandler } from '@/lib/last-report-handler';
import { throwUnlessOk } from '@/lib/forbidden';
import { useRouter } from 'next/navigation';
import { api } from '@/lib/api/client';
import type { components } from '@whity/api-client';
import { useToast } from '@/lib/toast-context';
import { useAuth } from '@/lib/auth-context';
import { useStanding } from '@/components/users-standing';
import { useFetch } from '@/hooks/useFetch';
import { useCapabilities } from '@/hooks/useCapabilities';
import { USERS_WRITE, USERS_DELETE, SECURITY_MANAGE, ROLES_READ, OUS_READ } from '@/lib/capabilities';
import { fetchAllPagesTyped } from '@/lib/api/fetch-all-pages';
import { FilterMenu } from '@/components/admin/filter-menu';
import { AdminHeader } from '@/components/admin/admin-header';
import {
  DataTable,
  dataTableQueryString,
  useDataTableQuery,
  type DataTableColumn,
} from '@/components/ui/data-table';
import { Button } from '@whity/ui/button';
import { Badge } from '@whity/ui/badge';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@whity/ui/dropdown-menu';
import { Avatar } from '@whity/ui/avatar';
import { useRoleLabel } from '@whity/features/roles';
import { TabsCard, TabsCardList, TabsContent, TabsTrigger } from '@whity/ui/tabs';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { ToggleGroup } from '@whity/ui/toggle-group';
import { IconMenu2, IconPlus } from '@tabler/icons-react';
import { usePeopleRefusal } from '@/components/use-people-refusal';
import { useTranslation } from '@whity/features/i18n';
import { useLocalizedUnits, type UnitNames } from '@/hooks/useLocalizedUnits';
import { useDateDisplay } from '@whity/features/datetime';
import { CreateUserModal } from './create-modal';
import { DeleteUserModal } from './delete-modal';
import { addressesIn } from '@/lib/invite-list';
import { InvitationsPanel } from './invitations-panel';
import { MembershipsModal } from './memberships-modal';
import { MakeStaffModal } from './make-staff-modal';
import { useNewIntent } from '@/lib/commands/new-intent';

/**
 * The user row shape, derived from the OpenAPI schema (WC-168) so it tracks
 * the published `GET /api/users` contract instead of hand-mirroring it.
 */
export type User = components['schemas']['User'];

/** `GET /api/v1/users` — the envelope every core list endpoint answers with. */
interface UsersResponse {
  data: User[];
  pagination?: { total: number; totalPages: number };
}

/** A row's id. The system tenant lists one person once per workspace. */
const rowKey = (user: User): string => `${user.tenantId}:${user.id}`;

export default function UsersPage() {
  const { addToast } = useToast();
  const { user: me } = useAuth();
  const router = useRouter();
  const { hasPermission } = useCapabilities();
  const t = useTranslation('admin');
  const refused = usePeopleRefusal();
  const roleLabel = useRoleLabel();
  const dates = useDateDisplay();
  const canCreate = hasPermission(USERS_WRITE);
  const canEdit = hasPermission(USERS_WRITE);
  const canDelete = hasPermission(USERS_DELETE);

  const [isCreateModalOpen, setIsCreateModalOpen] = useState(false);
  const [isDeleteModalOpen, setIsDeleteModalOpen] = useState(false);
  const [isMembershipsModalOpen, setIsMembershipsModalOpen] = useState(false);
  const [isMakeStaffOpen, setIsMakeStaffOpen] = useState(false);
  const [selectedUser, setSelectedUser] = useState<User | null>(null);
  const [tab, setTab] = useState('people');
  const [isInviteOpen, setIsInviteOpen] = useState(false);
  const [inviteEmail, setInviteEmail] = useState('');
  const [leftOut, setLeftOut] = useState<string[]>([]);
  // ⌘K `/invite` and `/new person` (WHIT-1069): the invite form, filled in
  // with every address typed, and the words it left out. Nothing is sent until Invite is pressed.
  useNewIntent('person', ({ text }) => {
    const asked = addressesIn(text);
    setInviteEmail(asked.text);
    setLeftOut(asked.leftOut);
    setTab('invitations');
    setIsInviteOpen(true);
  });
  const canReadRoles = hasPermission(ROLES_READ);
  const canReadUnits = hasPermission(OUS_READ);
  const canRequireTwoStep = hasPermission(SECURITY_MANAGE);

  const [roleFilter, setRoleFilter] = useState<string[]>([]);
  const [unitFilter, setUnitFilter] = useState<string[]>([]);
  const [twoStepFilter, setTwoStepFilter] = useState<string[]>([]);
  const [statusFilter, setStatusFilter] = useState('active');
  const [selected, setSelected] = useState<Set<string>>(new Set());
  // The role chosen in the bulk bar, waiting on the confirmation that names it.
  // Kept after the dialog closes, along with the count, so it does not read
  // "Change the 0 selected to ?" while it fades out.
  const [bulkRole, setBulkRole] = useState<{ id: number; name: string } | null>(null);
  const [isBulkRoleOpen, setIsBulkRoleOpen] = useState(false);
  const [bulkCount, setBulkCount] = useState(0);
  const [isBulkTwoStepOpen, setIsBulkTwoStepOpen] = useState(false);

  /**
   * Page, sort and search all belong to the SERVER now (#1102).
   *
   * Until this, the screen fetched `per_page=100` and sorted, filtered and
   * paginated that slice in the browser — so on a tenant with 150 people, 50 of
   * them were simply not on this screen and nothing said so. The table could
   * not have told anybody either: everything it knew was the hundred rows it
   * had been handed.
   *
   * `sortKeys` maps THIS SCREEN's column ids onto the keys
   * `UsersApiHandler::listSpec()` declares — `name`, `email`, `role`, `status`,
   * `created`, plus `tenant` for the system tenant. A column whose id already
   * is the key needs no entry. Only those columns are marked `enableSorting`
   * below: an unknown key is not an error server-side, it silently falls back
   * to the endpoint's default order, so a sortable-looking header for a column
   * the endpoint does not know would click, animate and reorder nothing.
   */
  const query = useDataTableQuery({
    sortKeys: { accountStatus: 'status', lastActiveAt: 'lastActive' },
  });
  const filterParams = new URLSearchParams();
  if (roleFilter.length > 0) filterParams.set('role_id', roleFilter.join(','));
  if (unitFilter.length > 0) filterParams.set('ou_id', unitFilter.join(','));
  if (twoStepFilter.length > 0) filterParams.set('two_step', twoStepFilter[0]);
  if (statusFilter === 'suspended') filterParams.set('membership_status', 'suspended');
  else if (statusFilter !== 'all') filterParams.set('account_status', statusFilter);
  const filterString = filterParams.toString();
  const queryString = [dataTableQueryString(query.request), filterString].filter((part) => part !== '').join('&');
  const hasFilters = roleFilter.length > 0 || unitFilter.length > 0 || twoStepFilter.length > 0 || statusFilter !== 'active';

  // Roles and units to filter by. A list that could not be read leaves its filter out
  // rather than offering a short set of choices.
  const roleOptions = useFetch(async () => {
    if (!canReadRoles) return [];
    const result = await fetchAllPagesTyped<{ id: number; name: string }>((query) =>
      api.GET('/api/v1/roles', { params: { query } })
    );
    return result.complete ? result.items : [];
  }, [canReadRoles]);
  // Who owns this workspace (WHIT-1171), for the "Owner" mark on their row.
  // Read by any staff member; the system workspace has none.
  const owners = useFetch(async () => {
    const { data: body, response } = await api.GET('/api/v1/workspace/owners', { cache: 'no-store' });
    if (!response.ok) return [] as number[];
    return ((body as { data?: { owners?: { profile_id: number }[] } } | undefined)?.data?.owners ?? []).map((o) => o.profile_id);
  }, []);
  const unitOptions = useFetch(async () => {
    if (!canReadUnits) return [];
    const result = await fetchAllPagesTyped<{ id: number } & UnitNames>((query) =>
      api.GET('/api/v1/ous', { params: { query } })
    );
    return result.complete ? result.items : [];
  }, [canReadUnits]);
  const units = useLocalizedUnits(unitOptions.data);

  const changeFilter = <T,>(set: (value: T) => void) => (value: T) => {
    set(value);
    query.setPage(1);
  };

  const clearFilters = () => {
    setRoleFilter([]);
    setUnitFilter([]);
    setTwoStepFilter([]);
    setStatusFilter('active');
    query.setPage(1);
  };

  // `queryString` is the whole dependency, which is also what makes `fetchUsers`
  // safe to call after a create/edit/delete: `refetch` re-runs THIS closure, so
  // the refetch carries the page, sort and term the operator was looking at
  // rather than dropping them back to an unfiltered page 1.
  const { data, loading, error, forbidden, refetch: fetchUsers } = useFetch(async () => {
    // The table's query and the filters arrive as a query string; the typed client wants an object.
    const { data: parsed, response } = await api.GET('/api/v1/users', {
      params: { query: Object.fromEntries(new URLSearchParams(queryString)) as never },
    });
    throwUnlessOk(response, t('users.error.load', 'Failed to fetch users'));
    const body = parsed as unknown as UsersResponse;
    const rows = body.data ?? [];
    return {
      rows,
      // An endpoint that answered without an envelope would otherwise report
      // zero rows across one page while rendering rows — read what is there,
      // fall back to what the page itself proves.
      total: body.pagination?.total ?? rows.length,
      totalPages: body.pagination?.totalPages ?? 1,
    };
  }, [queryString]);

  const { suspend, giveBack, dialog: suspendDialog } = useStanding(() => fetchUsers());

  const users = data?.rows ?? [];

  // Only rows on screen count as selected: a page change or a filter can take a row
  // away, and a bulk change must never reach somebody the reader can no longer see.
  const chosen = users.filter((user) => selected.has(rowKey(user)));
  const targets = chosen.map((user) => ({ profile_id: user.id, tenant_id: user.tenantId }));

  /** Say why a bulk change was refused, in words, naming the people. */
  const refusalMessage = (body: unknown, fallback: string): string => {
    const details = (body as { details?: { refused?: { profile_id: number; reason: string }[]; reason?: string } } | null)?.details;
    if (details?.reason === 'last_people_manager') {
      return t('users.bulk.refused.lastManager', 'This would leave nobody able to manage people in the workspace.');
    }
    if (isLastReportHandler(body)) {
      return t('users.lastReportHandler', 'This would leave nobody to handle reported messages, and private chats are on. First let somebody else handle them.');
    }
    if (details?.reason === 'exceeds_your_access') {
      return t('users.bulk.refused.exceeds', 'That role can do things you cannot, so you cannot give it to anyone.');
    }
    const first = details?.refused?.[0];
    if (first === undefined) return fallback;
    const name = users.find((user) => user.id === first.profile_id)?.name ?? '';
    if (first.reason === 'self') {
      return t('users.bulk.refused.self', 'You cannot change your own role. Clear yourself from the selection.');
    }
    if (first.reason === 'outranks_you') {
      return t('users.bulk.refused.outranks', '{name} has access you do not, so you cannot change their role.', { name });
    }
    return t('users.bulk.refused.notFound', '{name} is no longer in this workspace.', { name });
  };

  const submitBulk = async (
    send: () => Promise<{ response: Response; error?: unknown }>,
    failed: string,
    done: string
  ) => {
    const { response, error } = await send();
    if (!response.ok) {
      addToast(refusalMessage(error ?? null, failed), 'error');
      return;
    }
    addToast(done, 'success');
    setSelected(new Set());
    fetchUsers();
  };

  const handleBulkRole = (roleId: number) =>
    submitBulk(
      () => api.POST('/api/v1/users/bulk/role', { body: { role_id: roleId, targets } }),
      t('users.bulk.role.error', 'The role could not be changed.'),
      t('users.bulk.role.success', 'Role changed.')
    );

  const handleBulkTwoStep = () =>
    submitBulk(
      () => api.POST('/api/v1/users/bulk/require-two-step', { body: { targets } }),
      t('users.bulk.twoStep.error', 'Two-step could not be required.'),
      t('users.bulk.twoStep.success', 'Two-step is now required of them.')
    );

  /**
   * The skeleton is for the FIRST load only.
   *
   * DataTable's loading branch replaces the whole table — search box included —
   * so showing it on every request would unmount the search input mid-word:
   * each debounced keystroke would blow away the draft and the caret. `data`
   * stays null until the first response lands and is non-null forever after,
   * which is exactly "have we ever had something to show". Later requests leave
   * the previous page on screen until the new one arrives.
   */
  const isLoading = loading && data === null;

  /** #882: open the user's RECORD PAGE. */
  const openRecord = useCallback(
    (user: User) => {
      router.push(`/admin/users/${user.id}`);
    },
    [router]
  );

  const handleDeleteClick = (user: User) => {
    setSelectedUser(user);
    setIsDeleteModalOpen(true);
  };

  const handleMembershipsClick = (user: User) => {
    setSelectedUser(user);
    setIsMembershipsModalOpen(true);
  };

  // Deactivate/reactivate (WC-user-status) is gated on the SAME users:write
  // capability as Edit. Deactivating is undoable, so it happens at once and the
  // toast offers Undo (tier 1); the Undo is the opposite change.
  const handleToggleAccountStatus = async (user: User, offerUndo = true) => {
    const nextStatus = user.accountStatus === 'inactive' ? 'active' : 'inactive';
    try {
      const { error, response } = await api.PATCH('/api/v1/users/{id}', {
        params: { path: { id: user.id } },
        body: { accountStatus: nextStatus },
      });

      if (error !== undefined || !response.ok) {
        throw new Error(
          refused(error, t('users.status.error', 'Failed to update user status'))
        );
      }

      addToast(
        nextStatus === 'inactive'
          ? t('users.status.deactivated', '{name} was deactivated', { name: user.name })
          : t('users.status.reactivated', '{name} was reactivated', { name: user.name }),
        'success',
        10000,
        offerUndo
          ? {
              label: t('users.status.undo', 'Undo'),
              onClick: () => void handleToggleAccountStatus({ ...user, accountStatus: nextStatus }, false),
            }
          : undefined
      );
      fetchUsers();
    } catch (error) {
      const message =
        error instanceof Error
          ? error.message
          : t('users.status.error', 'Failed to update user status');
      addToast(message, 'error');
    }
  };

  // The per-column filter boxes are gone from `name` and `email`, and their
  // absence is the same fix as the rest of this change. A column filter is
  // applied by the table to the rows it holds, which is now ONE page: typing
  // "sara" into it would hide four of the twenty-five on screen and leave the
  // Sara on page 3 exactly where she was. The search box above the table is the
  // replacement, and it asks the server — which matches on email and role name
  // (`searchable` in the same ListSpec).
  const columns: DataTableColumn<User>[] = [
    {
      // Sorted by the email on the server, which is what a person is listed by.
      id: 'email',
      accessorKey: 'name',
      header: t('users.table.person', 'Person'),
      enableSorting: true,
      // A person is a name with an avatar and their email, never an id.
      cell: (user) => (
        <div className="flex items-center gap-3">
          <Avatar name={user.name || user.email} personId={user.id} size={32} />
          <div className="min-w-0">
            <p className="truncate font-medium text-foreground max-sm:whitespace-normal">{user.name || user.email}</p>
            <p className="truncate text-sm text-muted-foreground max-sm:whitespace-normal">{user.email}</p>
          </div>
        </div>
      ),
    },
    {
      accessorKey: 'role', phone: 'second',
      header: t('users.table.role', 'Role'),
      enableSorting: true,
      cell: (user) =>
        // Outside the system workspace this list is this workspace's people,
        // and the owners endpoint answers nothing in the system workspace.
        (owners.data ?? []).includes(user.id) || user.kind === 'customer' ? (
          <span className="inline-flex flex-wrap items-center gap-2">
            {roleLabel(user.role)}
            {(owners.data ?? []).includes(user.id) && <Badge variant="outline">{t('users.owner', 'Owner')}</Badge>}
            {user.kind === 'customer' && <Badge variant="outline">{t('users.customer', 'Customer')}</Badge>}
          </span>
        ) : (
          roleLabel(user.role)
        ),
    },
    {
      accessorKey: 'ouName', phone: 'second-end', phoneHide: (user) => !user.ouName,
      header: t('users.table.unit', 'Unit'),
      cell: (user) => user.ouName ?? <span className="text-muted-foreground">{t('users.table.noUnit', 'No unit')}</span>,
    },
    {
      id: 'twoStep', phoneHide: (user) => user.twoStep?.enabled === true,
      header: t('users.table.twoStep', 'Two-step'),
      cell: (user) => {
        if (user.twoStep?.enabled) return <Badge variant="success">{t('users.twoStep.on', 'On')}</Badge>;
        return (
          <Badge variant="warning">
            {user.twoStep?.required ? t('users.twoStep.required', 'Off, required') : t('users.twoStep.off', 'Off')}
          </Badge>
        );
      },
    },
    {
      accessorKey: 'accountStatus', phone: 'top-end', phoneHide: (user) => user.accountStatus !== 'inactive' && user.status !== 'suspended',
      header: t('users.table.status', 'Status'),
      enableSorting: true,
      cell: (user) => (
        <Badge variant={user.accountStatus === 'inactive' || user.status === 'suspended' ? 'secondary' : 'success'}>
          {user.accountStatus === 'inactive'
            ? t('users.status.inactive', 'Deactivated')
            : user.status === 'suspended'
            ? t('users.status.suspended', 'Suspended')
            : t('users.status.active', 'Active')}
        </Badge>
      ),
    },
    // Gated on the workspace's date preference (#1068).
    ...dates.dateColumns<User>([
      {
        id: 'lastActiveAt',
        header: t('users.table.lastActive', 'Last active'),
        value: (user) => user.lastActiveAt ?? null,
        enableSorting: true,
      },
    ]),
  ];

  // The dropdown is always rendered: "which tenants is this person in?" is a
  // READ, available to anyone who can reach this page, and it is the only place
  // that question is answered at all (#797 §2). The grant/revoke controls inside
  // the modal are gated on users:write separately.
  const rowActions = (user: User) => {
    return (
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={t('users.rowActions.label', 'Row actions')}
          >
            <IconMenu2 />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          <DropdownMenuItem onClick={() => openRecord(user)}>
            {t('users.rowActions.open', 'Open')}
          </DropdownMenuItem>
          <DropdownMenuItem onClick={() => handleMembershipsClick(user)}>
            {t('users.rowActions.memberships', 'Workspaces and roles')}
          </DropdownMenuItem>
          {/* Somebody who joined through the join link becomes staff here. */}
          {canEdit && user.kind === 'customer' && (
            <DropdownMenuItem
              data-testid="users-make-staff"
              onClick={() => {
                setSelectedUser(user);
                setIsMakeStaffOpen(true);
              }}
            >
              {t('users.rowActions.makeStaff', 'Make staff')}
            </DropdownMenuItem>
          )}
          {canEdit && user.status === 'suspended' && user.tenantId === (me?.tenant_id ?? user.tenantId) && (
            <DropdownMenuItem onClick={() => giveBack(user)}>
              {t('users.rowActions.giveAccessBack', 'Give access back')}
            </DropdownMenuItem>
          )}
          {/* In this workspace only; an owner stops being one first. */}
          {canEdit && user.status !== 'suspended' && user.tenantId === (me?.tenant_id ?? user.tenantId)
            && user.id !== me?.id && !(owners.data ?? []).includes(user.id) && (
            <DropdownMenuItem onClick={() => suspend(user)}>
              {t('users.rowActions.suspend', 'Suspend')}
            </DropdownMenuItem>
          )}
          {/* The whole account, in every workspace: off is for whoever runs the installation, and what they switched off they switch on. */}
          {canEdit && (me?.tenant_id === 0 || (user.accountStatus === 'inactive' && !user.switchedOffByInstallation)) && (
            <DropdownMenuItem onClick={() => handleToggleAccountStatus(user)}>
              {user.accountStatus === 'inactive'
                ? t('users.rowActions.reactivate', 'Reactivate')
                : t('users.rowActions.deactivate', 'Deactivate')}
            </DropdownMenuItem>
          )}
          {canDelete && (
            <DropdownMenuItem
              variant="destructive"
              onClick={() => handleDeleteClick(user)}
            >
              {t('users.rowActions.delete', 'Delete')}
            </DropdownMenuItem>
          )}
        </DropdownMenuContent>
      </DropdownMenu>
    );
  };

  const firstLoadFailed = error !== null && data === null;


  // The list's filters: a row above the table on a computer, a sheet on a phone.
  const filterControls = (
    <>
    {(roleOptions.data?.length ?? 0) > 0 && (
      <FilterMenu
        testId="users-filter-role"
        label={t('users.filter.role', 'Role')}
        options={(roleOptions.data ?? []).map((role) => ({ value: String(role.id), label: roleLabel(role.name) }))}
        selected={roleFilter}
        onChange={changeFilter(setRoleFilter)}
      />
    )}
    {units.length > 0 && (
      <FilterMenu
        testId="users-filter-unit"
        label={t('users.filter.unit', 'Unit')}
        options={units.map((unit) => ({ value: String(unit.id), label: unit.name }))}
        selected={unitFilter}
        onChange={changeFilter(setUnitFilter)}
      />
    )}
    <FilterMenu
      testId="users-filter-two-step"
      single
      label={t('users.filter.twoStep', 'Two-step')}
      options={[
        { value: 'on', label: t('users.twoStep.on', 'On') },
        { value: 'off', label: t('users.twoStep.off', 'Off') },
      ]}
      selected={twoStepFilter}
      onChange={changeFilter(setTwoStepFilter)}
    />
    <ToggleGroup
      required
      label={t('users.filter.status', 'Status')}
      value={statusFilter}
      options={[
        { value: 'active', label: t('users.filter.status.active', 'Active') },
        { value: 'suspended', label: t('users.filter.status.suspended', 'Suspended') },
        { value: 'inactive', label: t('users.filter.status.inactive', 'Deactivated') },
        { value: 'all', label: t('users.filter.status.all', 'All') },
      ]}
      onChange={(value) => changeFilter(setStatusFilter)(String(value))}
    />
    </>
  );
  const roleName = (id: string) => {
    const role = (roleOptions.data ?? []).find((r) => String(r.id) === id);
    return role ? roleLabel(role.name) : id;
  };
  const unitName = (id: string) => units.find((unit) => String(unit.id) === id)?.name ?? id;
  const filterChips = [
    ...roleFilter.map((id) => ({
      id: `role-${id}`,
      label: roleName(id),
      onRemove: () => changeFilter(setRoleFilter)(roleFilter.filter((value) => value !== id)),
    })),
    ...unitFilter.map((id) => ({
      id: `unit-${id}`,
      label: unitName(id),
      onRemove: () => changeFilter(setUnitFilter)(unitFilter.filter((value) => value !== id)),
    })),
    ...twoStepFilter.map((value) => ({
      id: `two-step-${value}`,
      label: `${t('users.filter.twoStep', 'Two-step')}: ${value === 'on' ? t('users.twoStep.on', 'On') : t('users.twoStep.off', 'Off')}`,
      onRemove: () => changeFilter(setTwoStepFilter)([]),
    })),
    ...(statusFilter !== 'active'
      ? [
          {
            id: 'status',
            label:
              statusFilter === 'inactive'
                ? t('users.filter.status.inactive', 'Deactivated')
                : statusFilter === 'suspended'
                ? t('users.filter.status.suspended', 'Suspended')
                : t('users.filter.status.all', 'All'),
            onRemove: () => changeFilter(setStatusFilter)('active'),
          },
        ]
      : []),
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('users.title', 'Users')}
        description={t('users.description', 'The people in your workspace, and what each of them may do.')}
        action={
          canCreate && !forbidden ? (
            <div className="flex items-center gap-2">
              <Button
                onClick={() => {
                  setTab('invitations');
                  setIsInviteOpen(true);
                }}
                // On a phone the list's bottom bar holds it (PwLists): one main button per view.
                className="gap-2 max-sm:hidden"
              >
                <IconPlus />
                {t('users.invitePeople', 'Invite people')}
              </Button>
              <DropdownMenu>
                <DropdownMenuTrigger asChild>
                  <Button
                    variant="outline"
                    size="icon"
                    aria-label={t('users.moreActions', 'More actions')}
                  >
                    <IconMenu2 />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                  <DropdownMenuItem onClick={() => setIsCreateModalOpen(true)}>
                    {t('users.addWithoutInviting', 'Add without inviting')}
                  </DropdownMenuItem>
                </DropdownMenuContent>
              </DropdownMenu>
            </div>
          ) : undefined
        }
      />

      <TabsCard value={tab} onValueChange={setTab}>
        <TabsCardList aria-label={t('users.title', 'Users')}>
          <TabsTrigger value="people">{t('users.tab.people', 'People')}</TabsTrigger>
          <TabsTrigger value="invitations">{t('users.tab.invitations', 'Invitations')}</TabsTrigger>
        </TabsCardList>

        <TabsContent value="people">
          {firstLoadFailed ? (
            <LoadProblem
              forbidden={forbidden}
              message={error}
              onRetry={() => fetchUsers()}
              area={t('users.area', 'the people in this workspace')}
            />
          ) : (
            <div>
              {/* On a phone the same filters open from Filter in the list's bottom bar (PwLists). */}
              <div className="flex flex-wrap items-center gap-2 px-4 pt-4 pb-1 max-sm:hidden" data-testid="users-filters">
                {filterControls}
              </div>
            <DataTable
              ariaLabel={t('users.table.label', 'Users')}
              columns={columns}
              data={users}
              getRowId={rowKey}
              onRowClick={openRecord}
              selection={
                statusFilter !== 'suspended' && (canEdit || canRequireTwoStep)
                  ? {
                      selected: new Set(chosen.map(rowKey)),
                      onSelectedChange: setSelected,
                      labels: {
                        count: (count) => t('users.bulk.count', '{count} selected', { count }),
                        clear: t('users.bulk.clear', 'Clear'),
                        selectAll: t('users.bulk.selectAll', 'Select everyone on this page'),
                        selectRow: t('users.bulk.selectRow', 'Select this person'),
                      },
                      actions: (
                        <>
                          {canEdit && (roleOptions.data?.length ?? 0) > 0 && (
                            <DropdownMenu>
                              <DropdownMenuTrigger asChild>
                                <Button variant="outline" size="sm" data-testid="users-bulk-role">
                                  {t('users.bulk.role', 'Change role')}
                                </Button>
                              </DropdownMenuTrigger>
                              <DropdownMenuContent align="end" className="max-h-80 overflow-y-auto">
                                {(roleOptions.data ?? []).map((role) => (
                                  <DropdownMenuItem key={role.id} onClick={() => {
                                    setBulkRole(role);
                                    setBulkCount(targets.length);
                                    setIsBulkRoleOpen(true);
                                  }}>
                                    {roleLabel(role.name)}
                                  </DropdownMenuItem>
                                ))}
                              </DropdownMenuContent>
                            </DropdownMenu>
                          )}
                          {canRequireTwoStep && (
                            <Button variant="outline" size="sm" data-testid="users-bulk-two-step" onClick={() => {
                              setBulkCount(targets.length);
                              setIsBulkTwoStepOpen(true);
                            }}>
                              {t('users.bulk.twoStep', 'Require two-step')}
                            </Button>
                          )}
                        </>
                      ),
                    }
                  : undefined
              }
              rowActions={rowActions}
              phone={{
                filters: { content: filterControls, chips: filterChips, onClear: clearFilters },
                mainAction:
                  canCreate && !forbidden
                    ? {
                        label: t('users.invitePeople', 'Invite people'),
                        short: t('users.invite', 'Invite'),
                        onClick: () => {
                          setTab('invitations');
                          setIsInviteOpen(true);
                        },
                      }
                    : undefined,
              }}
              isLoading={isLoading}
              emptyState={
                query.search.value !== ''
                  ? {
                      title: t('users.empty.filtered', 'No one matches “{term}”', {
                        term: query.search.value,
                      }),
                    }
                  : hasFilters
                    ? {
                        title: t('users.empty.filteredBar', 'No one matches these filters'),
                        action: (
                          <Button variant="outline" onClick={clearFilters}>
                            {t('users.filter.clear', 'Clear filters')}
                          </Button>
                        ),
                      }
                  : {
                      moment: 'empty-people',
                      once: 'users',
                      title: t('users.empty.title', 'No one here yet'),
                      description: t(
                        'users.empty.description',
                        'Invite people by email, and they appear here once they join.'
                      ),
                    }
              }
              globalFilterPlaceholder={t('users.searchByName', 'Search by name or email')}
              sorting={query.sorting}
              search={query.search}
              pagination={query.pagination({
                total: data?.total ?? 0,
                totalPages: data?.totalPages ?? 1,
              })}
            />
            </div>
          )}
        </TabsContent>

        <TabsContent value="invitations">
          <InvitationsPanel inviteOpen={isInviteOpen} onInviteOpenChange={setIsInviteOpen} inviteEmail={inviteEmail} leftOut={leftOut} />
        </TabsContent>
      </TabsCard>

      <CreateUserModal
        isOpen={isCreateModalOpen}
        onOpenChange={setIsCreateModalOpen}
        onSuccess={() => {
          setIsCreateModalOpen(false);
          fetchUsers();
        }}
      />

      {/* Hard to undo in one step, so it asks and says how many it reaches (tier 2). */}
      <ConfirmAction
        open={isBulkRoleOpen}
        onOpenChange={setIsBulkRoleOpen}
        variant="default"
        title={
          bulkCount === 1
            ? t('users.bulk.role.askOne', 'Change this person to {role}?', { role: roleLabel(bulkRole?.name ?? '') })
            : t('users.bulk.role.ask', 'Change the {count} selected to {role}?', {
                count: bulkCount,
                role: roleLabel(bulkRole?.name ?? ''),
              })
        }
        description={t(
          'users.bulk.role.description',
          'They lose what their current role gives them straight away. If any of them cannot be changed, nobody is.'
        )}
        confirmLabel={t('users.bulk.role.confirm', 'Change role')}
        cancelLabel={t('users.bulk.cancel', 'Cancel')}
        onConfirm={() => {
          if (bulkRole !== null) return handleBulkRole(bulkRole.id);
        }}
      />

      <ConfirmAction
        open={isBulkTwoStepOpen}
        onOpenChange={setIsBulkTwoStepOpen}
        variant="default"
        title={
          bulkCount === 1
            ? t('users.bulk.twoStep.titleOne', 'Require two-step of this person?')
            : t('users.bulk.twoStep.title', 'Require two-step of the {count} selected?', { count: bulkCount })
        }
        description={t(
          'users.bulk.twoStep.description',
          'Anyone without it has to set it up the next time they sign in. They stay signed in until then.'
        )}
        confirmLabel={t('users.bulk.twoStep.confirm', 'Require two-step')}
        cancelLabel={t('users.bulk.cancel', 'Cancel')}
        onConfirm={handleBulkTwoStep}
      />

      {selectedUser && (
        <>
          <MakeStaffModal
            isOpen={isMakeStaffOpen}
            onOpenChange={setIsMakeStaffOpen}
            user={selectedUser}
            onSuccess={() => {
              setIsMakeStaffOpen(false);
              setSelectedUser(null);
              fetchUsers();
            }}
          />
          <DeleteUserModal
            isOpen={isDeleteModalOpen}
            onOpenChange={setIsDeleteModalOpen}
            user={selectedUser}
            onSuccess={() => {
              setIsDeleteModalOpen(false);
              setSelectedUser(null);
              fetchUsers();
            }}
          />

          {/*
            Closing re-fetches the list: a granted role can change the PRIMARY
            row the list shows, and a stale table would contradict the modal
            the operator just used.
          */}
          <MembershipsModal
            onMakeStaff={() => {
              setIsMembershipsModalOpen(false);
              setIsMakeStaffOpen(true);
            }}
            isOpen={isMembershipsModalOpen}
            onOpenChange={(open) => {
              setIsMembershipsModalOpen(open);
              if (!open) {
                fetchUsers();
              }
            }}
            user={selectedUser}
            canManage={canEdit}
          />
        </>
      )}
      {suspendDialog}
    </div>
  );
}
