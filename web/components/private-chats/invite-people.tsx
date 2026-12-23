'use client';

/**
 * Inviting the people on a group's list who have no account (WHIT-1749, design
 * section 51 §11), on the group's page. Shows nothing to anybody who may not:
 * the server says so with `on`. Nobody types an address here, and none shows.
 */

import { useEffect, useState } from 'react';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { chatErrorText } from '@/components/chat/chat-api';
import type { InviteWho, PrivateChatApi, PrivateInvites } from './private-chat-api';

/** More names than this start folded: a list can hold hundreds. */
const NAMES = 20;

export function InvitePeople({ api, chatId }: { api: PrivateChatApi; chatId: number }) {
  const [invites, setInvites] = useState<PrivateInvites | null>(null);

  useEffect(() => {
    let live = true;
    api.invites(chatId).then(
      (seen) => live && setInvites(seen),
      // The rest of the page works without it.
      () => undefined
    );
    return () => {
      live = false;
    };
  }, [api, chatId]);

  return invites?.on ? <Shown api={api} chatId={chatId} invites={invites} onInvites={setInvites} /> : null;
}

function Shown({ api, chatId, invites, onInvites }: { api: PrivateChatApi; chatId: number; invites: PrivateInvites; onInvites: (invites: PrivateInvites) => void }) {
  const t = useTranslation('chat');
  const { dateTime } = useDateDisplay();
  const [asking, setAsking] = useState<InviteWho | null>(null);
  const [all, setAll] = useState(false);
  const words: Record<PrivateInvites['people'][number]['state'], string> = {
    account: t('private.invite.state.account', 'Has an account here'),
    waiting: t('private.invite.state.waiting', 'Email waiting to go'),
    invited: t('private.invite.state.invited', 'Invited'),
    not_invited: t('private.invite.state.notInvited', 'Not invited'),
  };
  const without = invites.people.filter((p) => p.state !== 'account');
  const shown = all ? without : without.slice(0, NAMES);

  return (
    <section className="grid gap-2" data-testid="invite-people">
      <h3 className="font-semibold">{t('private.invite.title', 'Invite people to open an account')}</h3>
      {without.length === 0 ? (
        <p className="text-muted-foreground">{t('private.invite.nobody', 'Everybody on this list has an account here.')}</p>
      ) : (
        <p className="text-muted-foreground">{t('private.invite.hint', 'They get an email with a link that works for 14 days. The addresses come from the list.')}</p>
      )}
      {invites.waiting > 0 && (
        <p role="status">
          {invites.next_at
            ? t('private.invite.waitingUntil', 'Emails waiting to go: {count}. Today’s limit is reached; the next goes after {time}.', { count: String(invites.waiting), time: dateTime(invites.next_at) ?? '' })
            : t('private.invite.waiting', 'Emails waiting to go: {count}. A few go every minute.', { count: String(invites.waiting) })}
        </p>
      )}
      {invites.not_allowed > 0 && (
        <p>{t('private.invite.notAllowed', '{count} can’t be invited: their address is outside the domains this workspace allows, or an earlier invitation was declined or withdrawn.', { count: String(invites.not_allowed) })}</p>
      )}
      {(invites.new > 0 || invites.again > 0) && (
        <div className="flex flex-wrap gap-2">
          {invites.new > 0 && (
            <Button variant="outline" onClick={() => setAsking('new')}>
              {t('private.invite.new', 'Invite {count}', { count: String(invites.new) })}
            </Button>
          )}
          {invites.again > 0 && (
            <Button variant="outline" onClick={() => setAsking('again')}>
              {t('private.invite.again', 'Remind {count}', { count: String(invites.again) })}
            </Button>
          )}
        </div>
      )}
      {without.length > 0 && (
        <ul>
          {shown.map((p, i) => (
            <li key={i} className="flex min-h-10 items-center justify-between gap-3 py-1 max-sm:min-h-12">
              <bdi className="min-w-0 truncate">{p.name}</bdi>
              <Badge variant="outline">{words[p.state]}</Badge>
            </li>
          ))}
        </ul>
      )}
      {without.length > shown.length && (
        <Button variant="ghost" className="justify-self-start" onClick={() => setAll(true)}>
          {t('private.invite.all', 'Show all {count}', { count: String(without.length) })}
        </Button>
      )}
      {asking !== null && (
        <Confirm
          who={asking}
          count={invites[asking]}
          onSend={(count) => api.invite(chatId, asking, count)}
          onDone={(next) => {
            onInvites(next);
            setAsking(null);
          }}
          onChanged={() => void api.invites(chatId).then(onInvites, () => undefined)}
          onClose={() => setAsking(null)}
        />
      )}
    </section>
  );
}

function Confirm({
  who,
  count,
  onSend,
  onDone,
  onChanged,
  onClose,
}: {
  who: InviteWho;
  count: number;
  onSend: (count: number) => Promise<PrivateInvites>;
  onDone: (invites: PrivateInvites) => void;
  onChanged: () => void;
  onClose: () => void;
}) {
  const t = useTranslation('chat');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const values = { count: String(count) };
  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{who === 'new' ? t('private.invite.confirmNew', 'Send an invitation to {count} people?', values) : t('private.invite.confirmAgain', 'Remind {count} people?', values)}</DialogTitle>
          <DialogDescription>
            {who === 'new'
              ? t('private.invite.confirmNewBody', 'Each gets one email in your name. You can remind those who don’t answer after a week.')
              : t('private.invite.confirmAgainBody', 'Each gets one more email in your name, with a new link. Nobody gets more than three.')}
          </DialogDescription>
        </DialogHeader>
        {error !== null && (
          <p role="alert" className="text-sm text-error-text">
            {error}
          </p>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button
            loading={busy}
            disabled={count === 0}
            onClick={() => {
              setBusy(true);
              setError(null);
              onSend(count).then(onDone, (e: unknown) => {
                const changed = e instanceof Error && 'status' in e && e.status === 409;
                // The new number is in the title by the time they read this.
                if (changed) onChanged();
                setError(changed ? t('private.invite.changed', 'The list just changed. Check the number and send again.') : chatErrorText(e, t('private.invite.failed', 'Nothing was sent. Try again.')));
                setBusy(false);
              });
            }}
          >
            {t('private.invite.send', 'Send')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
