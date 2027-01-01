'use client';

/**
 * Putting people in a role that reads visit records (WHIT-1780): people who
 * work here, or one address to invite. It says what they will be able to read,
 * and "Confirm it's you" is for exactly the people chosen. The ordinary ways to
 * give a role refuse this one to somebody who can't read the records.
 */

import { useState } from 'react';
import { useTranslation } from '@whity/features/i18n';
import { AudiencePeoplePicker, type AudiencePersonOption } from '@whity/ui/audience-people-picker';
import { Button } from '@whity/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@whity/ui/dialog';
import { Input } from '@whity/ui/input';
import {
  ConfirmItsYouDialog,
  isIdentityCheckFailure,
  startIdentityCheck,
  useIdentityCheckProblem,
  useFreshSignInReturn,
  type IdentityCheck,
} from '@/components/security/confirm-its-you-dialog';
import { InviteLinkDialog, useReportDelivery, type InvitationDelivery } from '@/components/invitations/invite-dialogs';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { fetchAllPagesTyped } from '@/lib/api/fetch-all-pages';
import { useToast } from '@/lib/toast-context';

type Who = { profile_ids: number[] } | { email: string };

/** Kept while the person signs in again (see {@link useFreshSignInReturn}). */
interface Pending {
  action: 'add-visit-readers';
  roleId: number;
  who: Who;
  check: IdentityCheck;
}

interface PersonRow {
  id: number;
  name: string;
  email?: string | null;
  kind?: 'member' | 'customer';
}

export function AddVisitReaders({ roleId, onAdded }: { roleId: number; onAdded: () => void }) {
  const t = useTranslation('admin');
  const checkProblem = useIdentityCheckProblem();
  const { addToast } = useToast();
  const [open, setOpen] = useState(false);
  const [chosen, setChosen] = useState<number[]>([]);
  const [email, setEmail] = useState('');
  const [problem, setProblem] = useState<string | null>(null);
  const [pending, setPending] = useState<Pending | null>(null);
  const signInOutcome = useFreshSignInReturn<Pending>(
    setPending,
    (kept) => kept.action === 'add-visit-readers' && kept.roleId === roleId
  );
  const [busy, setBusy] = useState(false);
  const [codeError, setCodeError] = useState<string | null>(null);
  const [toPassOn, setToPassOn] = useState<InvitationDelivery | null>(null);
  const reportDelivery = useReportDelivery(setToPassOn);

  const { data: people } = useFetch<{ items: AudiencePersonOption[]; complete: boolean } | null>(async () => {
    if (!open) return null;
    const all = await fetchAllPagesTyped<PersonRow>(
      (query) => api.GET('/api/v1/users', { params: { query } }) as never
    );
    return {
      items: all.items
        .filter((person) => person.kind !== 'customer')
        .map((person) => ({
          id: person.id,
          name: person.name !== '' ? person.name : (person.email ?? String(person.id)),
          secondary: person.email ?? null,
        })),
      complete: all.complete,
    };
  }, [open]);

  const why = (error: unknown): string => {
    const check = checkProblem(error);
    if (check !== null) return check;
    const details = (error as { details?: { code?: string; reason?: string } } | null)?.details;
    switch (details?.code ?? details?.reason) {
      case 'not_staff':
        return t('roles.visitReaders.notStaff', 'Only people who work in this workspace can be added. Choose others, or invite them by email.');
      case 'who':
        return t('roles.visitReaders.who', 'Choose at least one person, or write one email address.');
      case 'seat_limit':
        return t('roles.visitReaders.seats', 'The plan has no staff place left. Move to a larger plan on Billing first.');
      case 'exceeds_your_access':
        return t('roles.visitReaders.more', 'This role can also do things you can’t do yourself. Ask somebody who can to add people.');
      default:
        return t('roles.visitReaders.failed', 'That didn’t work. Nobody was added. Somebody invited may be here already: then choose them from the list.');
    }
  };

  const close = () => {
    setOpen(false);
    setChosen([]);
    setEmail('');
    setProblem(null);
  };

  const start = async () => {
    const who: Who = email.trim() !== '' ? { email: email.trim() } : { profile_ids: chosen };
    setBusy(true);
    setProblem(null);
    let refusal: unknown = null;
    const started = await startIdentityCheck(async () => {
      const answer = await api.POST('/api/v1/roles/{id}/given-permissions/people/identity-check', {
        params: { path: { id: roleId } },
        body: who,
      });
      refusal = answer.error;
      return answer;
    });
    setBusy(false);
    if ('error' in started) {
      setProblem(why(refusal));
      return;
    }
    close();
    setCodeError(null);
    setPending({ action: 'add-visit-readers', roleId, who, check: started.check });
  };

  const add = async (who: Who, code: string) => {
    setBusy(true);
    setCodeError(null);
    try {
      const { data, error, response } = await api.POST('/api/v1/roles/{id}/given-permissions/people', {
        params: { path: { id: roleId } },
        body: { ...who, code },
      });
      if (!response.ok || !data) {
        if (isIdentityCheckFailure(error)) {
          setCodeError(t('roles.visitRecords.wrongCode', 'That code is not right or has expired.'));
          return;
        }
        setPending(null);
        addToast(why(error), 'error');
        return;
      }
      setPending(null);
      if ('email' in who) {
        reportDelivery(
          { email: who.email, delivery: data.data.delivery ?? 'failed', link: data.data.link ?? undefined },
          t('roles.visitReaders.invited', 'Invitation sent to {email}.', { email: who.email })
        );
      } else {
        addToast(t('roles.visitReaders.added', 'They can read visit records now.'), 'success');
      }
      onAdded();
    } catch {
      addToast(why(null), 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <>
      <Button variant="outline" className="min-h-12 shrink-0 sm:min-h-10" onClick={() => setOpen(true)}>
        {t('roles.visitReaders.button', 'Add people')}
      </Button>
      <Dialog open={open} onOpenChange={(next) => !next && !busy && close()}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t('roles.visitReaders.title', 'Who may read visit records?')}</DialogTitle>
            <DialogDescription>
              {t(
                'roles.visitReaders.opens',
                'Everyone you add will be able to read the visit notes, forms and files of every customer in this workspace, and add to them. They keep the role they have now. You confirm it’s you first, and the audit log says who you added.'
              )}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-4">
            <div className="space-y-1">
              <span className="text-sm font-medium text-foreground">{t('roles.visitReaders.people', 'People who work here')}</span>
              {people ? (
                <AudiencePeoplePicker
                  id="visit-readers"
                  people={people.items}
                  value={chosen}
                  onChange={setChosen}
                  disabled={busy || email.trim() !== ''}
                  incompleteReason={
                    people.complete ? null : t('roles.visitReaders.partial', 'Only some people could be loaded, so this list may be incomplete.')
                  }
                  searchPlaceholder={t('roles.visitReaders.search', 'Search by name')}
                  emptyLabel={t('roles.visitReaders.nobody', 'Nobody to choose.')}
                  nothingSelectedLabel={t('roles.visitReaders.none', 'Nobody chosen yet.')}
                  noMatchesLabel={t('roles.visitReaders.noMatches', 'Nobody matches that.')}
                  moreMatchesLabel={(shown, total) =>
                    t('roles.visitReaders.moreMatches', 'Showing {shown} of {total}. Keep typing to find the rest.', { shown, total })
                  }
                  removeLabel={(name) => t('roles.visitReaders.remove', 'Remove {name}', { name })}
                />
              ) : (
                <p className="text-sm text-muted-foreground">{t('roles.visitReaders.loading', 'Loading…')}</p>
              )}
            </div>
            <div className="space-y-1">
              <label htmlFor="visit-readers-email" className="text-sm font-medium text-foreground">
                {t('roles.visitReaders.email', 'Or invite somebody by email')}
              </label>
              <Input
                id="visit-readers-email"
                type="email"
                dir="ltr"
                className="text-start"
                value={email}
                disabled={busy || chosen.length > 0}
                onChange={(event) => setEmail(event.target.value)}
              />
            </div>
            {problem !== null && (
              <p role="alert" className="text-sm text-destructive">
                {problem}
              </p>
            )}
          </div>
          <DialogFooter>
            <Button variant="outline" disabled={busy} onClick={close}>
              {t('roles.visitRecords.cancel', 'Cancel')}
            </Button>
            <Button loading={busy} disabled={chosen.length === 0 && email.trim() === ''} onClick={() => void start()}>
              {t('roles.visitRecords.continue', 'Continue')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
      <InviteLinkDialog invitation={toPassOn} onClose={() => setToPassOn(null)} />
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
        onConfirm={(code) => pending && void add(pending.who, code)}
      />
    </>
  );
}
