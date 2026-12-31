'use client';

/**
 * The parts of a chat message (design 3.5, UC.6–UC.12; card `TplChatParts`).
 *
 * - Bubbles (the default) or compact rows, each person's choice (UC.7): in
 *   bubbles theirs sit on the start side with their picture, mine on the end
 *   side in the main colour's tint; rows put picture, name and time on the
 *   start side for everyone.
 * - Above a message, the one it replies to; under it, its reactions and "n
 *   replies" for its thread.
 * - Hover or focus shows three quick reactions, more, Reply, Reply in thread
 *   and ⋯ (Pin, Copy, Edit and Delete for your own messages). Every action is
 *   a labelled button.
 * - Two ticks on your own messages, in the main colour once everyone has seen
 *   it; they open Seen by.
 */

import { useMemo, useRef, useState, type PointerEvent as ReactPointerEvent, type ReactNode } from 'react';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@whity/ui/sheet';
import { Avatar } from '@whity/ui/avatar';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Popover, PopoverContent, PopoverTrigger } from '@whity/ui/popover';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { useTranslation, type TranslateFn } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import { cn } from '@/lib/utils';
import Link from 'next/link';
import { messageWords } from './channel-news';
import { findWords, parseChatBlocks, parseChatInline, plainChatText, type ChatInline } from '@/lib/chat-format';
import type { ChatLayout, ChatMention, ChatMessage, ChatReadMark } from '@/lib/chat-wire';
import { MessageAttachments, attachmentsLine } from './attachments';
import { MessageBlock } from './blocks';
import { LinkPreview } from './link-preview';

/** The words here are Chat's: the `t` passed in is `useTranslation('chat')`, as this hook gives. */
export function useChatText(): TranslateFn {
  const t = useTranslation('chat');
  return t;
}

export const QUICK_REACTIONS = ['👍', '❤️', '😂'];
export const MORE_REACTIONS = ['👍', '❤️', '😂', '😮', '🙏', '🎉', '👏', '✅'];

/** A stable hue per name, so a person's name has the same colour in every chat. */
function nameTone(name: string): string {
  const tones = ['text-primary', 'text-warning-text', 'text-success-text', 'text-info-text', 'text-error-text'];
  let h = 0;
  for (const ch of name) h = (h * 31 + ch.charCodeAt(0)) >>> 0;
  return tones[h % tones.length];
}

export interface MessageActions {
  onReply: (m: ChatMessage) => void;
  onThread: (m: ChatMessage) => void;
  onReact: (m: ChatMessage, emoji: string) => void;
  onPin: (m: ChatMessage, pinned: boolean) => void;
  onCopy: (m: ChatMessage) => void;
  onEdit: (m: ChatMessage) => void;
  onDelete: (m: ChatMessage) => void;
  onQuote: (messageId: number) => void;
  /** Forward to another chat (UC.9); absent where there is nowhere to forward. */
  onForward?: (m: ChatMessage) => void;
  /** Turn into a task in Taskaat (UC.9); absent without Taskaat or tasks:write. */
  onTask?: (m: ChatMessage) => void;
  /** Vote in a poll (UC.5); absent where nobody can vote (a preview). */
  onVote?: (m: ChatMessage, choices: number[]) => void;
  /** Mark the chat unread from here (WHIT-1498); absent where there is no read mark. */
  onUnread?: (m: ChatMessage) => void;
  /** Keep a message for later, or be done with it (WHIT-1500). */
  onSave?: (m: ChatMessage, keep: boolean) => void;
  onRemind?: (m: ChatMessage) => void;
  /** Take away what shows for the message's link, and keep the link (WHIT-1502). */
  onRemovePreview?: (m: ChatMessage) => void;
  /** The messages this person keeps for later. */
  saved?: ReadonlySet<number>;
  /** Reading without writing: a channel not joined, or an archived one. */
  readOnly?: boolean;
}

/** Whether this person can take the message's preview away: once there is one. */
function removable(m: ChatMessage): boolean {
  return m.preview != null && m.preview.type !== 'waiting' && m.preview.can_remove;
}

/** Searched words, marked where search found them. */
export function Marked({ text, words }: { text: string; words: string[] }) {
  const out: ReactNode[] = [];
  let from = 0;
  for (const [start, end] of findWords(text, words)) {
    out.push(text.slice(from, start));
    out.push(
      <mark key={start} className="rounded-control-sm bg-warning-tint text-foreground">
        {text.slice(start, end)}
      </mark>
    );
    from = end;
  }
  out.push(text.slice(from));
  return out;
}

/** `links`: where each #channel in the text leads, by its words in lower case. */
function Inline({ nodes, words, links }: { nodes: ChatInline[]; words: string[]; links: Map<string, string> }) {
  return nodes.map((n, i) => {
    switch (n.type) {
      case 'text':
        return (
          <span key={i}>
            <Marked text={n.text} words={words} />
          </span>
        );
      case 'code':
        return (
          <code key={i} dir="ltr" className="rounded-control-sm bg-muted px-1 py-px font-mono text-sm">
            <Marked text={n.text} words={words} />
          </code>
        );
      case 'link':
        return (
          <a key={i} dir="ltr" href={n.href} target="_blank" rel="noopener noreferrer" className="[overflow-wrap:anywhere] text-link underline underline-offset-2">
            <Marked text={n.href} words={words} />
          </a>
        );
      case 'mention': {
        const href = links.get(n.text.toLowerCase());
        if (href !== undefined) {
          return (
            <Link key={i} href={href} className="font-medium text-link underline-offset-2 hover:underline">
              {n.text}
            </Link>
          );
        }
        return (
          <span key={i} className="font-medium text-primary">
            {n.text}
          </span>
        );
      }
      case 'bold':
        return (
          <strong key={i} className="font-semibold">
            <Inline nodes={n.children} words={words} links={links} />
          </strong>
        );
      case 'italic':
        return (
          <em key={i}>
            <Inline nodes={n.children} words={words} links={links} />
          </em>
        );
      case 'strike':
        return (
          <s key={i}>
            <Inline nodes={n.children} words={words} links={links} />
          </s>
        );
    }
  });
}

const NO_WORDS: string[] = [];

/**
 * The text as its writer marked it (bold, code, lists, web addresses), with the
 * people and agents it mentions in the main colour and searched words marked.
 */
export function MessageBody({ text, mentions, highlight = NO_WORDS }: { text: string; mentions: ChatMention[]; highlight?: string[] }) {
  const blocks = useMemo(() => {
    const names = mentions.map((m) => `${m.type === 'channel' ? '#' : '@'}${m.name}`);
    return parseChatBlocks(text).map((b) => {
      if (b.type === 'code') return { type: b.type, text: b.text };
      if (b.type === 'list') return { type: b.type, items: b.items.map((i) => parseChatInline(i, names)) };
      return { type: b.type, nodes: parseChatInline(b.text, names) };
    });
  }, [text, mentions]);
  const links = useMemo(() => new Map(mentions.flatMap((m): [string, string][] => (m.type === 'channel' ? [[`#${m.name}`.toLowerCase(), `/chat?c=${m.id}`]] : []))), [mentions]);
  const size = 'text-base max-sm:text-lg';
  return blocks.map((b, i) => {
    switch (b.type) {
      case 'code':
        return (
          <pre key={i} dir="ltr" className="my-1 max-w-full overflow-x-auto rounded-control border border-border bg-muted px-3 py-2 text-start font-mono text-sm">
            <Marked text={b.text} words={highlight} />
          </pre>
        );
      case 'list':
        return (
          <ul key={i} dir="auto" className={cn('list-disc ps-5 text-start break-words', size)}>
            {b.items.map((nodes, j) => (
              <li key={j}>
                <Inline nodes={nodes} words={highlight} links={links} />
              </li>
            ))}
          </ul>
        );
      case 'quote':
        return (
          <blockquote key={i} dir="auto" className={cn('border-s-[3px] border-input ps-2.5 text-start whitespace-pre-wrap break-words text-muted-foreground', size)}>
            <Inline nodes={b.nodes} words={highlight} links={links} />
          </blockquote>
        );
      default:
        return (
          <p key={i} dir="auto" className={cn('text-start whitespace-pre-wrap break-words', size)}>
            <Inline nodes={b.nodes} words={highlight} links={links} />
          </p>
        );
    }
  });
}

function Quote({ t, message, onOpen }: { t: TranslateFn; message: ChatMessage; onOpen: (id: number) => void }) {
  const q = message.reply_to;
  if (!q) return null;
  return (
    <button
      type="button"
      onClick={() => onOpen(q.id)}
      className="mb-1 grid w-full rounded-control-sm border-s-[3px] border-primary bg-card/60 px-2.5 py-1 text-start text-sm hover:bg-card"
      aria-label={t('msg.quoteOpen', 'Go to the message from {name}', { name: q.author_name })}
    >
      <span className="truncate font-medium text-primary">{q.author_name}</span>
      <span dir="auto" className="truncate text-start text-muted-foreground">
        {q.deleted ? t('msg.deleted', 'This message was deleted') : plainChatText(messageWords(q, t)) || t('file.attachment', 'Photo or file')}
      </span>
    </button>
  );
}

function Reactions({ t, message, onReact }: { t: TranslateFn; message: ChatMessage; onReact: (emoji: string) => void }) {
  if (message.reactions.length === 0) return null;
  return (
    <div className="mt-1 flex flex-wrap gap-1">
      {message.reactions.map((r) => (
        <button
          key={r.emoji}
          type="button"
          onClick={() => onReact(r.emoji)}
          aria-pressed={r.mine}
          title={r.people.join(', ')}
          aria-label={t('msg.reactionLabel', '{emoji} from {people}', { emoji: r.emoji, people: r.people.join(', ') })}
          className={cn(
            'inline-flex h-7 items-center gap-1 rounded-full border px-2 text-sm',
            r.mine ? 'border-primary bg-primary-tint text-primary-tint-foreground' : 'border-border bg-card hover:bg-muted'
          )}
        >
          <span aria-hidden="true">{r.emoji}</span>
          <span>{r.count}</span>
        </button>
      ))}
    </div>
  );
}

/** Two ticks on your own message: grey once sent, in the main colour once everyone else has seen it (UC.11). */
function SeenTicks({ t, message, readMarks, myId }: { t: TranslateFn; message: ChatMessage; readMarks: ChatReadMark[]; myId: number }) {
  const { time } = useDateDisplay();
  const others = readMarks.filter((r) => r.profile_id !== myId);
  const seen = others.filter((r) => r.last_read_message_id >= message.id);
  const all = others.length > 0 && seen.length === others.length;
  const label =
    others.length === 0
      ? t('seen.sent', 'Sent')
      : t('seen.count', 'Seen by {seen} of {all}', { seen: String(seen.length), all: String(others.length) });
  return (
    <Popover>
      <PopoverTrigger asChild>
        <button type="button" aria-label={label} title={label} className={cn('inline-flex rounded-control-sm', all ? 'text-primary' : 'text-muted-foreground')}>
          <Icon name="check" size={12} />
          <Icon name="check" size={12} className="-ms-2" />
        </button>
      </PopoverTrigger>
      <PopoverContent align="end" className="w-64 p-3">
        <p className="mb-2 text-sm font-semibold">{label}</p>
        <ul className="grid gap-2">
          {others.map((r) => {
            const yes = r.last_read_message_id >= message.id;
            return (
              <li key={r.member_id} className="grid grid-cols-[1.75rem_minmax(0,1fr)] items-center gap-2 text-sm">
                <Avatar name={r.name} personId={r.profile_id} size={28} />
                <span className="min-w-0">
                  <span className="block truncate">{r.name}</span>
                  <span className="block text-xs text-muted-foreground">
                    {yes ? t('seen.yes', 'Seen') : t('seen.no', 'Delivered, not seen yet')}
                  </span>
                </span>
              </li>
            );
          })}
        </ul>
        {message.created_at && <p className="mt-2 text-xs text-muted-foreground">{t('seen.sentAt', 'Sent {time}', { time: time(message.created_at) ?? '' })}</p>}
      </PopoverContent>
    </Popover>
  );
}

/** The hover bar (UC.9): three quick reactions, more, Reply, Reply in thread and ⋯. */
function ActionBar({
  t,
  message,
  actions,
  inThread,
  className,
}: {
  t: TranslateFn;
  message: ChatMessage;
  actions: MessageActions;
  inThread: boolean;
  className?: string;
}) {
  const [confirmDelete, setConfirmDelete] = useState(false);
  const btn = 'grid size-8 place-items-center rounded-control-sm text-base hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring';
  return (
    <div
      role="toolbar"
      aria-label={t('msg.actions', 'Message actions')}
      className={cn('flex items-center gap-0.5 rounded-control border border-border bg-popover p-0.5 shadow-md', className)}
    >
      {QUICK_REACTIONS.map((e) => (
        <button key={e} type="button" className={btn} aria-label={t('msg.reactWith', 'React with {emoji}', { emoji: e })} onClick={() => actions.onReact(message, e)}>
          <span aria-hidden="true">{e}</span>
        </button>
      ))}
      <Popover>
        <PopoverTrigger asChild>
          <button type="button" className={btn} aria-label={t('msg.moreReactions', 'More reactions')}>
            <Icon name="plus" size={16} />
          </button>
        </PopoverTrigger>
        <PopoverContent align="start" className="w-auto p-2">
          <div className="grid grid-cols-4 gap-1">
            {MORE_REACTIONS.map((e) => (
              <button key={e} type="button" className={cn(btn, 'size-10 text-xl')} aria-label={t('msg.reactWith', 'React with {emoji}', { emoji: e })} onClick={() => actions.onReact(message, e)}>
                <span aria-hidden="true">{e}</span>
              </button>
            ))}
          </div>
          <p className="mt-2 max-w-52 text-xs text-muted-foreground">{t('msg.reactHint', 'Tap a reaction again to take it back.')}</p>
        </PopoverContent>
      </Popover>
      <button type="button" className={btn} aria-label={t('msg.reply', 'Reply')} title={t('msg.reply', 'Reply')} onClick={() => actions.onReply(message)}>
        <Icon name="undo" size={16} />
      </button>
      {!inThread && (
        <button type="button" className={btn} aria-label={t('msg.replyThread', 'Reply in thread')} title={t('msg.replyThread', 'Reply in thread')} onClick={() => actions.onThread(message)}>
          <Icon name="comment" size={16} />
        </button>
      )}
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <button type="button" className={btn} aria-label={t('msg.more', 'More actions')}>
            <Icon name="more" size={16} />
          </button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          <DropdownMenuItem onSelect={() => actions.onReply(message)}>
            <Icon name="undo" size={16} />
            {t('msg.reply', 'Reply')}
          </DropdownMenuItem>
          {!inThread && (
            <DropdownMenuItem onSelect={() => actions.onThread(message)}>
              <Icon name="comment" size={16} />
              {t('msg.replyThread', 'Reply in thread')}
            </DropdownMenuItem>
          )}
          <DropdownMenuItem onSelect={() => actions.onPin(message, !message.pinned)}>
            <Icon name="star" size={16} />
            {message.pinned ? t('msg.unpin', 'Unpin') : t('msg.pin', 'Pin to the top')}
          </DropdownMenuItem>
          <DropdownMenuItem onSelect={() => actions.onCopy(message)}>
            <Icon name="copy" size={16} />
            {t('msg.copy', 'Copy text')}
          </DropdownMenuItem>
          {actions.onUnread && !inThread && (
            <DropdownMenuItem onSelect={() => actions.onUnread!(message)}>
              <Icon name="mail" size={16} />
              {t('msg.unread', 'Mark unread')}
            </DropdownMenuItem>
          )}
          {actions.onSave && (
            <DropdownMenuItem onSelect={() => actions.onSave!(message, !actions.saved?.has(message.id))}>
              <Icon name={actions.saved?.has(message.id) ? 'check' : 'archive'} size={16} />
              {actions.saved?.has(message.id) ? t('msg.unsave', 'Remove from Later') : t('msg.save', 'Save for later')}
            </DropdownMenuItem>
          )}
          {actions.onRemind && (
            <DropdownMenuItem onSelect={() => actions.onRemind!(message)}>
              <Icon name="clock" size={16} />
              {t('msg.remind', 'Remind me')}
            </DropdownMenuItem>
          )}
          {actions.onForward && (
            <DropdownMenuItem onSelect={() => actions.onForward!(message)}>
              <Icon name="send" size={16} />
              {t('msg.forward', 'Forward to another chat')}
            </DropdownMenuItem>
          )}
          {actions.onTask && (
            <DropdownMenuItem onSelect={() => actions.onTask!(message)}>
              <Icon name="list-todo" size={16} />
              {t('msg.task', 'Turn into a task (Taskaat)')}
            </DropdownMenuItem>
          )}
          {(message.can_edit || message.can_delete) && <DropdownMenuSeparator />}
          {actions.onRemovePreview && removable(message) && (
            <DropdownMenuItem onSelect={() => actions.onRemovePreview!(message)}>
              <Icon name="close" size={16} />
              {t('msg.removePreview', 'Remove the link preview')}
            </DropdownMenuItem>
          )}
          {message.can_edit && (
            <DropdownMenuItem onSelect={() => actions.onEdit(message)}>
              <Icon name="edit" size={16} />
              {t('msg.edit', 'Edit')}
            </DropdownMenuItem>
          )}
          {message.can_delete && (
            <DropdownMenuItem onSelect={() => setConfirmDelete(true)} className="text-destructive">
              <Icon name="delete" size={16} />
              {t('msg.delete', 'Delete')}
            </DropdownMenuItem>
          )}
        </DropdownMenuContent>
      </DropdownMenu>
      <ConfirmAction
        open={confirmDelete}
        onOpenChange={setConfirmDelete}
        title={t('delete.title', 'Delete this message?')}
        description={t(
          'delete.body',
          'Everyone in this chat will see “This message was deleted”. You can delete for everyone up to 2 days after sending.'
        )}
        confirmLabel={t('delete.confirm', 'Delete for everyone')}
        cancelLabel={t('delete.keep', 'Keep it')}
        variant="destructive"
        onConfirm={() => actions.onDelete(message)}
      />
    </div>
  );
}

/**
 * One message, as a bubble or a compact row. `children` carries what only
 * some messages have (an agent's held line, a proposal card).
 */
export function MessageItem({
  t,
  message,
  layout,
  myId,
  readMarks,
  actions,
  inThread = false,
  highlight,
  agentTag,
  forLine,
  continued = false,
  continues = false,
  onItsWay,
  children,
}: {
  t: TranslateFn;
  message: ChatMessage;
  layout: ChatLayout;
  myId: number;
  readMarks: ChatReadMark[];
  actions: MessageActions;
  inThread?: boolean;
  highlight?: string[];
  /** The Agent tag, for an agent's message. */
  agentTag?: ReactNode;
  /** "for Amro", for an agent's message. */
  forLine?: string | null;
  /** Follows a line by the same writer: their name and picture are already above. */
  continued?: boolean;
  /** The next line is by the same writer: in bubbles the picture waits for the last one. */
  continues?: boolean;
  /** Your own message, not on the server yet: nothing to react or reply to. */
  onItsWay?: { failed: boolean; error?: string; onRetry: () => void; onRemove: () => void };
  children?: ReactNode;
}) {
  const { time } = useDateDisplay();
  const author = message.author;
  const isAgent = author?.type === 'agent';
  const mine = !isAgent && author?.type === 'person' && author.profile_id === myId;
  // Your own message is never unread to you.
  const menu = mine ? { ...actions, onUnread: undefined } : actions;
  const sentAt = time(message.created_at);
  const bubbles = layout === 'bubbles';
  const deleted = message.deleted;
  // UC.13: on a phone, press and hold opens the actions; swiping a message replies.
  const [sheet, setSheet] = useState(false);
  const inert = deleted || onItsWay !== undefined || actions.readOnly === true;
  const touch = useTouchActions(() => !inert && setSheet(true), () => !inert && actions.onReply(message));
  const sheetEl = !inert && <ActionSheet t={t} open={sheet} onOpenChange={setSheet} message={message} actions={menu} inThread={inThread} />;

  const body = deleted ? (
    <p className="flex items-center gap-1.5 text-muted-foreground italic">
      <Icon name="ban" size={14} />
      {t('msg.deleted', 'This message was deleted')}
    </p>
  ) : (
    <>
      {message.forwarded_from && (
        <p className="flex items-center gap-1 text-xs text-muted-foreground">
          <Icon name="send" size={12} />
          {t('msg.forwarded', 'Forwarded from {name}', { name: message.forwarded_from })}
        </p>
      )}
      <Quote t={t} message={message} onOpen={actions.onQuote} />
      <MessageAttachments t={t} attachments={message.attachments ?? []} />
      {message.block && <MessageBlock t={t} block={message.block} onVote={actions.onVote ? (choices) => actions.onVote!(message, choices) : undefined} />}
      {children ?? (message.body !== '' ? <MessageBody text={messageWords(message, t)} mentions={message.mentions} highlight={highlight} /> : null)}
      {message.preview && !onItsWay && <LinkPreview preview={message.preview} />}
    </>
  );

  const meta = (
    <span className="inline-flex items-center gap-1 text-xs text-muted-foreground">
      {message.pinned && (
        <span role="img" aria-label={t('msg.pinned', 'Pinned')} className="inline-flex">
          <Icon name="star" size={12} />
        </span>
      )}
      {message.edited && !deleted && <span>{t('msg.edited', 'edited')}</span>}
      {message.edited && !deleted && sentAt !== null && <span aria-hidden="true">·</span>}
      {sentAt !== null && <time>{sentAt}</time>}
      {onItsWay && !onItsWay.failed && (
        <span role="img" aria-label={t('outbox.sending', 'Sending')} title={t('outbox.sending', 'Sending')} className="inline-flex">
          <Icon name="clock" size={12} />
        </span>
      )}
      {mine && !inert && <SeenTicks t={t} message={message} readMarks={readMarks} myId={myId} />}
    </span>
  );

  const notSent = onItsWay?.failed && (
    <div role="alert" className="mt-1 flex flex-wrap items-center gap-2 text-sm text-error-text">
      <span className="inline-flex items-center gap-1.5">
        <Icon name="error" size={14} />
        {onItsWay.error || t('outbox.failed', 'Not sent')}
      </span>
      <Button type="button" variant="outline" size="sm" onClick={onItsWay.onRetry}>
        {t('action.retry', 'Try again')}
      </Button>
      <Button type="button" variant="ghost" size="sm" onClick={onItsWay.onRemove}>
        {t('outbox.remove', 'Delete')}
      </Button>
    </div>
  );

  const thread =
    !inThread && message.thread && message.thread.count > 0 ? (
      <button
        type="button"
        onClick={() => actions.onThread(message)}
        className="mt-1 inline-flex items-center gap-1.5 text-sm font-medium text-link hover:underline"
      >
        <Icon name="comment" size={14} />
        {message.thread.count === 1 ? t('msg.oneReply', '1 reply') : t('msg.replies', '{count} replies', { count: String(message.thread.count) })}
      </button>
    ) : null;

  const bar = !inert && (
    <ActionBar
      t={t}
      message={message}
      actions={menu}
      inThread={inThread}
      className={cn(
        // Hover, or keyboard focus inside the message; a click leaves no bar behind.
        'absolute -top-9 z-10 hidden group-hover:flex group-has-[:focus-visible]:flex has-[[aria-expanded=true]]:flex [@media(hover:none)]:!hidden',
        bubbles && mine ? 'end-0' : 'start-10'
      )}
    />
  );

  // The name is not drawn again, but a screen reader still hears whose line it is.
  const heard = continued && <span className="sr-only">{author?.name}</span>;

  if (bubbles) {
    return (
      <div
        id={`chat-msg-${message.id}`}
        {...touch.handlers}
        style={touch.style}
        className={cn('group relative flex gap-2 select-text', mine ? 'justify-end' : 'justify-start', continued && '-mt-2')}
      >
        {!mine &&
          (continues ? (
            <span className="w-8 shrink-0" aria-hidden="true" />
          ) : (
            <Avatar name={author?.name ?? ''} kind={isAgent ? 'agent' : 'person'} personId={author?.profile_id} size={32} className="mt-auto" />
          ))}
        <div className={cn('grid max-w-[min(32.5rem,85%)] justify-items-start', mine && 'justify-items-end')}>
          <div
            className={cn(
              'relative grid gap-0.5 rounded-[14px] border px-3 py-2',
              mine ? 'border-transparent bg-primary-tint' : 'border-border bg-card',
              isAgent && 'border-dashed border-primary',
              deleted && 'bg-muted'
            )}
          >
            {!mine && heard}
            {!mine && !continued && (
              <p className="flex flex-wrap items-center gap-1.5 text-sm">
                <span className={cn('font-semibold', nameTone(author?.name ?? ''))}>{author?.name}</span>
                {agentTag}
                {forLine && <span className="text-xs text-muted-foreground">{forLine}</span>}
              </p>
            )}
            {body}
            <span className="justify-self-end">{meta}</span>
            {bar}
          </div>
          <Reactions t={t} message={message} onReact={(e) => actions.onReact(message, e)} />
          {thread}
          {notSent}
        </div>
        {sheetEl}
      </div>
    );
  }

  return (
    <div
      id={`chat-msg-${message.id}`}
      {...touch.handlers}
      style={touch.style}
      className={cn(
        'group relative grid grid-cols-[2rem_minmax(0,1fr)] gap-2.5 rounded-control px-1 hover:bg-muted/50',
        continued ? '-mt-1.5 py-0.5' : 'py-1'
      )}
    >
      {continued ? <span aria-hidden="true" /> : <Avatar name={author?.name ?? ''} kind={isAgent ? 'agent' : 'person'} personId={author?.profile_id} size={32} />}
      <div className="min-w-0">
        {heard}
        {!continued && (
          <div className="mb-0.5 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
            <b className={cn('text-sm font-semibold', nameTone(author?.name ?? ''))}>{author?.name}</b>
            {agentTag}
            {forLine && <span>{forLine}</span>}
            {meta}
          </div>
        )}
        <div className={cn(continued && 'flex items-end justify-between gap-3')}>
          <div className={cn('min-w-0', isAgent && 'border-s-2 border-primary-tint ps-2.5')}>{body}</div>
          {continued && <span className="shrink-0">{meta}</span>}
        </div>
        <Reactions t={t} message={message} onReact={(e) => actions.onReact(message, e)} />
        {thread}
        {notSent}
      </div>
      {bar}
      {sheetEl}
    </div>
  );
}

/**
 * Press and hold for half a second opens the actions; a sideways swipe of
 * more than 64px replies. Touch and pen only: a mouse has the hover bar.
 */
function useTouchActions(onHold: () => void, onSwipe: () => void) {
  const start = useRef<{ x: number; y: number; at: number } | null>(null);
  const timer = useRef(0);
  const [dx, setDx] = useState(0);
  const moved = useRef(0);
  const clear = () => {
    window.clearTimeout(timer.current);
    start.current = null;
    moved.current = 0;
    setDx(0);
  };
  return {
    style: dx !== 0 ? { transform: `translateX(${dx}px)`, transition: 'none' } : undefined,
    handlers: {
      onPointerDown: (e: ReactPointerEvent) => {
        if (e.pointerType === 'mouse') return;
        start.current = { x: e.clientX, y: e.clientY, at: Date.now() };
        timer.current = window.setTimeout(() => {
          if (start.current) {
            onHold();
            clear();
          }
        }, 500);
      },
      onPointerMove: (e: ReactPointerEvent) => {
        const s = start.current;
        if (!s) return;
        const x = e.clientX - s.x;
        const y = e.clientY - s.y;
        if (Math.abs(y) > 12 && Math.abs(y) > Math.abs(x)) {
          clear();
          return;
        }
        if (Math.abs(x) > 8) window.clearTimeout(timer.current);
        moved.current = x;
        setDx(Math.max(-80, Math.min(80, x)));
      },
      onPointerUp: () => {
        if (start.current && Math.abs(moved.current) > 64) onSwipe();
        clear();
      },
      onPointerCancel: clear,
      onContextMenu: (e: React.MouseEvent) => {
        // A long press on a phone shows our actions, not the browser's menu.
        if (start.current) e.preventDefault();
      },
    },
  };
}

/** The phone's actions for a message (UC.13): six reactions on top, then the actions. */
function ActionSheet({
  t,
  open,
  onOpenChange,
  message,
  actions,
  inThread,
}: {
  t: TranslateFn;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  message: ChatMessage;
  actions: MessageActions;
  inThread: boolean;
}) {
  const [confirmDelete, setConfirmDelete] = useState(false);
  const run = (fn: () => void) => {
    onOpenChange(false);
    fn();
  };
  const row = 'flex h-12 w-full items-center gap-3 rounded-control px-2 text-start text-lg hover:bg-muted';
  return (
    <>
      <Sheet open={open} onOpenChange={onOpenChange}>
        <SheetContent side="bottom" closeLabel={t('action.close', 'Close')} className="gap-2 rounded-t-2xl pb-[calc(1rem+env(safe-area-inset-bottom))]">
          <SheetHeader className="sr-only">
            <SheetTitle>{t('msg.actions', 'Message actions')}</SheetTitle>
            <SheetDescription>{messageWords(message, t).slice(0, 80)}</SheetDescription>
          </SheetHeader>
          <div aria-hidden="true" className="mx-auto h-1 w-10 rounded-full bg-border" />
          <div className="flex justify-between px-2 py-2">
            {MORE_REACTIONS.slice(0, 6).map((e) => (
              <button key={e} type="button" className="grid size-12 place-items-center rounded-full text-2xl hover:bg-muted" aria-label={t('msg.reactWith', 'React with {emoji}', { emoji: e })} onClick={() => run(() => actions.onReact(message, e))}>
                <span aria-hidden="true">{e}</span>
              </button>
            ))}
          </div>
          <button type="button" className={row} onClick={() => run(() => actions.onReply(message))}>
            <Icon name="undo" size={20} />
            {t('msg.reply', 'Reply')}
          </button>
          {!inThread && (
            <button type="button" className={row} onClick={() => run(() => actions.onThread(message))}>
              <Icon name="comment" size={20} />
              {t('msg.replyThread', 'Reply in thread')}
            </button>
          )}
          <button type="button" className={row} onClick={() => run(() => actions.onPin(message, !message.pinned))}>
            <Icon name="star" size={20} />
            {message.pinned ? t('msg.unpin', 'Unpin') : t('msg.pin', 'Pin to the top')}
          </button>
          <button type="button" className={row} onClick={() => run(() => actions.onCopy(message))}>
            <Icon name="copy" size={20} />
            {t('msg.copy', 'Copy text')}
          </button>
          {actions.onUnread && !inThread && (
            <button type="button" className={row} onClick={() => run(() => actions.onUnread!(message))}>
              <Icon name="mail" size={20} />
              {t('msg.unread', 'Mark unread')}
            </button>
          )}
          {actions.onSave && (
            <button type="button" className={row} onClick={() => run(() => actions.onSave!(message, !actions.saved?.has(message.id)))}>
              <Icon name={actions.saved?.has(message.id) ? 'check' : 'archive'} size={20} />
              {actions.saved?.has(message.id) ? t('msg.unsave', 'Remove from Later') : t('msg.save', 'Save for later')}
            </button>
          )}
          {actions.onRemind && (
            <button type="button" className={row} onClick={() => run(() => actions.onRemind!(message))}>
              <Icon name="clock" size={20} />
              {t('msg.remind', 'Remind me')}
            </button>
          )}
          {actions.onTask && (
            <button type="button" className={row} onClick={() => run(() => actions.onTask!(message))}>
              <Icon name="list-todo" size={20} />
              {t('msg.taskShort', 'Turn into a task')}
            </button>
          )}
          {actions.onForward && (
            <button type="button" className={row} onClick={() => run(() => actions.onForward!(message))}>
              <Icon name="send" size={20} />
              {t('msg.forwardShort', 'Forward')}
            </button>
          )}
          {actions.onRemovePreview && removable(message) && (
            <button type="button" className={row} onClick={() => run(() => actions.onRemovePreview!(message))}>
              <Icon name="close" size={20} />
              {t('msg.removePreview', 'Remove the link preview')}
            </button>
          )}
          {message.can_edit && (
            <button type="button" className={row} onClick={() => run(() => actions.onEdit(message))}>
              <Icon name="edit" size={20} />
              {t('msg.edit', 'Edit')}
            </button>
          )}
          {message.can_delete && (
            <button
              type="button"
              className={cn(row, 'text-destructive')}
              onClick={() => {
                onOpenChange(false);
                setConfirmDelete(true);
              }}
            >
              <Icon name="delete" size={20} />
              {t('msg.delete', 'Delete')}
            </button>
          )}
        </SheetContent>
      </Sheet>
      <ConfirmAction
        open={confirmDelete}
        onOpenChange={setConfirmDelete}
        title={t('delete.title', 'Delete this message?')}
        description={t(
          'delete.body',
          'Everyone in this chat will see “This message was deleted”. You can delete for everyone up to 2 days after sending.'
        )}
        confirmLabel={t('delete.confirm', 'Delete for everyone')}
        cancelLabel={t('delete.keep', 'Keep it')}
        variant="destructive"
        onConfirm={() => actions.onDelete(message)}
      />
    </>
  );
}

/** "Ahmad is typing…" under the last message (UC.11). */
export function TypingLine({ t, names }: { t: TranslateFn; names: string[] }) {
  if (names.length === 0) return null;
  const first = names.map((n) => n.split(' ')[0]);
  const text =
    first.length === 1
      ? t('typing.one', '{name} is typing…', { name: first[0] })
      : first.length === 2
        ? t('typing.two', '{a} and {b} are typing…', { a: first[0], b: first[1] })
        : t('typing.many', 'Several people are typing…');
  return (
    <p className="flex items-center gap-2 text-sm text-muted-foreground" aria-live="polite">
      <span className="inline-flex gap-1 rounded-full bg-muted px-2.5 py-1.5" aria-hidden="true">
        <span className="size-1.5 animate-pulse rounded-full bg-muted-foreground" />
        <span className="size-1.5 animate-pulse rounded-full bg-muted-foreground [animation-delay:150ms]" />
        <span className="size-1.5 animate-pulse rounded-full bg-muted-foreground [animation-delay:300ms]" />
      </span>
      {text}
    </p>
  );
}

/** The line above the first unread message, with how many are new. */
export function NewLine({ t, count }: { t: TranslateFn; count: number }) {
  return (
    <div className="flex items-center gap-3 py-1 text-sm font-medium text-primary" role="separator">
      <span className="h-px flex-1 bg-primary" />
      {t('thread.new', '{count} new', { count: String(count) })}
      <span className="h-px flex-1 bg-primary" />
    </div>
  );
}

/** The day the lines under it were written. */
export function DayLine({ label }: { label: string }) {
  return (
    <div className="flex items-center gap-3 py-1 text-sm text-muted-foreground" role="separator" aria-label={label}>
      <span className="h-px flex-1 bg-border" />
      {label}
      <span className="h-px flex-1 bg-border" />
    </div>
  );
}

/** The pinned bar under the header: the newest pin, and how many more (UC.8). */
export function PinnedBar({ t, pinned, onOpen }: { t: TranslateFn; pinned: ChatMessage[]; onOpen: (id: number) => void }) {
  if (pinned.length === 0) return null;
  const top = pinned[0];
  return (
    <button
      type="button"
      onClick={() => onOpen(top.id)}
      className="flex w-full items-center gap-2 border-b border-border bg-card px-4 py-2 text-start text-sm hover:bg-muted"
    >
      <Icon name="star" size={14} />
      <b className="font-semibold">{t('pinned.label', 'Pinned')}</b>
      <span dir="auto" className="min-w-0 flex-1 truncate text-start">
        {plainChatText(messageWords(top, t)) || attachmentsLine(t, top.attachments)}
      </span>
      {pinned.length > 1 && <span className="shrink-0 text-muted-foreground">{t('pinned.more', '{count} more', { count: String(pinned.length - 1) })}</span>}
    </button>
  );
}

/** Above the message box while replying or editing, with a way out (UC.9, UC.12). */
export function ComposerBanner({ title, text, onClose, closeLabel, tone }: { title: string; text: string; onClose: () => void; closeLabel: string; tone: 'reply' | 'edit' }) {
  return (
    <div className={cn('flex items-start gap-2 rounded-control border-s-[3px] bg-muted px-3 py-1.5', tone === 'edit' ? 'border-warning' : 'border-primary')}>
      <div className="min-w-0 flex-1">
        <p className={cn('text-sm font-medium', tone === 'edit' ? 'text-warning-text' : 'text-primary')}>{title}</p>
        <p dir="auto" className="truncate text-start text-sm text-muted-foreground">
          {text}
        </p>
      </div>
      <Button type="button" variant="ghost" size="icon-sm" aria-label={closeLabel} onClick={onClose}>
        <Icon name="close" size={14} />
      </Button>
    </div>
  );
}
