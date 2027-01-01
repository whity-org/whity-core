'use client';

/**
 * Starting a chat: a direct chat with a person or one of your agents (one per
 * pair, so this opens it if it exists), a group with a name and people, or a
 * channel (WHIT-1496), where this person may make one.
 */

import { useEffect, useState } from 'react';
import { Avatar } from '@whity/ui/avatar';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { Input } from '@whity/ui/input';
import { Textarea } from '@whity/ui/textarea';
import { ToggleGroup } from '@whity/ui/toggle-group';
import { useLanguageDirection, useTranslation } from '@whity/features/i18n';
import type { ChatDirectory } from '@/lib/chat-wire';
import { CHANNEL_NAME_MAX, CHANNEL_TOPIC_MAX, channelNameTyped } from './channels';
import { type ChatApi } from './chat-api';
import { useChatErrorText } from './use-chat-refusal';

export type NewChatKind = 'direct' | 'group' | 'channel' | 'customer';

export function NewChatDialog({
  open,
  initialKind = 'direct',
  onOpenChange,
  api,
  myId,
  onStarted,
  customers = false,
}: {
  open: boolean;
  initialKind?: NewChatKind;
  onOpenChange: (open: boolean) => void;
  api: ChatApi;
  myId: number;
  onStarted: (id: number) => void;
  /** UC.1: people who may reply to customers can also start a customer chat here. */
  customers?: boolean;
}) {
  const t = useTranslation('chat');
  const chatErrorText = useChatErrorText();
  const dir = useLanguageDirection();
  const [kind, setKind] = useState<NewChatKind>(initialKind);
  const [topic, setTopic] = useState('');
  const [visibility, setVisibility] = useState<'public' | 'private'>('public');
  // Only admins make channels where the workspace says so (WC.3).
  const [makesChannels, setMakesChannels] = useState(initialKind === 'channel');
  const [to, setTo] = useState('');
  const [customerName, setCustomerName] = useState('');
  const [firstMessage, setFirstMessage] = useState('');
  const [q, setQ] = useState('');
  const [title, setTitle] = useState('');
  const [people, setPeople] = useState<number[]>([]);
  const [directory, setDirectory] = useState<ChatDirectory | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!open) return;
    let live = true;
    api.directory(q).then(
      (d) => live && setDirectory(d),
      (e: unknown) => live && setError(chatErrorText(e, ''))
    );
    return () => {
      live = false;
    };
  }, [open, q, api, chatErrorText]);

  useEffect(() => {
    if (!open || makesChannels) return;
    let live = true;
    api.channels('').then(
      (found) => live && setMakesChannels(found.can_create),
      () => undefined
    );
    return () => {
      live = false;
    };
  }, [open, makesChannels, api]);

  const run = async (fn: () => Promise<{ id: number }>) => {
    setBusy(true);
    setError(null);
    try {
      onStarted((await fn()).id);
    } catch (e) {
      setError(chatErrorText(e, ''));
    } finally {
      setBusy(false);
    }
  };

  const others = (directory?.people ?? []).filter((p) => p.id !== myId);

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-[32rem]" closeLabel={t('action.close', 'Close')}>
        <DialogHeader>
          <DialogTitle>{t('new.title', 'New chat')}</DialogTitle>
          <DialogDescription>{t('new.description', 'Write to one person or agent, or start a group or a channel.')}</DialogDescription>
        </DialogHeader>
        <ToggleGroup
          label={t('new.kind', 'Kind of chat')}
          required
          value={kind}
          onChange={(v) => {
            setKind((v as NewChatKind) ?? 'direct');
            setTitle('');
          }}
          className="flex-wrap"
          options={[
            { value: 'direct', label: t('new.direct', 'One person or agent') },
            { value: 'group', label: t('new.group', 'A group') },
            ...(makesChannels ? [{ value: 'channel', label: t('new.channel', 'A channel') }] : []),
            ...(customers ? [{ value: 'customer', label: t('new.customer', 'A customer') }] : []),
          ]}
        />
        {kind === 'customer' && (
          <div className="grid gap-3">
            <p className="text-sm text-muted-foreground">
              {t('new.customerHint', 'Write to a customer by email. Their answers come back to this chat. WhatsApp and SMS come with their plugins.')}
            </p>
            <Input label={t('new.customerEmail', 'Email address')} type="email" value={to} onChange={(e) => setTo(e.target.value)} />
            <Input label={t('new.customerName', 'Name')} value={customerName} onChange={(e) => setCustomerName(e.target.value)} />
            <Textarea
              aria-label={t('new.customerMessage', 'Message')}
              placeholder={t('new.customerMessage', 'Message')}
              rows={3}
              maxLength={4000}
              value={firstMessage}
              onChange={(e) => setFirstMessage(e.target.value)}
            />
            {error !== null && (
              <p role="alert" className="text-sm text-error-text">
                {error || t('error.generic', 'Something went wrong with Chat. Please try again.')}
              </p>
            )}
            <DialogFooter>
              <Button variant="ghost" onClick={() => onOpenChange(false)}>
                {t('action.cancel', 'Cancel')}
              </Button>
              <Button
                icon="send"
                loading={busy}
                disabled={!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(to.trim()) || firstMessage.trim() === ''}
                onClick={() =>
                  void run(async () => {
                    const sent = await api.messageCustomer(to.trim(), customerName.trim(), firstMessage.trim());
                    return { id: sent.conversation_id };
                  })
                }
              >
                {t('new.customerSend', 'Send')}
              </Button>
            </DialogFooter>
          </div>
        )}
        {kind !== 'customer' && (
          <>
        {kind === 'group' && (
          <Input
            label={t('new.name', 'Group name')}
            value={title}
            maxLength={120}
            onChange={(e) => setTitle(e.target.value)}
            placeholder={t('new.namePlaceholder', 'For example, Ramadan boxes')}
          />
        )}
        {kind === 'channel' && (
          <>
            <Input
              dir="auto"
              label={t('channel.name', 'Name')}
              value={title}
              maxLength={CHANNEL_NAME_MAX}
              onChange={(e) => setTitle(channelNameTyped(e.target.value))}
              placeholder={t('new.channelPlaceholder', 'For example, deliveries')}
            />
            <Input
              dir="auto"
              label={t('new.channelTopic', 'Topic (optional)')}
              value={topic}
              maxLength={CHANNEL_TOPIC_MAX}
              onChange={(e) => setTopic(e.target.value)}
              placeholder={t('new.channelTopicPlaceholder', 'What it is for')}
            />
            <div className="grid gap-1.5">
              <ToggleGroup
                label={t('new.channelWho', 'Who sees it')}
                required
                value={visibility}
                onChange={(v) => setVisibility(v === 'private' ? 'private' : 'public')}
                options={[
                  { value: 'public', label: t('new.public', 'Public') },
                  { value: 'private', label: t('new.private', 'Private'), icon: 'lock' },
                ]}
              />
              <p className="text-sm text-muted-foreground">
                {visibility === 'public'
                  ? t('new.publicHint', 'Anyone on your team can find it, read it and join it.')
                  : t('new.privateHint', 'Only the people you add see it. It can’t be made public later.')}
              </p>
            </div>
          </>
        )}
        <Input
          value={q}
          onChange={(e) => setQ(e.target.value)}
          placeholder={t('add.search', 'Search by name')}
          aria-label={t('add.search', 'Search by name')}
        />
        <ul className="grid max-h-72 gap-1 overflow-y-auto">
          {others.map((p) => (
            <li key={`p${p.id}`}>
              {kind === 'direct' ? (
                <button
                  type="button"
                  disabled={busy}
                  onClick={() => void run(() => api.direct({ profile_id: p.id }))}
                  className="flex w-full items-center gap-2.5 rounded-control px-2 py-2 text-start text-sm hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring"
                >
                  <Avatar name={p.name} personId={p.id} size={28} />
                  <span className="truncate">{p.name}</span>
                </button>
              ) : (
                <label className="flex items-center gap-2.5 rounded-control px-2 py-2 text-sm hover:bg-muted">
                  <Checkbox
                    checked={people.includes(p.id)}
                    onCheckedChange={(c) => setPeople((prev) => (c ? [...prev, p.id] : prev.filter((x) => x !== p.id)))}
                  />
                  <Avatar name={p.name} personId={p.id} size={28} />
                  <span className="truncate">{p.name}</span>
                </label>
              )}
            </li>
          ))}
          {kind === 'direct' &&
            (directory?.agents ?? []).map((a) => (
              <li key={`a${a.id}`}>
                <button
                  type="button"
                  disabled={busy}
                  onClick={() => void run(() => api.direct({ agent_id: a.id }))}
                  className="flex w-full items-center gap-2.5 rounded-control px-2 py-2 text-start text-sm hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring"
                >
                  <Avatar name={a.name} kind="agent" size={28} />
                  <span className="grid min-w-0">
                    <span className="truncate">{dir === 'rtl' && a.name_ar ? a.name_ar : a.name}</span>
                    <small className="truncate text-xs text-muted-foreground">{dir === 'rtl' && a.role_ar ? a.role_ar : a.role}</small>
                  </span>
                </button>
              </li>
            ))}
        </ul>
        {kind === 'group' && (
          <p className="text-xs text-muted-foreground">{t('new.agentsLater', 'Add agents once the group is started, from beside the chat.')}</p>
        )}
        {error !== null && (
          <p role="alert" className="text-sm text-error-text">
            {error || t('error.generic', 'Something went wrong with Chat. Please try again.')}
          </p>
        )}
        {kind === 'channel' && (
          <DialogFooter>
            <Button variant="ghost" onClick={() => onOpenChange(false)}>
              {t('action.cancel', 'Cancel')}
            </Button>
            <Button loading={busy} disabled={title.trim() === ''} onClick={() => void run(() => api.createChannel(title, topic.trim(), visibility, people))}>
              {t('new.makeChannel', 'Make the channel')}
            </Button>
          </DialogFooter>
        )}
        {kind === 'group' && (
          <DialogFooter>
            <Button variant="ghost" onClick={() => onOpenChange(false)}>
              {t('action.cancel', 'Cancel')}
            </Button>
            <Button icon="users" loading={busy} disabled={title.trim() === ''} onClick={() => void run(() => api.createGroup(title.trim(), people, null))}>
              {t('new.start', 'Start the group')}
            </Button>
          </DialogFooter>
        )}
          </>
        )}
      </DialogContent>
    </Dialog>
  );
}
