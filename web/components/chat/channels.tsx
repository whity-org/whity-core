'use client';

/**
 * Channels (design section 47 §5, WHIT-1496): finding and joining them, what a
 * channel is about, and looking after one. A public channel can be read by any
 * staff member before joining; a private one is seen only by the people in it.
 */

import { useEffect, useState } from 'react';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { Icon } from '@whity/ui/icon';
import { Input } from '@whity/ui/input';
import { SearchField } from '@whity/ui/search-field';
import { Skeleton } from '@whity/ui/skeleton';
import { Switch } from '@whity/ui/switch';
import { ToggleGroup } from '@whity/ui/toggle-group';
import { useTranslation, type TranslateFn } from '@whity/features/i18n';
import { channelLabel } from '@/lib/chat-format';
import type { ChatChannelInfo, ChatChannelList, ChatDetail } from '@/lib/chat-wire';
import { type ChatApi, type ChannelChanges } from './chat-api';
import { useChatErrorText } from './use-chat-refusal';

export const CHANNEL_NAME_MAX = 80;
export const CHANNEL_TOPIC_MAX = 250;

/** A chat's name as people write it: a channel's starts with #. */
export function chatTitle(chat: { type: string; title: string }): string {
  return chat.type === 'channel' ? channelLabel(chat.title) : chat.title;
}

/** Names have no spaces, so a space becomes a dash while it is typed. */
export function channelNameTyped(value: string): string {
  return value.replace(/^#/, '').replace(/\s+/g, '-').toLowerCase();
}

/** A # for a public channel, a lock for a private one. */
export function ChannelGlyph({ visibility, size }: { visibility: ChatChannelInfo['visibility']; size: number }) {
  return (
    <span aria-hidden="true" className="grid shrink-0 place-items-center rounded-control bg-muted text-foreground" style={{ width: size, height: size }}>
      {visibility === 'private' ? <Icon name="lock" size={18} /> : <span className="text-lg leading-none font-medium">#</span>}
    </span>
  );
}

function genericError(t: TranslateFn): string {
  return t('error.generic', 'Something went wrong with Chat. Please try again.');
}

function peopleCount(t: TranslateFn, count: number): string {
  return count === 1 ? t('channels.onePerson', '1 person') : t('channels.people', '{count} people', { count: String(count) });
}

/** Every channel this person can see, to open or join. */
export function ChannelBrowser({
  api,
  onOpen,
  onNew,
  onJoined,
  onClose,
}: {
  api: ChatApi;
  onOpen: (id: number) => void;
  onNew: () => void;
  onJoined: () => void;
  onClose: () => void;
}) {
  const t = useTranslation('chat');
  const chatErrorText = useChatErrorText();
  const [query, setQuery] = useState('');
  const [archived, setArchived] = useState(false);
  const [list, setList] = useState<ChatChannelList | null>(null);
  const [joining, setJoining] = useState<number | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let live = true;
    const timer = window.setTimeout(
      () =>
        api.channels(query, archived).then(
          (found) => {
            if (!live) return;
            setList(found);
            setError(null);
          },
          (e: unknown) => live && setError(chatErrorText(e, ''))
        ),
      query === '' ? 0 : 200
    );
    return () => {
      live = false;
      window.clearTimeout(timer);
    };
  }, [api, query, archived, chatErrorText]);

  const join = async (id: number) => {
    setJoining(id);
    setError(null);
    try {
      await api.joinChannel(id);
      onJoined();
      onOpen(id);
    } catch (e) {
      setError(chatErrorText(e, ''));
    } finally {
      setJoining(null);
    }
  };

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="sm:max-w-[34rem]" closeLabel={t('action.close', 'Close')}>
        <DialogHeader>
          <DialogTitle>{t('channels.title', 'Channels')}</DialogTitle>
          <DialogDescription>{t('channels.description', 'Open any channel to read it. Join to write there and to hear when something is new.')}</DialogDescription>
        </DialogHeader>
        <SearchField
          value={query}
          onValueChange={setQuery}
          onSearch={setQuery}
          label={t('channels.search', 'Find a channel')}
          clearLabel={t('list.clear', 'Clear search')}
          placeholder={t('channels.search', 'Find a channel')}
        />
        <ToggleGroup
          label={t('list.show', 'Show')}
          required
          size="sm"
          value={archived ? 'archived' : 'open'}
          onChange={(v) => {
            setList(null);
            setArchived(v === 'archived');
          }}
          options={[
            { value: 'open', label: t('channels.open', 'In use') },
            { value: 'archived', label: t('channels.archived', 'Archived') },
          ]}
        />
        {error !== null && (
          <p role="alert" className="text-sm text-error-text">
            {error || genericError(t)}
          </p>
        )}
        <ul className="grid max-h-96 min-h-24 content-start gap-0.5 overflow-y-auto" aria-busy={list === null}>
          {list === null &&
            error === null &&
            [0, 1, 2].map((i) => (
              <li key={i}>
                <Skeleton className="h-12 w-full" />
              </li>
            ))}
          {list?.data.length === 0 && (
            <li className="px-2 py-3 text-sm text-muted-foreground">
              {query !== '' ? t('channels.noMatch', 'No channel matches.') : archived ? t('channels.noArchived', 'No channel is archived.') : t('channels.none', 'No channels yet.')}
            </li>
          )}
          {list?.data.map((c) => (
            <li key={c.id} className="flex min-h-14 items-center gap-2 rounded-control pe-2 hover:bg-muted">
              <button
                type="button"
                onClick={() => onOpen(c.id)}
                className="flex min-w-0 flex-1 items-center gap-3 rounded-control px-2 py-2 text-start focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
              >
                <ChannelGlyph visibility={c.visibility} size={36} />
                <span className="min-w-0 flex-1">
                  <span dir="auto" className="block truncate text-start font-medium">
                    {c.name}
                  </span>
                  <span dir="auto" className="block truncate text-start text-sm text-muted-foreground">
                    {[peopleCount(t, c.people_count), c.topic].filter(Boolean).join(' · ')}
                  </span>
                </span>
              </button>
              {c.joined ? (
                <Badge variant="outline">{t('channels.joined', 'Joined')}</Badge>
              ) : (
                !c.archived && (
                  <Button
                    variant="outline"
                    size="sm"
                    loading={joining === c.id}
                    disabled={joining !== null}
                    aria-label={t('channels.joinNamed', 'Join {name}', { name: channelLabel(c.name) })}
                    onClick={() => void join(c.id)}
                  >
                    {t('channels.join', 'Join')}
                  </Button>
                )
              )}
            </li>
          ))}
        </ul>
        {list?.can_create && (
          <DialogFooter>
            <Button icon="plus" onClick={onNew}>
              {t('channels.new', 'New channel')}
            </Button>
          </DialogFooter>
        )}
      </DialogContent>
    </Dialog>
  );
}

/** Below a channel this person can't write in: why, and what they can do about it. */
export function ChannelNotice({ chat, info, api, onChanged }: { chat: ChatDetail; info: ChatChannelInfo; api: ChatApi; onChanged: (detail: ChatDetail) => void }) {
  const t = useTranslation('chat');
  const chatErrorText = useChatErrorText();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const run = async (fn: () => Promise<ChatDetail>) => {
    setBusy(true);
    setError(null);
    try {
      onChanged(await fn());
    } catch (e) {
      setError(chatErrorText(e, '') || genericError(t));
    } finally {
      setBusy(false);
    }
  };
  const words = info.archived
    ? t('channel.archivedNote', 'This channel is archived. You can read it, and nobody writes here.')
    : !info.joined
      ? t('channel.readingNote', 'You are reading {name}. Join to write here.', { name: channelLabel(chat.title) })
      : t('channel.managersNote', 'Only the people who look after this channel write here. You can reply in a thread.');
  return (
    <div className="grid gap-2 border-t border-border px-4 py-3">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="min-w-0 flex-1 basis-52 text-sm text-muted-foreground">{words}</p>
        {info.archived
          ? info.can_manage && (
              <Button variant="outline" icon="rotate" loading={busy} onClick={() => void run(() => api.changeChannel(chat.id, { archived: false }))}>
                {t('channel.bringBack', 'Bring it back')}
              </Button>
            )
          : !info.joined && (
              <Button loading={busy} onClick={() => void run(() => api.joinChannel(chat.id))}>
                {t('channel.join', 'Join channel')}
              </Button>
            )}
      </div>
      {error !== null && (
        <p role="alert" className="text-sm text-error-text">
          {error}
        </p>
      )}
    </div>
  );
}

/** In the details pane: what the channel is for, who sees it and who writes. */
export function ChannelAbout({ info, onEdit, onNews, onPrograms }: { info: ChatChannelInfo; onEdit: () => void; onNews: () => void; onPrograms: () => void }) {
  const t = useTranslation('chat');
  const facts = [
    info.visibility === 'private'
      ? { icon: 'lock' as const, text: t('channel.private', 'Private: only the people in it see it') }
      : { icon: 'unlock' as const, text: t('channel.public', 'Public: anyone on your team can read and join it') },
    ...(info.general || info.default ? [{ icon: 'users' as const, text: t('channel.everyoneIn', 'Everyone on your team is added') }] : []),
    ...(info.posting === 'managers' ? [{ icon: 'edit' as const, text: t('channel.managersWrite', 'Only the people who look after it write here') }] : []),
    ...(info.archived ? [{ icon: 'archive' as const, text: t('channel.archived', 'Archived') }] : []),
  ];
  return (
    <section className="grid gap-2 text-sm">
      <p dir="auto" className={info.topic === '' ? 'text-muted-foreground' : 'text-start break-words'}>
        {info.topic || t('channel.noTopic', 'No topic yet.')}
      </p>
      <ul className="grid gap-1.5 text-muted-foreground">
        {facts.map((f) => (
          <li key={f.icon} className="flex items-start gap-2">
            <Icon name={f.icon} size={16} className="mt-0.5" />
            <span>{f.text}</span>
          </li>
        ))}
      </ul>
      {info.can_manage && !info.archived && (
        <div className="flex flex-wrap gap-2">
          <Button variant="outline" size="sm" icon="settings" onClick={onEdit}>
            {t('channel.manage', 'Channel settings')}
          </Button>
          <Button variant="outline" size="sm" icon="activity" onClick={onNews}>
            {t('news.title', 'What {product} posts here')}
          </Button>
          <Button variant="outline" size="sm" icon="trigger" onClick={onPrograms}>
            {t('hooks.title', 'Programs that post here')}
          </Button>
        </div>
      )}
    </section>
  );
}

/** Looking after a channel: its maker and the admins. Making it private and who is added are the admins'. */
export function ChannelSettingsDialog({
  chat,
  info,
  api,
  onSaved,
  onClose,
}: {
  chat: ChatDetail;
  info: ChatChannelInfo;
  api: ChatApi;
  onSaved: (detail: ChatDetail) => void;
  onClose: () => void;
}) {
  const t = useTranslation('chat');
  const chatErrorText = useChatErrorText();
  const [name, setName] = useState(chat.title);
  const [topic, setTopic] = useState(info.topic);
  const [limited, setLimited] = useState(info.posting === 'managers');
  const [everyone, setEveryone] = useState(info.default);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [confirm, setConfirm] = useState<'private' | 'archive' | null>(null);

  const changes: ChannelChanges = {
    ...(name.trim() !== chat.title ? { title: name.trim() } : {}),
    ...(topic.trim() !== info.topic ? { topic: topic.trim() } : {}),
    ...(limited !== (info.posting === 'managers') ? { posting: limited ? 'managers' : 'all' } : {}),
    ...(everyone !== info.default ? { default: everyone } : {}),
  };

  const save = async (what: ChannelChanges) => {
    setBusy(true);
    setError(null);
    try {
      onSaved(await api.changeChannel(chat.id, what));
    } catch (e) {
      setConfirm(null);
      setError(chatErrorText(e, '') || genericError(t));
    } finally {
      setBusy(false);
    }
  };

  const toggle = (label: string, hint: string, on: boolean, set: (on: boolean) => void) => (
    <label className="flex items-center justify-between gap-4">
      <span className="grid gap-0.5">
        <span className="font-medium">{label}</span>
        <span className="text-sm text-muted-foreground">{hint}</span>
      </span>
      <Switch checked={on} onCheckedChange={set} />
    </label>
  );

  return (
    <>
      <Dialog open onOpenChange={(o) => !o && onClose()}>
        <DialogContent className="sm:max-w-[32rem]" closeLabel={t('action.close', 'Close')}>
          <DialogHeader>
            <DialogTitle>{t('channel.manage', 'Channel settings')}</DialogTitle>
            <DialogDescription dir="auto" className="text-start">
              {channelLabel(chat.title)}
            </DialogDescription>
          </DialogHeader>
          <form
            className="grid gap-4"
            onSubmit={(e) => {
              e.preventDefault();
              void save(changes);
            }}
          >
            <Input dir="auto" label={t('channel.name', 'Name')} value={name} maxLength={CHANNEL_NAME_MAX} onChange={(e) => setName(channelNameTyped(e.target.value))} />
            <Input dir="auto" label={t('channel.topic', 'Topic')} value={topic} maxLength={CHANNEL_TOPIC_MAX} onChange={(e) => setTopic(e.target.value)} />
            {toggle(
              t('channel.limit', 'For announcements'),
              t('channel.limitHint', 'Only the person who made it and the admins write here. Others reply in threads.'),
              limited,
              setLimited
            )}
            {info.can_administer &&
              info.visibility === 'public' &&
              !info.general &&
              toggle(t('channel.default', 'Add everyone'), t('channel.defaultHint', 'Everyone on your team is added now, and new people when they start.'), everyone, setEveryone)}
            {error !== null && (
              <p role="alert" className="text-sm text-error-text">
                {error}
              </p>
            )}
            <div className="flex flex-wrap gap-2 border-t border-border pt-4">
              {info.can_administer && info.visibility === 'public' && !info.general && (
                <Button type="button" variant="outline" size="sm" icon="lock" disabled={busy} onClick={() => setConfirm('private')}>
                  {t('channel.makePrivate', 'Make private')}
                </Button>
              )}
              <Button type="button" variant="outline" size="sm" icon="archive" disabled={busy} onClick={() => setConfirm('archive')}>
                {t('channel.archive', 'Archive')}
              </Button>
            </div>
            <DialogFooter>
              <Button type="button" variant="ghost" onClick={onClose}>
                {t('action.cancel', 'Cancel')}
              </Button>
              <Button type="submit" loading={busy && confirm === null} disabled={name.trim() === '' || Object.keys(changes).length === 0}>
                {t('channel.save', 'Save')}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
      <ConfirmAction
        open={confirm !== null}
        onOpenChange={(o) => !o && setConfirm(null)}
        title={
          confirm === 'private'
            ? t('channel.privateTitle', 'Make {name} private?', { name: channelLabel(chat.title) })
            : t('channel.archiveTitle', 'Archive {name}?', { name: channelLabel(chat.title) })
        }
        description={
          confirm === 'private'
            ? t('channel.privateBody', 'Only the people in it will see it from now on. A private channel can’t be made public again.')
            : t('channel.archiveBody', 'It leaves everyone’s list and nobody can write in it. It can still be read under Archived, and you can bring it back.')
        }
        confirmLabel={confirm === 'private' ? t('channel.makePrivate', 'Make private') : t('channel.archive', 'Archive')}
        cancelLabel={t('action.cancel', 'Cancel')}
        variant="default"
        loading={busy}
        onConfirm={() => save(confirm === 'private' ? { visibility: 'private' } : { archived: true })}
      />
    </>
  );
}
