'use client';

/**
 * My workspaces (WHIT-1365, design section 36, MW.1 and MW.2): every workspace
 * the person owns, works in or is a customer of, whichever one is active, with
 * the offers and invitations waiting for their answer on top.
 *
 * No card of its own yet: a section 21 list page, built from TenantSwitcher's
 * logo, name and role lines and the settings rows of 2.9.
 */

import Link from 'next/link';
import { useAuth } from '@/lib/auth-context';
import { useFetch } from '@/hooks/useFetch';
import { useCanOfferWorkspaceCreate } from '@/lib/use-workspace-create';
import { fetchMyWorkspaces, MY_WORKSPACES_HREF, type MyWorkspace, type MyWorkspaces } from '@/lib/workspaces/my-workspaces';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLeaveWorkspace } from '@/components/workspaces/leave-workspace';
import { WaitingForYou } from '@/components/workspaces/waiting-for-you';
import { Handle, MyRole, useOpenWorkspace, usePlanText, useWorkspaceName } from '@/components/workspaces/workspace-words';
import { AreaError, EmptyFirstTime } from '@whity/ui/page-states';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { Icon } from '@whity/ui/icon';
import { Skeleton } from '@whity/ui/skeleton';
import { TenantLogo } from '@whity/ui/tenant-logo';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

export default function MyWorkspacesPage() {
  const t = useTranslation('common');
  const canCreate = useCanOfferWorkspaceCreate();
  const { data, error, refetch, refetchSilent } = useFetch<MyWorkspaces>(fetchMyWorkspaces, []);
  const { ask: askToLeave, dialogs: leaveDialogs } = useLeaveWorkspace(() => void refetchSilent());

  const workspaces = data?.workspaces ?? [];
  const groups = [
    { id: 'yours', title: t('myWorkspaces.group.yours', 'Yours'), rows: workspaces.filter((w) => w.is_owner) },
    {
      id: 'work',
      title: t('myWorkspaces.group.work', 'Where you work'),
      rows: workspaces.filter((w) => !w.is_owner && w.kind === 'member'),
    },
    {
      id: 'customer',
      title: t('myWorkspaces.group.customer', 'Where you’re a customer'),
      rows: workspaces.filter((w) => !w.is_owner && w.kind === 'customer'),
    },
  ].filter((group) => group.rows.length > 0);

  return (
    <div className="mx-auto max-w-4xl space-y-6" data-testid="my-workspaces">
      <AdminHeader
        title={t('myWorkspaces.title', 'My workspaces')}
        description={t('myWorkspaces.description', 'Every workspace you own, work in or use as a customer.')}
        action={
          canCreate ? (
            <Button asChild>
              <Link href="/workspaces/new">{t('myWorkspaces.create', 'Create workspace')}</Link>
            </Button>
          ) : undefined
        }
      />

      {error ? (
        <AreaError
          message={t('myWorkspaces.loadError', 'Your workspaces could not be loaded.')}
          retryLabel={t('myWorkspaces.retry', 'Try again')}
          onRetry={() => void refetch()}
        />
      ) : data === null ? (
        <div role="status" aria-label={t('myWorkspaces.loading', 'Loading your workspaces')} className="space-y-2">
          <Skeleton className="h-16 w-full rounded-card" />
          <Skeleton className="h-16 w-full rounded-card" />
        </div>
      ) : (
        <>
          <WaitingForYou offers={data.offers} invitations={data.invitations} onAnswered={() => void refetchSilent()} />
          {groups.length === 0 && (
            <EmptyFirstTime
              icon="tenant"
              title={t('myWorkspaces.empty.title', 'No workspaces yet')}
              description={t('myWorkspaces.empty.text', 'A workspace you create or join shows up here.')}
            />
          )}
          {groups.map((group) => (
            <section key={group.id} aria-labelledby={`my-workspaces-${group.id}`}>
              <h2 id={`my-workspaces-${group.id}`} className="mb-2 text-sm font-medium text-muted-foreground">
                {group.title}
              </h2>
              <ul className="divide-y divide-border overflow-hidden rounded-card border border-border bg-card">
                {group.rows.map((workspace) => (
                  <WorkspaceRow key={workspace.id} workspace={workspace} onLeave={() => void askToLeave(workspace)} />
                ))}
              </ul>
            </section>
          ))}
        </>
      )}
      {leaveDialogs}
    </div>
  );
}

function WorkspaceRow({ workspace, onLeave }: { workspace: MyWorkspace; onLeave: () => void }) {
  const t = useTranslation('common');
  const { user } = useAuth();
  const nameOf = useWorkspaceName();
  const planText = usePlanText();
  const { open, opening } = useOpenWorkspace();
  const name = nameOf(workspace);
  const plan = planText(workspace.plan);
  const here = user?.tenant_id === workspace.id;
  const isClosing = workspace.closes_at !== null;
  const deletedOn = useDateDisplay().date(workspace.closes_at);

  return (
    <li
      className="relative flex min-h-16 flex-wrap items-center gap-3 px-4 py-3 hover:bg-muted"
      data-testid={`my-workspace-${workspace.id}`}
    >
      <TenantLogo name={name} src={workspace.logo_url} darkSrc={workspace.logo_dark_url} size={36} showName={false} />
      <div className="min-w-0 flex-1 basis-48">
        <p className="flex flex-wrap items-center gap-2">
          {/* The whole row opens the workspace's page; Open sits above the link. */}
          <Link
            href={`${MY_WORKSPACES_HREF}/${workspace.id}`}
            className="min-w-0 font-medium break-words text-foreground outline-none after:absolute after:inset-0 focus-visible:after:ring-2 focus-visible:after:ring-ring focus-visible:after:ring-inset"
          >
            {name}
          </Link>
          {isClosing && (
            <Badge variant="destructive">
              {deletedOn === null
                ? t('myWorkspaces.closing.badgeShort', 'Closing')
                : t('myWorkspaces.closing.badge', 'Closing, deleted on {date}', { date: deletedOn })}
            </Badge>
          )}
          {here && <Badge variant="outline">{t('myWorkspaces.here', 'You’re here')}</Badge>}
        </p>
        <div className="flex flex-wrap gap-x-3 text-sm text-muted-foreground">
          <Handle handle={workspace.handle} />
          <span className="relative">
            <MyRole workspace={workspace} />
          </span>
        </div>
      </div>
      {workspace.kind !== 'customer' && (
        <div className="text-sm text-muted-foreground sm:text-end">
          {plan && <p>{plan}</p>}
          {workspace.staff_count !== null && (
            <p>{t('myWorkspaces.staff', 'Staff: {count}', { count: workspace.staff_count })}</p>
          )}
        </div>
      )}
      {(!isClosing || workspace.is_owner) && (
      <Button
        variant="outline"
        size="sm"
        className="relative"
        loading={opening === workspace.id}
        aria-label={t('myWorkspaces.openNamed', 'Open {workspace}', { workspace: name })}
        onClick={() => void open(workspace.id)}
      >
        {t('myWorkspaces.open', 'Open')}
      </Button>
      )}
      {!isClosing && (
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <Button
            variant="outline"
            size="icon-sm"
            className="relative"
            aria-label={t('myWorkspaces.more', 'More for {workspace}', { workspace: name })}
          >
            <Icon name="more" size={16} />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          <DropdownMenuItem onClick={onLeave}>{t('myWorkspaces.leave', 'Leave')}</DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
      )}
    </li>
  );
}
