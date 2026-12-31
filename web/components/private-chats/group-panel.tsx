'use client';

/**
 * A group's page (design section 51 §6, §7): who manages it and who is in it,
 * and for its managers who writes, what private people see and when writing is
 * paused. Every choice counts at once and can be turned back.
 */

import { useEffect, useState, type ReactNode } from 'react';
import { Avatar } from '@whity/ui/avatar';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { Input } from '@whity/ui/input';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@whity/ui/sheet';
import { Switch } from '@whity/ui/switch';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { nameInSentence } from '@/lib/chat-format';
import { InvitePeople } from './invite-people';
import type { PrivateChatApi, PrivateChatChange, PrivateGroupDetail, PrivatePerson, StopFor } from './private-chat-api';
import { privateErrorText, usePrivateName } from './words';

export function GroupPanel({
  api,
  chat,
  onClose,
  onChat,
  onChanged,
}: {
  api: PrivateChatApi;
  chat: PrivateGroupDetail;
  onClose: () => void;
  onChat: (chat: PrivateGroupDetail) => void;
  onChanged: () => void;
}) {
  const t = useTranslation('chat');
  const nameOf = usePrivateName();
  const { date, dateTime } = useDateDisplay();
  const manages = chat.my_role === 'manager';
  const [people, setPeople] = useState<PrivatePerson[] | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [pauseAt, setPauseAt] = useState('');
  const [opening, setOpening] = useState(false);

  useEffect(() => {
    let live = true;
    api.people(chat.id).then(
      (all) => live && setPeople(all),
      () => live && setPeople([])
    );
    return () => {
      live = false;
    };
  }, [api, chat.id]);

  const run = async (what: () => Promise<PrivateGroupDetail | void>) => {
    setSaving(true);
    setError(null);
    try {
      const next = await what();
      if (next) onChat(next);
      onChanged();
    } catch (e) {
      setError(privateErrorText(t, e, t('private.error.change', 'That wasn’t saved. Try again.')));
    } finally {
      setSaving(false);
    }
  };
  const change = (next: PrivateChatChange) => void run(() => api.change(chat.id, next));
  const pauseFor = (hours: number) => change({ paused_until: new Date(Date.now() + hours * 3_600_000).toISOString() });
  const locked = new Set(chat.locked ?? []);
  const role = (p: Pick<PrivatePerson, 'role'>) => (p.role === 'manager' ? t('private.role.manager', 'Manager') : p.role === 'helper' ? t('private.role.helper', 'Helper') : null);

  return (
    <Sheet open onOpenChange={(open) => !open && onClose()}>
      <SheetContent closeLabel={t('action.close', 'Close')} className="text-sm max-sm:text-base" data-testid="group-panel">
        <SheetHeader>
          <SheetTitle>{nameOf(chat.name)}</SheetTitle>
          <SheetDescription>
            {t('private.group.count', '{count} people', { count: String(chat.people_count) })}
            {chat.ends_on && ` · ${t('private.group.ends', 'Ends on {date}', { date: date(chat.ends_on) ?? '' })}`}
          </SheetDescription>
        </SheetHeader>
        {error !== null && (
          <p role="alert" className="text-error-text">
            {error}
          </p>
        )}
        {manages && (
          <>
            <section className="grid divide-y divide-border rounded-card border border-border px-4">
              <Choice
                label={t('private.set.everyone', 'Everyone can write')}
                hint={t('private.set.everyoneHint', 'Off: only the managers write, the group is for announcements, and people don’t see each other’s names.')}
                on={chat.settings.everyone_writes}
                locked={locked.has('everyone_writes')}
                busy={saving}
                onChange={(on) => (on ? setOpening(true) : change({ everyone_writes: false }))}
              />
              <Choice
                label={t('private.set.reply', 'Reply privately')}
                hint={t('private.set.replyHint', 'People can answer a message to its writer alone. Nobody else sees that they did.')}
                on={chat.settings.reply_privately}
                locked={locked.has('reply_privately')}
                busy={saving}
                onChange={(on) => change({ reply_privately: on })}
              />
              <Choice
                label={t('private.set.names', 'People see who is in the group')}
                hint={t('private.set.namesHint', 'Names only. Off: they see how many there are, and the names of those who write.')}
                on={chat.settings.show_names}
                locked={locked.has('show_names')}
                busy={saving}
                onChange={(on) => change({ show_names: on })}
              />
              <Choice
                label={t('private.set.files', 'People can send photos and files')}
                on={chat.settings.files}
                locked={locked.has('files')}
                busy={saving}
                onChange={(on) => change({ files: on })}
              />
            </section>
            <section className="grid gap-2">
              <h3 className="font-semibold">{t('private.pause.title', 'Pause writing')}</h3>
              {chat.paused_until ? (
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <p>{t('private.pause.until', 'Paused until {time}. The managers can still write.', { time: dateTime(chat.paused_until) ?? '' })}</p>
                  <Button variant="outline" disabled={saving} onClick={() => change({ paused_until: null })}>
                    {t('private.pause.end', 'Let people write again')}
                  </Button>
                </div>
              ) : (
                <>
                  <p className="text-muted-foreground">{t('private.pause.hint', 'People read and can’t write until the time you choose. Private messages aren’t paused.')}</p>
                  <div className="flex flex-wrap gap-2">
                    <Button variant="outline" disabled={saving} onClick={() => pauseFor(1)}>
                      {t('private.pause.hour', '1 hour')}
                    </Button>
                    <Button variant="outline" disabled={saving} onClick={() => pauseFor(3)}>
                      {t('private.pause.hours', '3 hours')}
                    </Button>
                    <Button variant="outline" disabled={saving} onClick={() => pauseFor(24)}>
                      {t('private.pause.day', '1 day')}
                    </Button>
                  </div>
                  <form
                    className="flex flex-wrap items-end gap-2"
                    onSubmit={(e) => {
                      e.preventDefault();
                      if (pauseAt !== '') change({ paused_until: new Date(pauseAt).toISOString() });
                    }}
                  >
                    <label className="grid min-w-52 flex-1 gap-1.5 font-medium">
                      {t('private.pause.at', 'Or until')}
                      <Input type="datetime-local" value={pauseAt} onChange={(e) => setPauseAt(e.target.value)} />
                    </label>
                    <Button type="submit" variant="outline" disabled={pauseAt === '' || saving}>
                      {t('private.pause.set', 'Pause')}
                    </Button>
                  </form>
                </>
              )}
            </section>
            {(chat.stopped ?? []).length > 0 && (
              <section className="grid gap-1">
                <h3 className="font-semibold">{t('private.stopped.title', 'Stopped from writing')}</h3>
                <ul>
                  {chat.stopped!.map((p) => (
                    <Person key={p.profile_id} personId={p.profile_id} name={p.name} line={p.until ? t('private.stopped.until', 'Until {time}', { time: dateTime(p.until) ?? '' }) : t('private.stopped.undone', 'Until you let them')}>
                      <Button variant="outline" size="sm" disabled={saving} onClick={() => void run(() => api.unstop(chat.id, p.profile_id).then(() => undefined))}>
                        {t('private.stopped.undo', 'Let them write')}
                      </Button>
                    </Person>
                  ))}
                </ul>
              </section>
            )}
          </>
        )}
        <section className="grid gap-1">
          <h3 className="font-semibold">{t('private.people', 'People')}</h3>
          <p className="text-muted-foreground">{manages ? t('private.people.fromList', 'They come and go with the list this group is made from.') : t('private.people.about', 'The managers decide who is in this group.')}</p>
          {manages && (chat.without_account ?? 0) > 0 && (
            <p>{t('private.people.without', '{count} more are on the list and have no account here yet, so they can’t read the group.', { count: String(chat.without_account) })}</p>
          )}
          <ul aria-busy={people === null}>
            {(people ?? chat.managers.map((m) => ({ ...m, role: 'manager' as const }))).map((p, i) => (
              <Person key={p.profile_id ?? `p${i}`} personId={p.profile_id} name={p.name}>
                {role(p) && <Badge variant="outline">{role(p)}</Badge>}
              </Person>
            ))}
          </ul>
        </section>
        <ConfirmAction
          open={opening}
          onOpenChange={setOpening}
          variant="default"
          title={t('private.everyone.title', 'Let everyone write?')}
          description={t('private.everyone.body', 'Everyone in the group sees the name of whoever writes, on earlier messages too.')}
          confirmLabel={t('private.everyone.confirm', 'Let everyone write')}
          cancelLabel={t('action.cancel', 'Cancel')}
          onConfirm={() => {
            setOpening(false);
            change({ everyone_writes: true });
          }}
        />
        {manages && <InvitePeople api={api} chatId={chat.id} />}
        {manages && chat.changed_by && chat.changed_at && (
          <p className="text-muted-foreground">{t('private.changedBy', 'Last changed by {name}, {time}', { name: nameInSentence(chat.changed_by), time: dateTime(chat.changed_at) ?? '' })}</p>
        )}
      </SheetContent>
    </Sheet>
  );
}

function Choice({ label, hint, on, locked, busy, onChange }: { label: string; hint?: string; on: boolean; locked: boolean; busy: boolean; onChange: (on: boolean) => void }) {
  const t = useTranslation('chat');
  return (
    <label className="flex min-h-12 cursor-pointer items-center justify-between gap-4 py-3">
      <span className="grid gap-0.5">
        <span className="font-medium">{label}</span>
        {(locked || hint) && <span className="text-muted-foreground">{locked ? t('private.set.locked', 'Turned off for the whole workspace.') : hint}</span>}
      </span>
      <Switch checked={on && !locked} disabled={locked || busy} onCheckedChange={onChange} aria-label={label} />
    </label>
  );
}

function Person({ name, personId, line, children }: { name: string; personId: number | null | undefined; line?: string; children?: ReactNode }) {
  return (
    <li className="flex min-h-12 items-center gap-3 py-1.5">
      <Avatar name={name} personId={personId} size={32} />
      <span className="min-w-0 flex-1">
        <span className="block truncate"><bdi>{name}</bdi></span>
        {line && <span className="block text-muted-foreground">{line}</span>}
      </span>
      {children}
    </li>
  );
}

/** Stopping one person from writing in a group, for a while or until undone. */
export function StopDialog({ name, onStop, onClose }: { name: string; onStop: (how: StopFor) => Promise<unknown>; onClose: () => void }) {
  const t = useTranslation('chat');
  const [how, setHow] = useState<StopFor>('day');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const choices: [StopFor, string][] = [
    ['day', t('private.stop.day', 'For 1 day')],
    ['week', t('private.stop.week', 'For 1 week')],
    ['undone', t('private.stop.undone', 'Until a manager lets them')],
  ];
  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent closeLabel={t('action.close', 'Close')}>
        <DialogHeader>
          <DialogTitle>{t('private.stop.title', 'Stop {name} from writing in this group?', { name: nameInSentence(name) })}</DialogTitle>
          <DialogDescription>{t('private.stop.body', 'They can still read it, and they see that they can’t write. The others aren’t told.')}</DialogDescription>
        </DialogHeader>
        <RadioGroup value={how} onValueChange={(v) => setHow(v as StopFor)} aria-label={t('private.stop.howLong', 'For how long')} className="grid gap-1">
          {choices.map(([value, label]) => (
            <label key={value} className="flex min-h-10 cursor-pointer items-center gap-3 text-sm max-sm:min-h-12 max-sm:text-lg">
              <RadioGroupItem value={value} />
              {label}
            </label>
          ))}
        </RadioGroup>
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
            onClick={() => {
              setBusy(true);
              setError(null);
              onStop(how).then(onClose, (e: unknown) => {
                setError(privateErrorText(t, e, t('private.error.change', 'That wasn’t saved. Try again.')));
                setBusy(false);
              });
            }}
          >
            {t('private.stop.confirm', 'Stop them')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
