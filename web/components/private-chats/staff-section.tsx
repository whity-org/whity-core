'use client';

/**
 * Private chats in the staff's Chat (WHIT-1745, design section 51 §12): a
 * section of its own under the team's chats, each row marked. It isn't there
 * at all for somebody who has nothing to do with private chats.
 */

import { useEffect, useState } from 'react';
import { Avatar } from '@whity/ui/avatar';
import { Button } from '@whity/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { Icon } from '@whity/ui/icon';
import { IconButton } from '@whity/ui/icon-button';
import { Input } from '@whity/ui/input';
import { Switch } from '@whity/ui/switch';
import { Textarea } from '@whity/ui/textarea';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { cn } from '@/lib/utils';
import type { PrivateChatApi, PrivatePreferences } from './private-chat-api';
import { ListHeading, PrivateChatRow } from './private-chat-list';
import type { PrivateChats } from './use-private-chats';
import { daysLine, privateErrorText, usePrivateName } from './words';

interface SectionProps {
  api: PrivateChatApi;
  chats: PrivateChats;
  selected: number | null;
  onOpen: (id: number) => void;
}

export function PrivateStaffSection(props: SectionProps) {
  return props.chats.any ? <Section {...props} /> : null;
}

function Section({ api, chats, selected, onOpen }: SectionProps) {
  const t = useTranslation('chat');
  const nameOf = usePrivateName();
  const [starting, setStarting] = useState(false);
  const [choosing, setChoosing] = useState(false);
  const canStart = chats.lists.length + chats.contacts.lists.length > 0;
  const heading = chats.labels.section ? nameOf(chats.labels.section) : t('private.section', 'Private chats');
  return (
    <section aria-label={heading} className="mt-2 border-t border-border" data-testid="private-section">
      <ListHeading
        action={
          <span className="flex">
            <IconButton size="sm" icon="settings" label={t('private.prefs.title', 'Private messages to you')} tooltip="bottom-end" className="max-sm:[&_button]:size-12" onClick={() => setChoosing(true)} />
            {canStart && <IconButton size="sm" icon="plus" label={t('private.start.title', 'New private chat')} tooltip="bottom-end" className="max-sm:[&_button]:size-12" onClick={() => setStarting(true)} />}
          </span>
        }
      >
        {heading}
      </ListHeading>
      {(chats.rows ?? []).length === 0 ? (
        <p className="px-4 py-2 text-sm text-muted-foreground">{t('private.section.none', 'Nobody has written yet. Make a group from one of your lists, or write to one person.')}</p>
      ) : (
        <ul>
          {chats.rows!.map((r) => (
            <li key={r.id}>
              <PrivateChatRow row={r} active={r.id === selected} tagged onOpen={() => onOpen(r.id)} />
            </li>
          ))}
        </ul>
      )}
      {starting && (
        <StartDialog
          api={api}
          chats={chats}
          onStarted={async (id) => {
            await chats.reload();
            setStarting(false);
            onOpen(id);
          }}
          onClose={() => setStarting(false)}
        />
      )}
      {choosing && <PreferencesDialog api={api} onClose={() => setChoosing(false)} />}
    </section>
  );
}

/** Making a group from a list, or writing to one person on it. */
function StartDialog({ api, chats, onStarted, onClose }: { api: PrivateChatApi; chats: PrivateChats; onStarted: (id: number) => Promise<void>; onClose: () => void }) {
  const t = useTranslation('chat');
  const nameOf = usePrivateName();
  const [list, setList] = useState<{ id: number; name: string } | null>(null);
  const [people, setPeople] = useState<{ profile_id: number; name: string }[] | null>(null);
  const [q, setQ] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const generic = t('private.error.direct', 'This chat didn’t open. Try again.');

  const start = async (make: () => Promise<{ id: number }>) => {
    setBusy(true);
    setError(null);
    try {
      await onStarted((await make()).id);
    } catch (e) {
      setError(privateErrorText(t, e, generic));
      setBusy(false);
    }
  };
  const pick = (id: number, name: string) => {
    setList({ id, name });
    setPeople(null);
    setError(null);
    api.peopleOn(id).then(setPeople, (e: unknown) => {
      setPeople([]);
      setError(privateErrorText(t, e, t('private.start.peopleFailed', 'The names didn’t load. Go back and try again.')));
    });
  };
  const row = 'flex min-h-12 w-full items-center gap-3 rounded-control px-2 py-1.5 text-start text-sm hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring max-sm:text-lg';
  const found = (people ?? []).filter((p) => p.name.toLowerCase().includes(q.trim().toLowerCase()));

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent closeLabel={t('action.close', 'Close')}>
        <DialogHeader>
          <DialogTitle>{list ? t('private.start.who', 'Write to somebody in {list}', { list: list.name }) : t('private.start.title', 'New private chat')}</DialogTitle>
          <DialogDescription>
            {list ? t('private.start.whoBody', 'Only you and that person read it.') : t('private.start.body', 'With the people you look after, not with your team.')}
          </DialogDescription>
        </DialogHeader>
        {error !== null && (
          <p role="alert" className="text-sm text-error-text">
            {error}
          </p>
        )}
        {list === null ? (
          <div className="grid max-h-[60vh] gap-4 overflow-y-auto">
            {chats.lists.length > 0 && (
              <section>
                <h3 className="text-sm font-semibold">{t('private.start.groups', 'Make a group')}</h3>
                <p className="text-sm text-muted-foreground">{t('private.start.groupsBody', 'Everyone on the list who has an account can read it. Only managers write, until you change that.')}</p>
                {chats.lists.map((l) => (
                  <button key={`${l.type}/${l.id}`} type="button" disabled={busy} className={row} onClick={() => void start(() => api.makeGroup(l.type, l.id))}>
                    <Icon name="users" size={18} />
                    <span className="min-w-0 flex-1 truncate"><bdi>{nameOf(l.name)}</bdi></span>
                    <span className="text-primary">{t('private.start.make', 'Make group')}</span>
                  </button>
                ))}
              </section>
            )}
            {chats.contacts.lists.length > 0 && (
              <section>
                <h3 className="text-sm font-semibold">{t('private.start.one', 'Write to one person')}</h3>
                {chats.contacts.lists.map((l) => (
                  <button key={l.id} type="button" disabled={busy} className={row} onClick={() => pick(l.id, nameOf(l.name))}>
                    <Icon name="user" size={18} />
                    <span className="min-w-0 flex-1 truncate"><bdi>{nameOf(l.name)}</bdi></span>
                    <span className="text-muted-foreground">{t('private.group.count', '{count} people', { count: String(l.people) })}</span>
                    <Icon name="chevron-right" size={16} />
                  </button>
                ))}
              </section>
            )}
          </div>
        ) : (
          <div className="grid gap-3">
            <Input value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('add.search', 'Search by name')} aria-label={t('add.search', 'Search by name')} />
            <ul className="max-h-[50vh] overflow-y-auto" aria-busy={people === null}>
              {found.map((p) => (
                <li key={p.profile_id}>
                  <button type="button" disabled={busy} className={row} onClick={() => void start(() => api.openDirect(p.profile_id))}>
                    <Avatar name={p.name} personId={p.profile_id} size={32} />
                    <bdi className="truncate">{p.name}</bdi>
                  </button>
                </li>
              ))}
              {people !== null && found.length === 0 && error === null && <li className="py-3 text-sm text-muted-foreground">{t('private.start.nobody', 'Nobody by that name has an account here.')}</li>}
            </ul>
          </div>
        )}
        <DialogFooter>
          {list !== null && (
            <Button variant="outline" onClick={() => setList(null)}>
              {t('private.start.back', 'Back')}
            </Button>
          )}
          <Button variant="outline" onClick={onClose}>
            {t('action.cancel', 'Cancel')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** What a member of staff says about private messages to them (§9): taken or not, a sentence, usual hours. */
export function PreferencesDialog({ api, onClose }: { api: PrivateChatApi; onClose: () => void }) {
  const t = useTranslation('chat');
  const lang = String(useLanguageCode() ?? 'en');
  const [prefs, setPrefs] = useState<PrivatePreferences | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const failed = t('private.prefs.failed', 'Your choices didn’t load. Close this and try again.');

  useEffect(() => {
    let live = true;
    api.preferences().then(
      (p) => live && setPrefs(p),
      (e: unknown) => live && setError(privateErrorText(t, e, failed))
    );
    return () => {
      live = false;
    };
  }, [api, failed, t]);

  const set = (change: Partial<PrivatePreferences>) => setPrefs((p) => (p === null ? p : { ...p, ...change }));
  const save = async () => {
    if (prefs === null) return;
    setBusy(true);
    setError(null);
    const says = (prefs.usual_days ?? []).length > 0;
    try {
      await api.savePreferences({
        takes_messages: prefs.takes_messages,
        note: prefs.note?.trim() || null,
        usual_days: says ? prefs.usual_days : null,
        usual_from: says ? prefs.usual_from || '09:00' : null,
        usual_to: says ? prefs.usual_to || '17:00' : null,
      });
      onClose();
    } catch (e) {
      setError(privateErrorText(t, e, t('private.error.change', 'That wasn’t saved. Try again.')));
      setBusy(false);
    }
  };
  const days = prefs?.usual_days ?? [];

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent closeLabel={t('action.close', 'Close')}>
        <DialogHeader>
          <DialogTitle>{t('private.prefs.title', 'Private messages to you')}</DialogTitle>
          <DialogDescription>{t('private.prefs.body', 'What the people you look after see before they write to you.')}</DialogDescription>
        </DialogHeader>
        {error !== null && (
          <p role="alert" className="text-sm text-error-text">
            {error}
          </p>
        )}
        {prefs !== null && (
          <div className="grid gap-4 text-sm">
            {!prefs.allowed && <p className="text-muted-foreground">{t('private.why.offStaff', 'Private messages are off in this workspace. Your choices count once they are on.')}</p>}
            <label className="flex min-h-12 cursor-pointer items-center justify-between gap-4">
              <span className="grid gap-0.5">
                <span className="font-medium">{t('private.prefs.takes', 'Take private messages')}</span>
                <span className="text-muted-foreground">{t('private.prefs.takesHint', 'Off: they read earlier chats and can’t write. You can still write to them.')}</span>
              </span>
              <Switch checked={prefs.takes_messages} onCheckedChange={(on) => set({ takes_messages: on })} aria-label={t('private.prefs.takes', 'Take private messages')} />
            </label>
            <label className="grid gap-1.5 font-medium">
              {t('private.prefs.note', 'A sentence they read (optional)')}
              <Textarea value={prefs.note ?? ''} maxLength={280} rows={2} dir={prefs.note ? 'auto' : undefined} placeholder={t('private.prefs.noteExample', 'For example: ask me at the desk on Mondays')} onChange={(e) => set({ note: e.target.value })} />
            </label>
            <fieldset className="grid gap-2">
              <legend className="mb-1.5 font-medium">{t('private.prefs.days', 'Days you usually answer')}</legend>
              <div className="flex flex-wrap gap-1.5">
                {[0, 1, 2, 3, 4, 5, 6].map((d) => {
                  const on = days.includes(d);
                  return (
                    <button
                      key={d}
                      type="button"
                      aria-pressed={on}
                      onClick={() => set({ usual_days: on ? days.filter((x) => x !== d) : [...days, d].sort((a, b) => a - b) })}
                      className={cn('h-10 rounded-full border px-3 max-sm:h-12', on ? 'border-primary bg-primary-tint font-medium text-primary-tint-foreground' : 'border-border hover:bg-muted')}
                    >
                      {daysLine([d], lang, (first) => first)}
                    </button>
                  );
                })}
              </div>
              {days.length > 0 && (
                <div className="flex flex-wrap gap-3">
                  <label className="grid gap-1.5 font-medium">
                    {t('private.prefs.from', 'From')}
                    <Input type="time" value={prefs.usual_from ?? '09:00'} onChange={(e) => set({ usual_from: e.target.value })} />
                  </label>
                  <label className="grid gap-1.5 font-medium">
                    {t('private.prefs.to', 'To')}
                    <Input type="time" value={prefs.usual_to ?? '17:00'} onChange={(e) => set({ usual_to: e.target.value })} />
                  </label>
                </div>
              )}
              <p className="text-muted-foreground">{t('private.prefs.promise', 'It promises nothing: they read when an answer is likely.')}</p>
            </fieldset>
          </div>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button disabled={prefs === null} loading={busy} onClick={() => void save()}>
            {t('compose.save', 'Save')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
