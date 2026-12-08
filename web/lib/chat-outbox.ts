/**
 * Messages on their way (design section 47 §4, WHIT-1495). A message shows in
 * the chat the moment it is sent and is delivered from here, so moving to
 * another chat or reloading the page does not lose it. Each carries an id of its
 * own: the server returns the message it already has rather than posting twice.
 *
 * Kept on this device per person until delivered, and gone when they sign out.
 */

import { useMemo, useSyncExternalStore } from 'react';
import type { ChatAttachment, ChatMention, ChatMessage, ChatQuote } from './chat-wire';

const PREFIX = 'whity:chat-outbox:';
/** Waits before trying again when the server could not be reached. */
export const OUTBOX_RETRY_MS = [2_000, 5_000];
/** Older than this after a reload, a message waits for the person to say so. */
const STALE_MS = 10 * 60_000;

export interface OutboxItem {
  id: string;
  /** Whose it is: the profile it is sent as. */
  from: number;
  chatId: number;
  threadRoot: number | null;
  alsoToChat: boolean;
  text: string;
  mentions: ChatMention[];
  replyTo: ChatQuote | null;
  attachments: ChatAttachment[];
  at: string;
  status: 'sending' | 'failed';
  /** The server's own reason, when it gave one. */
  error?: string;
}

/** Sends one; throws with a `status` (0 or none: it never got there). */
export type OutboxSend = (item: OutboxItem) => Promise<ChatMessage>;

let items: OutboxItem[] = [];
const loadedFor = new Set<number>();
const running = new Set<string>();
const changed = new Set<() => void>();
const delivered = new Set<(m: ChatMessage, item: OutboxItem) => void>();

const keyOf = (i: OutboxItem) => `${PREFIX}${i.from}:${i.id}`;
const lane = (i: Pick<OutboxItem, 'from' | 'chatId' | 'threadRoot'>) => `${i.from}:${i.chatId}:${i.threadRoot ?? ''}`;

function update(next: OutboxItem[]): void {
  items = next;
  changed.forEach((fn) => fn());
}

function save(item: OutboxItem): void {
  try {
    window.localStorage.setItem(keyOf(item), JSON.stringify(item));
  } catch {
    // Storage off or full: it is still sent, only a reload would lose it.
  }
}

function forget(item: OutboxItem): void {
  try {
    window.localStorage.removeItem(keyOf(item));
  } catch {
    // Storage off: nothing was kept.
  }
}

function patch(id: string, change: Partial<OutboxItem>): void {
  update(
    items.map((i) => {
      if (i.id !== id) return i;
      const next = { ...i, ...change };
      save(next);
      return next;
    })
  );
}

/** One at a time per chat or thread, so they arrive in the order written. */
async function run(where: string, send: OutboxSend): Promise<void> {
  if (running.has(where)) return;
  running.add(where);
  try {
    for (;;) {
      const item = items.find((i) => lane(i) === where && i.status === 'sending');
      if (!item) return;
      await deliver(item, send);
    }
  } finally {
    running.delete(where);
  }
}

async function deliver(item: OutboxItem, send: OutboxSend): Promise<void> {
  for (let attempt = 0; ; attempt++) {
    try {
      const message = await send(item);
      // Removed or signed out meanwhile: it is sent, and nothing here to update.
      if (!items.some((i) => i.id === item.id)) return;
      delivered.forEach((fn) => fn(message, item));
      removeFromOutbox(item.id);
      return;
    } catch (e) {
      if (!items.some((i) => i.id === item.id)) return;
      const status = Number((e as { status?: number })?.status ?? 0);
      const passing = status === 0 || status === 429 || status >= 500;
      if (!passing || attempt >= OUTBOX_RETRY_MS.length) {
        patch(item.id, { status: 'failed', error: passing ? undefined : e instanceof Error ? e.message : undefined });
        return;
      }
      await new Promise((resolve) => setTimeout(resolve, OUTBOX_RETRY_MS[attempt]));
      if (!items.some((i) => i.id === item.id)) return;
    }
  }
}

function newId(): string {
  // randomUUID needs a secure page; a plain-http install has getRandomValues.
  return Array.from(window.crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
}

export function sendFromOutbox(message: Omit<OutboxItem, 'id' | 'at' | 'status' | 'error'>, send: OutboxSend): void {
  const item: OutboxItem = { ...message, id: newId(), at: new Date().toISOString(), status: 'sending' };
  save(item);
  update([...items, item]);
  void run(lane(item), send);
}

export function retryFromOutbox(id: string, send: OutboxSend): void {
  const item = items.find((i) => i.id === id);
  if (!item) return;
  patch(id, { status: 'sending', error: undefined });
  void run(lane(item), send);
}

export function removeFromOutbox(id: string): void {
  const item = items.find((i) => i.id === id);
  if (!item) return;
  forget(item);
  update(items.filter((i) => i.id !== id));
}

/** After a reload: what this person had on its way carries on. */
export function resumeOutbox(from: number, send: OutboxSend): void {
  if (loadedFor.has(from)) return;
  loadedFor.add(from);
  const kept: OutboxItem[] = [];
  try {
    for (const key of Object.keys(window.localStorage).filter((k) => k.startsWith(`${PREFIX}${from}:`))) {
      const item = JSON.parse(window.localStorage.getItem(key) ?? 'null') as OutboxItem | null;
      if (item && typeof item.id === 'string' && typeof item.text === 'string' && !items.some((i) => i.id === item.id)) {
        kept.push(Date.now() - Date.parse(item.at) > STALE_MS ? { ...item, status: 'failed' } : item);
      }
    }
  } catch {
    // Storage off or unreadable: nothing to carry on.
  }
  if (kept.length === 0) return;
  update([...items, ...kept].sort((a, b) => a.at.localeCompare(b.at)));
  new Set(kept.map(lane)).forEach((where) => void run(where, send));
}

/** Told each time one arrives, wherever the reader is by then. */
export function onDelivered(fn: (m: ChatMessage, item: OutboxItem) => void): () => void {
  delivered.add(fn);
  return () => void delivered.delete(fn);
}

/** Signing out: the next person on this device neither sees nor sends them. */
export function forgetOutbox(): void {
  loadedFor.clear();
  update([]);
  try {
    Object.keys(window.localStorage)
      .filter((k) => k.startsWith(PREFIX))
      .forEach((k) => window.localStorage.removeItem(k));
  } catch {
    // Storage off: nothing was kept.
  }
}

const NONE: OutboxItem[] = [];

/** This person's messages on their way to one chat, or one thread in it. */
export function useOutbox(from: number, chatId: number, threadRoot: number | null = null): OutboxItem[] {
  const all = useSyncExternalStore(
    (fn) => {
      changed.add(fn);
      return () => void changed.delete(fn);
    },
    () => items,
    () => NONE
  );
  return useMemo(() => {
    const mine = all.filter((i) => i.from === from && i.chatId === chatId && i.threadRoot === threadRoot);
    return mine.length === 0 ? NONE : mine;
  }, [all, from, chatId, threadRoot]);
}

/** One on its way, as the line the chat draws. */
export function outboxMessage(item: OutboxItem, myName: string): ChatMessage {
  return {
    // Never a real id; negative, so nothing takes it for one.
    id: -Date.parse(item.at),
    chat_id: item.chatId,
    kind: 'message',
    body: item.text,
    author: { type: 'person', profile_id: item.from, name: myName },
    mentions: item.mentions,
    status: 'posted',
    waiting_for: null,
    can_decide: false,
    proposal: null,
    event: null,
    created_at: item.at,
    reply_to: item.replyTo,
    thread_root_id: item.threadRoot,
    in_chat: true,
    thread: null,
    reactions: [],
    attachments: item.attachments,
    block: null,
    pinned: false,
    edited: false,
    deleted: false,
    can_edit: false,
    can_delete: false,
    client_id: item.id,
  };
}
