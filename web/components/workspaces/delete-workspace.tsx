'use client';

/**
 * Deleting a workspace (WHIT-1368, design section 36, MW.6), on its owners'
 * page: what goes, what stands in the way, then the typed handle and an
 * identity check. It closes for 14 days, and any owner can keep it until then.
 */

import { useState } from 'react';
import { api } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { formatBytes, formatCount } from '@/lib/billing/usage';
import { refusalCode } from '@/lib/workspaces/my-workspaces';
import {
  ConfirmItsYouDialog,
  isIdentityCheckFailure,
  startIdentityCheck,
  useIdentityCheckProblem,
  useFreshSignInReturn,
  type IdentityCheck,
} from '@/components/security/confirm-its-you-dialog';
import type { components } from '@whity/api-client';
import { AreaError } from '@whity/ui/page-states';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Checkbox } from '@whity/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { Input } from '@whity/ui/input';
import { useDateDisplay } from '@whity/features/datetime';
import { useLocalName } from '@/components/crm/deal-bits';
import { useTranslation } from '@whity/features/i18n';

type Deletion = components['schemas']['WorkspaceDeletionState'];

/** Kept while the owner signs in again (see {@link useFreshSignInReturn}). */
interface Pending {
  action: 'delete';
  workspaceId: number;
  check: IdentityCheck;
  handle: string;
  without_copy: boolean;
}

/** Days until then, for a workspace that keeps dates off the screen. */
function daysLeft(at: string): number {
  return Math.max(1, Math.ceil((Date.parse(at) - Date.now()) / 86_400_000));
}

export function DeleteWorkspace({
  workspaceId,
  name,
  onChanged,
}: {
  workspaceId: number;
  name: string;
  onChanged: () => void;
}) {
  const t = useTranslation('common');
  const checkProblem = useIdentityCheckProblem();
  const { addToast } = useToast();
  const { data, error, refetch, refetchSilent } = useFetch<Deletion>(async () => {
    const { data: body, response } = await api.GET('/api/v1/me/workspaces/{workspaceId}/deletion', {
      params: { path: { workspaceId } },
      cache: 'no-store',
    });
    if (!response.ok || !body) throw new Error(`deletion ${response.status}`);
    return body.data;
  }, [workspaceId]);
  const [asking, setAsking] = useState(false);
  const [pending, setPending] = useState<Pending | null>(null);
  const signInOutcome = useFreshSignInReturn<Pending>(
    setPending,
    (kept) => kept.action === 'delete' && kept.workspaceId === workspaceId,
  );
  const [busy, setBusy] = useState(false);
  const [codeError, setCodeError] = useState<string | null>(null);

  const refused = (problem: unknown) => {
    setPending(null);
    setAsking(false);
    switch (refusalCode(problem)) {
      case 'already_closing':
        onChanged();
        return;
      case 'deletion_blocked':
        // Something began meanwhile: the card names it once it is read again.
        void refetchSilent();
        return;
      case 'billing_off':
        addToast(
          t('myWorkspaces.delete.billingOff', 'This workspace has a subscription, and payments are off here at the moment, so it can’t be stopped. Nothing changed. Ask whoever runs this installation.'),
          'error',
        );
        return;
      case 'billing_unavailable':
        addToast(
          t('myWorkspaces.delete.billing', 'The payment service did not answer, so nothing changed. Try again in a few minutes.'),
          'error',
        );
        return;
      default:
        addToast(checkProblem(problem) ?? t('myWorkspaces.error.generic', 'That didn’t work. Nothing changed. Try again in a minute.'), 'error');
    }
  };

  const ask = async (handle: string, withoutCopy: boolean) => {
    const body = { handle, without_copy: withoutCopy };
    setBusy(true);
    let problem: unknown = null;
    const started = await startIdentityCheck(async () => {
      const answer = await api.POST('/api/v1/me/workspaces/{workspaceId}/deletion/identity-check', {
        params: { path: { workspaceId } },
        body,
      });
      problem = answer.error;
      return answer;
    });
    setBusy(false);
    if ('error' in started) {
      refused(problem);
      return;
    }
    setAsking(false);
    setPending({ action: 'delete', workspaceId, check: started.check, ...body });
  };

  const confirm = async (code: string) => {
    if (pending === null) return;
    setBusy(true);
    setCodeError(null);
    try {
      const { error: problem, response } = await api.POST('/api/v1/me/workspaces/{workspaceId}/deletion', {
        params: { path: { workspaceId } },
        body: { handle: pending.handle, without_copy: pending.without_copy, code },
      });
      if (response.ok) {
        setPending(null);
        onChanged();
      } else if (isIdentityCheckFailure(problem)) {
        setCodeError(t('myWorkspaces.leave.wrongCode', 'That code is not right or has expired.'));
      } else {
        refused(problem);
      }
    } catch {
      refused(null);
    } finally {
      setBusy(false);
    }
  };

  if (error) {
    return (
      <AreaError
        message={t('myWorkspaces.delete.loadError', 'What deleting it takes could not be loaded.')}
        retryLabel={t('myWorkspaces.retry', 'Try again')}
        onRetry={() => void refetch()}
      />
    );
  }
  // Not offered here, or not known yet: an owner is not told of what they can't do.
  if (data === null || !data.available || data.closing !== null) return null;

  return (
    <Card data-testid="my-workspace-delete">
      <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-3">
        <div className="min-w-0 flex-1 basis-48 space-y-1">
          <CardTitle>{t('myWorkspaces.delete.card', 'Delete this workspace')}</CardTitle>
          <CardDescription>
            {t('myWorkspaces.delete.cardText', 'It closes for {days} days, then everything in it is deleted. Until then any owner can keep it.', {
              days: data.days,
            })}
          </CardDescription>
        </div>
        <Button
          variant="outline"
          className="border-destructive text-destructive"
          disabled={data.blocks.length > 0}
          onClick={() => setAsking(true)}
        >
          {t('myWorkspaces.delete', 'Delete')}
        </Button>
      </CardHeader>
      {data.blocks.length > 0 && (
        <CardContent className="space-y-1 text-sm">
          <Blocks blocks={data.blocks} />
        </CardContent>
      )}
      <Dialog open={asking} onOpenChange={(next) => !busy && setAsking(next)}>
        <DialogContent data-testid="delete-workspace">
          {asking && <DeleteForm name={name} deletion={data} busy={busy} onCancel={() => setAsking(false)} onAsk={ask} />}
        </DialogContent>
      </Dialog>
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
        onConfirm={(code) => void confirm(code)}
      />
    </Card>
  );
}

function Blocks({ blocks }: { blocks: Deletion['blocks'] }) {
  const t = useTranslation('common');
  const says: Record<Deletion['blocks'][number], string> = {
    platform: t('myWorkspaces.delete.block.platform', 'Other workspaces sell on the platform it runs. Remove them from it.'),
    payment: t('myWorkspaces.delete.block.payment', 'A customer’s payment is still in progress. Wait until it ends.'),
    refund: t('myWorkspaces.delete.block.refund', 'A refund is still in progress. Wait until it ends.'),
    tax_invoice: t('myWorkspaces.delete.block.taxInvoice', 'An invoice is on its way to the tax authority. Wait for the answer.'),
    renewal: t('myWorkspaces.delete.block.renewal', 'It has a paid subscription that {product} can’t end for you. Cancel it in billing first. An add-on has to reach the end of its paid period.'),
  };
  return (
    <>
      <p>{t('myWorkspaces.delete.blocked', 'You can delete it once this is done:')}</p>
      <ul className="list-disc space-y-1 ps-5" data-testid="delete-blocks">
        {blocks.map((block) => (
          <li key={block}>{says[block]}</li>
        ))}
      </ul>
    </>
  );
}

function DeleteForm({
  name,
  deletion,
  busy,
  onCancel,
  onAsk,
}: {
  name: string;
  deletion: Deletion;
  busy: boolean;
  onCancel: () => void;
  onAsk: (handle: string, withoutCopy: boolean) => Promise<void>;
}) {
  const t = useTranslation('common');
  const dates = useDateDisplay();
  const localName = useLocalName();
  const [typed, setTyped] = useState('');
  const [withoutCopy, setWithoutCopy] = useState(false);
  const { counts, bookings } = deletion;
  const plain = (text: string) => text.trim().replace(/^@/, '').toLowerCase();
  const isReady = plain(typed) === plain(deletion.type_to_confirm) && (deletion.has_copy || withoutCopy);

  const goes: [string, number][] = [
    [t('myWorkspaces.delete.count.members', 'Members'), counts.members],
    [t('myWorkspaces.delete.count.contacts', 'Contacts'), counts.contacts],
    [t('myWorkspaces.delete.count.documents', 'Documents'), counts.documents],
    [t('myWorkspaces.delete.count.conversations', 'Conversations'), counts.conversations],
    [t('myWorkspaces.delete.count.invoices', 'Invoices'), counts.invoices],
    [t('myWorkspaces.delete.count.bookings', 'Bookings to come'), counts.bookings],
  ];

  return (
    <form
      className="contents"
      onSubmit={(event) => {
        event.preventDefault();
        if (isReady && !busy) void onAsk(typed, withoutCopy);
      }}
    >
      <DialogHeader>
        <DialogTitle>{t('myWorkspaces.delete.title', 'Delete {workspace}?', { workspace: name })}</DialogTitle>
        <DialogDescription>
          {t(
            'myWorkspaces.delete.text',
            'It closes at once: only owners can open it, and nothing in it can change. After {days} days everything in it is deleted, and nobody can bring it back.',
            { days: deletion.days },
          )}
        </DialogDescription>
      </DialogHeader>
      <div className="space-y-4 text-sm">
        <dl className="grid grid-cols-2 gap-x-4 gap-y-1" data-testid="delete-counts">
          {goes
            .filter(([, count]) => count > 0)
            .map(([label, count]) => (
              <div key={label} className="flex justify-between gap-2">
                <dt className="text-muted-foreground">{label}</dt>
                <dd>{formatCount(count)}</dd>
              </div>
            ))}
          {counts.file_bytes > 0 && (
            <div className="flex justify-between gap-2">
              <dt className="text-muted-foreground">{t('myWorkspaces.delete.count.files', 'Files')}</dt>
              <dd>
                <bdi dir="ltr">{formatBytes(counts.file_bytes)}</bdi>
              </dd>
            </div>
          )}
        </dl>
        {bookings.count > 0 && (
          <div className="space-y-1" data-testid="delete-bookings">
            <p>
              {t('myWorkspaces.delete.bookings', 'Bookings in the next {days} days: {count}. They are yours to call off first.', {
                days: deletion.days,
                count: formatCount(bookings.count),
              })}
            </p>
            <ul className="max-h-40 list-disc space-y-1 overflow-y-auto ps-5">
              {bookings.first.map((b) => (
                <li key={b.id}>
                  {[dates.dateTime(b.starts_at), b.customer_name, localName(b.service_name)].filter(Boolean).join(t('roles.summary.separator', ', '))}
                </li>
              ))}
            </ul>
          </div>
        )}
        <ul className="list-disc space-y-1 ps-5">
          <li>{t('myWorkspaces.delete.law', 'You may have to keep your invoices and books by law. Download them first.')}</li>
          {deletion.plugins_without_copy.length > 0 && (
            <li>
              {t('myWorkspaces.delete.plugins', '“Download everything” does not hold the data of these plugins: {plugins}.', {
                plugins: deletion.plugins_without_copy.join(t('roles.summary.separator', ', ')),
              })}
            </li>
          )}
          {deletion.own_storage && (
            <li>{t('myWorkspaces.delete.ownStorage', 'Files in your own storage stay there. They are yours to keep or remove.')}</li>
          )}
          <li>
            {deletion.backup_days === null
              ? t('myWorkspaces.delete.backups', 'Backup copies may still hold this workspace until whoever runs this site deletes them.')
              : t('myWorkspaces.delete.backupsWithin', 'After that, backup copies are deleted within {days} days.', { days: deletion.backup_days })}
          </li>
        </ul>
        {!deletion.has_copy && (
          <label className="flex min-h-10 items-start gap-2">
            <Checkbox checked={withoutCopy} onCheckedChange={(v) => setWithoutCopy(v === true)} />
            <span>
              <span className="block text-foreground">{t('myWorkspaces.delete.noCopy', 'I don’t need a copy')}</span>
              <span className="block text-muted-foreground">
                {t('myWorkspaces.delete.noCopyHint', 'If you do, close this and use “Download everything” first.')}
              </span>
            </span>
          </label>
        )}
        <Input
          label={t('myWorkspaces.delete.type', 'Type {handle} to confirm', { handle: deletion.type_to_confirm })}
          value={typed}
          autoComplete="off"
          autoCapitalize="none"
          disabled={busy}
          onChange={(event) => setTyped(event.target.value)}
        />
      </div>
      <DialogFooter>
        <Button type="button" variant="outline" disabled={busy} onClick={onCancel}>
          {t('myWorkspaces.delete.cancel', 'Cancel')}
        </Button>
        <Button type="submit" variant="destructive" disabled={!isReady} loading={busy}>
          {t('myWorkspaces.delete.confirm', 'Delete workspace')}
        </Button>
      </DialogFooter>
    </form>
  );
}

/** In place of the forms while a workspace is closing. */
export function ClosingWorkspace({ workspaceId, name, onKept }: { workspaceId: number; name: string; onKept: () => void }) {
  const t = useTranslation('common');
  const { addToast } = useToast();
  const dates = useDateDisplay();
  const [busy, setBusy] = useState(false);
  const { data, error, refetch } = useFetch<Deletion>(async () => {
    const { data: body, response } = await api.GET('/api/v1/me/workspaces/{workspaceId}/deletion', {
      params: { path: { workspaceId } },
      cache: 'no-store',
    });
    if (!response.ok || !body) throw new Error(`deletion ${response.status}`);
    return body.data;
  }, [workspaceId]);

  const keep = async () => {
    setBusy(true);
    try {
      const { data: body, error: problem, response } = await api.DELETE('/api/v1/me/workspaces/{workspaceId}/deletion', {
        params: { path: { workspaceId } },
      });
      if (response.ok && body) {
        addToast(
          body.data.renewal === 'off'
            ? t('myWorkspaces.closing.keptUnpaid', '{workspace} is open again. Its subscription did not come back: subscribe again in billing.', { workspace: name })
            : t('myWorkspaces.closing.kept', '{workspace} is open again, with everything in it.', { workspace: name }),
          'success',
        );
        onKept();
      } else if (refusalCode(problem) === 'not_closing') {
        onKept();
      } else {
        addToast(t('myWorkspaces.closing.tooLate', 'It could not be kept. If its time is over, it is being deleted already.'), 'error');
      }
    } catch {
      addToast(t('myWorkspaces.error.generic', 'That didn’t work. Nothing changed. Try again in a minute.'), 'error');
    } finally {
      setBusy(false);
    }
  };

  if (error) {
    return (
      <AreaError
        message={t('myWorkspaces.closing.loadError', 'When it is deleted could not be loaded.')}
        retryLabel={t('myWorkspaces.retry', 'Try again')}
        onRetry={() => void refetch()}
      />
    );
  }
  const closing = data?.closing ?? null;
  if (closing === null) return null;
  const date = dates.date(closing.purge_at);

  return (
    <Card className="border-dashed" data-testid="my-workspace-closing">
      <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-3">
        <div className="min-w-0 flex-1 basis-48 space-y-1">
          <CardTitle>
            {closing.is_late
              ? t('myWorkspaces.closing.late', 'This workspace is about to be deleted')
              : date === null
                ? t('myWorkspaces.closing.titleDays', 'Days until this workspace is deleted: {days}', { days: daysLeft(closing.purge_at) })
                : t('myWorkspaces.closing.title', 'This workspace will be deleted on {date}', { date })}
          </CardTitle>
          <CardDescription>
            {closing.requested_by === null
              ? t('myWorkspaces.closing.text', 'Only owners can open it, and nothing in it can change. Keep it, and everything is as it was.')
              : t('myWorkspaces.closing.textBy', '{person} asked for it. Only owners can open it, and nothing in it can change. Keep it, and everything is as it was.', {
                  person: closing.requested_by,
                })}
          </CardDescription>
          {closing.is_late && (
            <CardDescription>
              {closing.waits_for_subscription
                ? t('myWorkspaces.closing.lateSubscription', 'Its time is over, but its subscription has to end first, so that you aren’t charged for a workspace that is gone. Payments are off here at the moment: ask whoever runs this installation. You can still keep the workspace.')
                : t('myWorkspaces.closing.lateText', 'Its time is over, but something still has to end first. You can still keep it.')}
            </CardDescription>
          )}
        </div>
        <Button loading={busy} onClick={() => void keep()}>
          {t('myWorkspaces.closing.keep', 'Keep the workspace')}
        </Button>
      </CardHeader>
    </Card>
  );
}
