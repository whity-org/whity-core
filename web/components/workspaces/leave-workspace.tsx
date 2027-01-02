'use client';

/**
 * Leaving a workspace (WHIT-1366, design section 36, MW.4): the dialog that
 * says what the person still holds there, then leaves. An owner confirms it's
 * them first; the last owner is told why they stay.
 *
 * Confirmed by how undoable it is (section 21): only a new invitation brings
 * them back, so a plain dialog with the verb in red outline, nothing to type.
 */

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { api } from '@/lib/api/client';
import { useAuth } from '@/lib/auth-context';
import { useHomePath } from '@/lib/branding-context';
import { useNavigation } from '@/lib/navigation-context';
import { useToast } from '@/lib/toast-context';
import { refusalCode, type MyWorkspace } from '@/lib/workspaces/my-workspaces';
import { rememberLeftWorkspace } from '@/lib/workspaces/left-workspace';
import { useWorkspaceName } from '@/components/workspaces/workspace-words';
import {
  ConfirmItsYouDialog,
  isIdentityCheckFailure,
  startIdentityCheck,
  useIdentityCheckProblem,
  useFreshSignInReturn,
  type IdentityCheck,
} from '@/components/security/confirm-its-you-dialog';
import type { components } from '@whity/api-client';
import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@whity/ui/alert-dialog';
import { Button } from '@whity/ui/button';
import { useTranslation } from '@whity/features/i18n';

type Held = components['schemas']['WorkspaceLeavePreviewResponse']['data'];

/** The workspace being left; the name is kept for the trip to sign in again. */
interface Leaving {
  id: number;
  name: string;
}

/** Kept while the owner signs in again (see {@link useFreshSignInReturn}). */
interface Pending {
  action: 'leave';
  workspace: Leaving;
  check: IdentityCheck;
}

/** `onLeft` runs when the person left a workspace their session isn't in. */
export function useLeaveWorkspace(onLeft: () => void): {
  ask: (workspace: MyWorkspace) => Promise<void>;
  asking: number | null;
  dialogs: React.ReactNode;
} {
  const t = useTranslation('common');
  const checkProblem = useIdentityCheckProblem();
  const nameOf = useWorkspaceName();
  const { addToast } = useToast();
  const { sessionChanged, refreshAuth, logout } = useAuth();
  const { refresh: refreshNav } = useNavigation();
  const homePath = useHomePath();
  const router = useRouter();
  const [asking, setAsking] = useState<number | null>(null);
  const [open, setOpen] = useState<{ workspace: Leaving; held: Held } | null>(null);
  const [pending, setPending] = useState<Pending | null>(null);
  const signInOutcome = useFreshSignInReturn<Pending>(setPending, (kept) => kept.action === 'leave');
  const [busy, setBusy] = useState(false);
  const [codeError, setCodeError] = useState<string | null>(null);

  const failed = t('myWorkspaces.error.generic', 'That didn’t work. Nothing changed. Try again in a minute.');
  const why = (code: string | null | undefined, fallback: string): string => {
    switch (code) {
      case 'last_owner':
        return t('myWorkspaces.leave.lastOwner', 'You’re the only owner. Hand the workspace over first, then you can leave.');
      case 'last_admin':
        return t('myWorkspaces.leave.lastAdmin', 'You’re the only admin. Make someone else an admin first, then you can leave.');
      default:
        return fallback;
    }
  };

  const ask = async (workspace: MyWorkspace) => {
    setAsking(workspace.id);
    try {
      const { data, response } = await api.GET('/api/v1/me/workspaces/{workspaceId}/leave', {
        params: { path: { workspaceId: workspace.id } },
        cache: 'no-store',
      });
      if (!response.ok || !data) {
        addToast(failed, 'error');
        return;
      }
      setOpen({ workspace: { id: workspace.id, name: nameOf(workspace) }, held: data.data });
    } catch {
      addToast(failed, 'error');
    } finally {
      setAsking(null);
    }
  };

  const leave = async (workspace: Leaving, code?: string) => {
    setBusy(true);
    setCodeError(null);
    try {
      const { data, error, response } = await api.POST('/api/v1/me/workspaces/{workspaceId}/leave', {
        params: { path: { workspaceId: workspace.id } },
        body: code === undefined ? {} : { code },
      });
      if (!response.ok || !data) {
        if (isIdentityCheckFailure(error)) {
          setCodeError(t('myWorkspaces.leave.wrongCode', 'That code is not right or has expired.'));
          return;
        }
        setPending(null);
        setOpen(null);
        addToast(why(refusalCode(error), failed), 'error');
        return;
      }
      const result = data.data;
      setPending(null);
      setOpen(null);
      if (result.signed_out) {
        // No workspace left: start one or wait for an invitation, else sign in.
        if (!result.welcome) rememberLeftWorkspace(workspace.name);
        await logout({ sessionOver: true });
        window.location.assign(result.welcome ? '/welcome' : '/login');
        return;
      }
      addToast(t('myWorkspaces.leave.done', 'You left {workspace}.', { workspace: workspace.name }), 'success');
      if (result.moved_to !== null) {
        // The session is in the next workspace already; the app follows it there.
        await refreshAuth();
        await refreshNav().catch(() => undefined);
        router.push(homePath);
        return;
      }
      await sessionChanged({ here: false });
      onLeft();
    } catch {
      addToast(failed, 'error');
    } finally {
      setBusy(false);
    }
  };

  const confirm = async () => {
    if (open === null) return;
    if (!open.held.is_owner) {
      await leave(open.workspace);
      return;
    }
    const { workspace } = open;
    setBusy(true);
    const started = await startIdentityCheck(() =>
      api.POST('/api/v1/me/workspaces/{workspaceId}/leave/identity-check', {
        params: { path: { workspaceId: workspace.id } },
      }),
    );
    setBusy(false);
    if ('error' in started) {
      addToast(checkProblem(started.body) ?? failed, 'error');
      return;
    }
    setOpen(null);
    setPending({ action: 'leave', workspace, check: started.check });
  };

  const held = open?.held;
  const blocked = held?.blocked ?? null;
  const name = open?.workspace.name ?? '';

  const dialogs = (
    <>
      <AlertDialog open={open !== null} onOpenChange={(next) => !next && !busy && setOpen(null)}>
        <AlertDialogContent data-testid="leave-workspace">
          <AlertDialogHeader>
            <AlertDialogTitle>
              {blocked === null
                ? t('myWorkspaces.leave.title', 'Leave {workspace}?', { workspace: name })
                : t('myWorkspaces.leave.cannot', 'You can’t leave {workspace} yet', { workspace: name })}
            </AlertDialogTitle>
            <AlertDialogDescription>
              {blocked === null
                ? t('myWorkspaces.leave.text', 'You lose access at once, and your keys and connected apps there end. The documents, messages and bookings you made stay. Only a new invitation lets you in again, and your keys and connected apps don’t come back.')
                : why(blocked, failed)}
            </AlertDialogDescription>
          </AlertDialogHeader>
          {held && blocked === null && (held.conversations > 0 || held.bookings > 0 || held.agents > 0 || held.is_owner) && (
            <ul className="list-disc space-y-1 ps-5 text-sm text-foreground" data-testid="leave-workspace-held">
              {held.is_owner && (
                <li>{t('myWorkspaces.leave.owner', 'You stop being an owner. The other owners carry on. You confirm it’s you first.')}</li>
              )}
              {held.conversations > 0 && (
                <li>
                  {t('myWorkspaces.leave.conversations', 'Conversations assigned to you: {count}. They become unassigned and the admins are told.', {
                    count: held.conversations,
                  })}
                </li>
              )}
              {held.bookings > 0 && (
                <li>
                  {t('myWorkspaces.leave.bookings', 'Your upcoming bookings: {count}. None is cancelled. They stay under your name until an admin gives them to someone else, and the admins are told.', {
                    count: held.bookings,
                  })}
                </li>
              )}
              {held.agents > 0 && (
                <li>{t('myWorkspaces.leave.agents', 'Agents working for you there: {count}. They stop working for you.', { count: held.agents })}</li>
              )}
            </ul>
          )}
          <AlertDialogFooter>
            <AlertDialogCancel disabled={busy}>
              {blocked === null ? t('myWorkspaces.leave.stay', 'Stay') : t('myWorkspaces.leave.close', 'Close')}
            </AlertDialogCancel>
            {blocked === null && (
              <Button
                variant="outline"
                className="border-destructive text-destructive"
                loading={busy}
                onClick={() => void confirm()}
              >
                {t('myWorkspaces.leave.confirm', 'Leave {workspace}', { workspace: name })}
              </Button>
            )}
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
      <ConfirmItsYouDialog
        check={pending?.check ?? null}
        busy={busy}
        error={codeError}
        resume={pending}
        signInOutcome={signInOutcome}
        onCancel={() => {
          setPending(null);
          setCodeError(null);
        }}
        onClearError={() => setCodeError(null)}
        onConfirm={(code) => pending && void leave(pending.workspace, code)}
      />
    </>
  );

  return { ask, asking, dialogs };
}
