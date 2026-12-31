'use client';

/**
 * Visit records on a role's page (WHIT-1778, AP.21). No role can read them
 * until an administrator says so here, and the administrator needn't be able
 * to read them. So it is not a tick among the others: it says what it opens,
 * asks for "Confirm it's you", and is always in the audit log. Taking it away
 * is the ordinary tick above.
 *
 * Shows nothing to somebody who can't do this; the server decides.
 */

import { useEffect, useState } from 'react';
import type { components } from '@whity/api-client';
import type { RoleAccessPanelProps } from '@whity/features/roles';
import { useTranslation } from '@whity/features/i18n';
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
import {
  ConfirmItsYouDialog,
  isIdentityCheckFailure,
  startIdentityCheck,
  useIdentityCheckProblem,
  useFreshSignInReturn,
  type IdentityCheck,
} from '@/components/security/confirm-its-you-dialog';
import { AddVisitReaders } from '@/components/roles/add-visit-readers';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';

type Given = components['schemas']['GivenPermissionsResponse']['data'];

const VISIT_NOTES = 'calendar:visit_notes';

/** Kept while the person signs in again (see {@link useFreshSignInReturn}). */
interface Pending {
  action: 'give-visit-notes';
  roleId: number;
  check: IdentityCheck;
}

export function GivenPermissions({ roleId, permissions, onGiven, onPeopleAdded }: RoleAccessPanelProps) {
  const t = useTranslation('admin');
  const checkProblem = useIdentityCheckProblem();
  const { addToast } = useToast();
  const [answer, setAnswer] = useState<{ roleId: number; data: Given } | null>(null);
  const [asking, setAsking] = useState(false);
  const [pending, setPending] = useState<Pending | null>(null);
  const signInOutcome = useFreshSignInReturn<Pending>(
    setPending,
    (kept) => kept.action === 'give-visit-notes' && kept.roleId === roleId
  );
  const [busy, setBusy] = useState(false);
  const [codeError, setCodeError] = useState<string | null>(null);
  const ticked = permissions.includes(VISIT_NOTES);

  // Asked again when the tick changes: taken away above, it can be given here again.
  useEffect(() => {
    let live = true;
    api
      .GET('/api/v1/roles/{id}/given-permissions', { params: { path: { id: roleId } }, cache: 'no-store' })
      .then(({ data, response }) => {
        if (live) setAnswer(response.ok && data ? { roleId, data: data.data } : null);
      })
      .catch(() => live && setAnswer(null));
    return () => {
      live = false;
    };
  }, [roleId, ticked]);

  const given = answer?.roleId === roleId ? answer.data : null;
  const visitNotes = given?.permissions.find((permission) => permission.name === VISIT_NOTES);
  if (!given || !visitNotes) return null;

  const failed = t('roles.visitRecords.failed', 'That didn’t work. Nothing changed. Try again in a minute.');
  const opens = t(
    'roles.visitRecords.opens',
    'Whoever has this role can read visit notes, forms and files, and add to them.'
  );
  const yours = t('roles.visitRecords.yours', 'This is one of your own roles, so you can read them too.');

  const start = async () => {
    setBusy(true);
    const started = await startIdentityCheck(() =>
      api.POST('/api/v1/roles/{id}/given-permissions/identity-check', {
        params: { path: { id: roleId } },
        body: { permission: VISIT_NOTES },
      })
    );
    setBusy(false);
    setAsking(false);
    if ('error' in started) {
      addToast(checkProblem(started.body) ?? failed, 'error');
      return;
    }
    setCodeError(null);
    setPending({ action: 'give-visit-notes', roleId, check: started.check });
  };

  const give = async (code: string) => {
    setBusy(true);
    setCodeError(null);
    try {
      const { data, error, response } = await api.POST('/api/v1/roles/{id}/given-permissions', {
        params: { path: { id: roleId } },
        body: { permission: VISIT_NOTES, code },
      });
      if (!response.ok || !data) {
        if (isIdentityCheckFailure(error)) {
          setCodeError(t('roles.visitRecords.wrongCode', 'That code is not right or has expired.'));
          return;
        }
        setPending(null);
        addToast(checkProblem(error) ?? failed, 'error');
        return;
      }
      setPending(null);
      setAnswer({ roleId, data: data.data });
      onGiven(VISIT_NOTES);
      addToast(t('roles.visitRecords.done', 'This role can now read visit records.'), 'success');
    } catch {
      addToast(failed, 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <section
      aria-labelledby="role-visit-records"
      className="flex flex-col gap-4 rounded-lg border border-border p-4 sm:flex-row sm:items-center sm:justify-between"
      data-testid="role-visit-records"
    >
      <div className="space-y-1">
        <h2 id="role-visit-records" className="text-sm font-medium text-foreground">
          {t('roles.visitRecords.title', 'Visit records')}
        </h2>
        <p className="text-sm text-muted-foreground">
          {opens}
          {given.yours ? ` ${yours}` : ''}
        </p>
        {visitNotes.has ? (
          <p className="text-sm text-foreground">
            {ticked
              ? t('roles.visitRecords.on', 'Allowed. To stop it, untick it in the table above and save. That needs a computer.')
              : t('roles.visitRecords.inherited', 'Allowed, through the role this one builds on.')}
          </p>
        ) : given.private ? (
          <p className="text-sm text-foreground">
            {t(
              'roles.visitRecords.private',
              'Not possible here: this role, or one that builds on it, is for people who don’t work in this workspace.'
            )}
          </p>
        ) : null}
      </div>
      {!visitNotes.has && !given.private && (
        <Button variant="outline" className="min-h-12 shrink-0 sm:min-h-10" onClick={() => setAsking(true)}>
          {t('roles.visitRecords.allow', 'Allow visit records')}
        </Button>
      )}
      {visitNotes.has && <AddVisitReaders roleId={roleId} onAdded={onPeopleAdded} />}
      <AlertDialog open={asking} onOpenChange={(open) => !open && !busy && setAsking(false)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t('roles.visitRecords.ask', 'Let this role read visit records?')}</AlertDialogTitle>
            <AlertDialogDescription>
              {opens}
              {given.yours ? ` ${yours}` : ''}{' '}
              {t('roles.visitRecords.recorded', 'You confirm it’s you first, and it is written in the audit log with your name.')}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={busy}>{t('roles.visitRecords.cancel', 'Cancel')}</AlertDialogCancel>
            <Button loading={busy} onClick={() => void start()}>
              {t('roles.visitRecords.continue', 'Continue')}
            </Button>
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
        onConfirm={(code) => void give(code)}
      />
    </section>
  );
}
