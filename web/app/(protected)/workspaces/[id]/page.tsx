'use client';

/**
 * One of my workspaces (WHIT-1365, design section 36, MW.3 and MW.9), without
 * switching into it. Owners rename it, change its handle and look after who
 * owns it; whoever may invite there invites; everyone sees their own role and
 * whom to ask. A workspace that isn't mine reads the same as one that doesn't
 * exist.
 *
 * No card of its own yet: a section 21 record page, with the Owners card of
 * Settings › Owners.
 */

import { useState } from 'react';
import Link from 'next/link';
import { useParams, useRouter } from 'next/navigation';
import { api } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { fetchMyWorkspace, MY_WORKSPACES_HREF, type MyWorkspace } from '@/lib/workspaces/my-workspaces';
import { AdminHeader } from '@/components/admin/admin-header';
import { InviteLinkDialog, InviteModal, useReportDelivery, type InvitationDelivery } from '@/components/invitations/invite-dialogs';
import { ClosingWorkspace, DeleteWorkspace } from '@/components/workspaces/delete-workspace';
import { DownloadEverything } from '@/components/workspaces/download-everything';
import { useLeaveWorkspace } from '@/components/workspaces/leave-workspace';
import { WorkspaceNameCard } from '@/components/workspaces/workspace-name-card';
import { WorkspaceOwners } from '@/components/workspaces/workspace-owners';
import { Handle, MyRole, useOpenWorkspace, usePlanText, useWorkspaceName } from '@/components/workspaces/workspace-words';
import { AreaError } from '@whity/ui/page-states';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Skeleton } from '@whity/ui/skeleton';
import { useRoleWords } from '@/hooks/useRoleWords';
import { useTranslation } from '@whity/features/i18n';


export default function MyWorkspacePage() {
  const t = useTranslation('common');
  const params = useParams<{ id: string }>();
  const id = /^[1-9]\d*$/.test(params.id) ? Number(params.id) : null;
  const [saved, setSaved] = useState<MyWorkspace | null>(null);
  // `{ workspace: null }` is "not yours, or no such workspace"; null is still loading.
  const { data, error, refetch, refetchSilent } = useFetch<{ workspace: MyWorkspace | null }>(async () => {
    const workspace = id === null ? null : await fetchMyWorkspace(id);
    setSaved(null);
    return { workspace };
  }, [id]);

  const back = (
    <Link href={MY_WORKSPACES_HREF} className="underline-offset-4 hover:underline">
      {t('myWorkspaces.title', 'My workspaces')}
    </Link>
  );

  if (error) {
    return (
      <div className="mx-auto max-w-3xl space-y-4">
        {back}
        <AreaError
          message={t('myWorkspaces.one.loadError', 'This workspace could not be loaded.')}
          retryLabel={t('myWorkspaces.retry', 'Try again')}
          onRetry={() => void refetch()}
        />
      </div>
    );
  }
  if (data === null) {
    return (
      <div className="mx-auto max-w-3xl space-y-4" role="status" aria-label={t('myWorkspaces.one.loading', 'Loading the workspace')}>
        <Skeleton className="h-16 w-full rounded-card" />
        <Skeleton className="h-56 w-full rounded-card" />
      </div>
    );
  }
  const workspace = saved ?? data.workspace;
  if (workspace === null) {
    return (
      <div className="mx-auto max-w-3xl space-y-4" data-testid="my-workspace-missing">
        {back}
        <Alert>
          <AlertDescription>
            {t('myWorkspaces.one.missing', 'This isn’t one of your workspaces, or it no longer exists.')}
          </AlertDescription>
        </Alert>
      </div>
    );
  }

  return <WorkspacePage workspace={workspace} back={back} onSaved={setSaved} onChanged={() => void refetchSilent()} />;
}

function WorkspacePage({
  workspace,
  back,
  onSaved,
  onChanged,
}: {
  workspace: MyWorkspace;
  back: React.ReactNode;
  onSaved: (workspace: MyWorkspace) => void;
  onChanged: () => void;
}) {
  const t = useTranslation('common');
  const nameOf = useWorkspaceName();
  const planText = usePlanText();
  const { open, opening } = useOpenWorkspace();
  const router = useRouter();
  const { ask: askToLeave, asking, dialogs: leaveDialogs } = useLeaveWorkspace(() => router.push(MY_WORKSPACES_HREF));
  const roleWords = useRoleWords();
  const [inviting, setInviting] = useState(false);
  const [handOver, setHandOver] = useState<InvitationDelivery | null>(null);
  const reportDelivery = useReportDelivery(setHandOver);
  const name = nameOf(workspace);
  const plan = planText(workspace.plan);
  const isClosing = workspace.closes_at !== null;

  return (
    <div className="mx-auto max-w-3xl space-y-6" data-testid="my-workspace">
      <AdminHeader
        title={name}
        breadcrumb={back}
        action={
          <>
            {workspace.can_invite && !isClosing && (
              <Button variant="outline" onClick={() => setInviting(true)}>
                {t('myWorkspaces.invite', 'Invite people')}
              </Button>
            )}
            {(!isClosing || workspace.is_owner) && (
              <Button variant={isClosing ? 'outline' : 'default'} loading={opening !== null} onClick={() => void open(workspace.id)}>
                {t('myWorkspaces.open', 'Open')}
              </Button>
            )}
          </>
        }
      />

      {isClosing && workspace.is_owner && <ClosingWorkspace workspaceId={workspace.id} name={name} onKept={onChanged} />}
      {isClosing && !workspace.is_owner && (
        <Alert data-testid="my-workspace-closed">
          <AlertDescription>
            {t('myWorkspaces.closing.member', 'This workspace is closed and will be deleted. If you still need something from it, ask its owners.')}
          </AlertDescription>
        </Alert>
      )}

      {/* What it is to me, for everyone; owners get the forms below as well. */}
      <Card>
        <CardContent>
          <dl className="grid gap-4 text-sm sm:grid-cols-2" data-testid="my-workspace-facts">
            <Fact label={t('myWorkspaces.handle.label', 'Handle')}>
              <Handle handle={workspace.handle} />
            </Fact>
            <Fact label={t('myWorkspaces.role.label', 'Your role')}>
              <MyRole workspace={workspace} />
            </Fact>
            {!workspace.is_owner && workspace.owners.length > 0 && (
              <Fact label={t('myWorkspaces.owners.label', 'Owners')}>
                {workspace.owners.map((o) => o.name).join(t('roles.summary.separator', ', '))}
              </Fact>
            )}
            {workspace.staff_count !== null && (
              <Fact label={t('myWorkspaces.staff.label', 'Staff')}>{workspace.staff_count}</Fact>
            )}
          </dl>
        </CardContent>
      </Card>

      {workspace.is_owner && (
        <>
          {!isClosing && (
            <>
              <WorkspaceNameCard key={workspace.id} workspace={workspace} onSaved={onSaved} />
              <WorkspaceOwners workspaceId={workspace.id} onOwnershipChanged={onChanged} />
            </>
          )}
          {plan && (
            <Card data-testid="my-workspace-plan">
              <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-3">
                <div className="space-y-1">
                  <CardTitle>{t('myWorkspaces.plan.title', 'Plan')}</CardTitle>
                  <CardDescription>{plan}</CardDescription>
                </div>
                <Button variant="outline" disabled={opening !== null} onClick={() => void open(workspace.id, '/billing')}>
                  {t('myWorkspaces.plan.open', 'Open billing')}
                </Button>
              </CardHeader>
            </Card>
          )}
          <DownloadEverything key={`export-${workspace.id}`} workspaceId={workspace.id} />
        </>
      )}

      {!isClosing && (
      <Card data-testid="my-workspace-leave">
        <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-3">
          <div className="min-w-0 flex-1 basis-48 space-y-1">
            <CardTitle>{t('myWorkspaces.leave.card', 'Leave this workspace')}</CardTitle>
            <CardDescription>
              {workspace.is_owner && workspace.owners.length <= 1
                ? t('myWorkspaces.leave.lastOwner', 'You’re the only owner. Hand the workspace over first, then you can leave.')
                : t('myWorkspaces.leave.cardText', 'You lose access. What you made there stays, under your name.')}
            </CardDescription>
          </div>
          <Button
            variant="outline"
            className="text-destructive"
            loading={asking !== null}
            onClick={() => void askToLeave(workspace)}
          >
            {t('myWorkspaces.leave', 'Leave')}
          </Button>
        </CardHeader>
      </Card>
      )}
      {workspace.is_owner && !isClosing && <DeleteWorkspace key={`delete-${workspace.id}`} workspaceId={workspace.id} name={name} onChanged={onChanged} />}
      {leaveDialogs}

      <InviteModal
        isOpen={inviting}
        onOpenChange={setInviting}
        workspaceName={name}
        places={workspace.invite_places}
        roleOptions={(workspace.invite_roles ?? []).map((role) => ({ value: role.name, label: roleWords(role.name) }))}
        send={(body) =>
          api.POST('/api/v1/me/workspaces/{workspaceId}/invitations', {
            params: { path: { workspaceId: workspace.id } },
            body,
          })
        }
        check={(emails) =>
          api.POST('/api/v1/me/workspaces/{workspaceId}/invitations/check', {
            params: { path: { workspaceId: workspace.id } },
            body: { emails },
          })
        }
        onSuccess={(sent) => {
          setInviting(false);
          reportDelivery(sent, t('myWorkspaces.invited', 'An invitation was sent to {email}.', { email: sent.email }));
        }}
      />
      <InviteLinkDialog invitation={handOver} onClose={() => setHandOver(null)} />
    </div>
  );
}

function Fact({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="space-y-1">
      <dt className="text-muted-foreground">{label}</dt>
      <dd className="break-words text-foreground">{children}</dd>
    </div>
  );
}
