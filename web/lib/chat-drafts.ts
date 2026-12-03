/**
 * What someone was writing in a chat, kept on this device until it is sent
 * (design section 47 §3, WHIT-1492), and on the server so it is there on their
 * other devices too (§6, WHIT-1500). A draft belongs to one person and one chat
 * or thread, and signing out removes them all from this device.
 *
 * What was written here last wins until the server has it. After that, what the
 * server has wins, so finishing or clearing a draft elsewhere clears it here.
 */

import type { ChatDraftKept, ChatMention } from './chat-wire';

const PREFIX = 'whity:chat-draft:';
/** The server hears about a draft once the typing pauses. */
export const DRAFT_PAUSE_MS = 1500;
/** The server lists this many at most; with more, a missing one may still be there. */
const LISTED = 100;

export interface ChatDraft {
  text: string;
  /** The people and agents picked from the mention list, so they are still told. */
  mentions: ChatMention[];
}

/** `synced`: the server has it as it is here. */
type Kept = ChatDraft & { synced?: boolean };

export type DraftSend = (chatId: number, threadRoot: number | null, draft: ChatDraft) => Promise<unknown>;

let send: DraftSend | null = null;
const waiting = new Map<string, ReturnType<typeof setTimeout>>();
/** When each draft last changed here or reached the server, so an older answer does not undo it. */
const touched = new Map<string, number>();
const listeners = new Set<(key: string) => void>();

export function chatDraftKey(profileId: number, chatId: number, threadRoot?: number): string {
  return `${PREFIX}${profileId}:${chatId}${threadRoot ? `:${threadRoot}` : ''}`;
}

function kept(key: string): Kept | null {
  try {
    const saved = JSON.parse(window.localStorage.getItem(key) ?? 'null') as Partial<Kept> | null;
    if (saved && typeof saved.text === 'string') {
      return { text: saved.text, mentions: Array.isArray(saved.mentions) ? saved.mentions : [], synced: saved.synced === true };
    }
  } catch {
    // Storage off or unreadable: start with an empty box.
  }
  return null;
}

function keep(key: string, draft: Kept | null): void {
  try {
    if (draft === null) window.localStorage.removeItem(key);
    else window.localStorage.setItem(key, JSON.stringify(draft));
  } catch {
    // Storage off or full: the box still works, the draft is not kept.
  }
}

function same(a: ChatDraft, b: ChatDraft): boolean {
  return a.text === b.text && JSON.stringify(a.mentions) === JSON.stringify(b.mentions);
}

export function readChatDraft(key: string): ChatDraft {
  const { text, mentions } = kept(key) ?? { text: '', mentions: [] };
  return { text, mentions };
}

export function saveChatDraft(key: string, draft: ChatDraft): void {
  const empty = draft.text.trim() === '';
  const next: ChatDraft = empty ? { text: '', mentions: [] } : draft;
  const was = kept(key);
  if (same(next, was ?? { text: '', mentions: [] })) return;
  touched.set(key, Date.now());
  // An emptied one is remembered until the server has heard.
  keep(key, empty && send === null ? null : next);
  push(key);
}

/** Sends a draft to the server once nothing more is typed. */
function push(key: string, after = DRAFT_PAUSE_MS): void {
  if (send === null) return;
  clearTimeout(waiting.get(key));
  waiting.set(
    key,
    setTimeout(() => deliver(key), after)
  );
}

function deliver(key: string): void {
  clearTimeout(waiting.get(key));
  waiting.delete(key);
  const draft = kept(key);
  if (send === null || draft === null || draft.synced) return;
  const [, chat, root] = key.slice(PREFIX.length).split(':').map(Number);
  send(chat, root || null, { text: draft.text, mentions: draft.mentions }).then(
    () => {
      const now = kept(key);
      if (now === null || !same(now, draft)) return;
      touched.set(key, Date.now());
      keep(key, draft.text === '' ? null : { ...draft, synced: true });
    },
    // Still here, and tried again when the list is next asked for.
    () => undefined
  );
}

/** Leaving Chat or the tab: what is waiting for a pause goes now. */
export function flushChatDrafts(): void {
  [...waiting.keys()].forEach(deliver);
}

/** While Chat is open, drafts go to the server this way; null when it closes. */
export function setDraftSend(next: DraftSend | null): void {
  if (next === null) flushChatDrafts();
  send = next;
}

/**
 * What the server has, asked for at `askedAt`: drafts from other devices come
 * in, and those finished there go. `chats` are the chats of this workspace;
 * drafts of another are left alone.
 */
export function mergeChatDrafts(profileId: number, drafts: readonly ChatDraftKept[], chats: ReadonlySet<number>, askedAt: number): void {
  const theirs = new Map(drafts.map((d) => [chatDraftKey(profileId, d.chat_id, d.thread_root ?? undefined), d]));
  let mine: string[] = [];
  try {
    mine = Object.keys(window.localStorage).filter((k) => k.startsWith(`${PREFIX}${profileId}:`) && chats.has(Number(k.split(':')[3])));
  } catch {
    return;
  }
  for (const key of new Set([...mine, ...theirs.keys()])) {
    const here = kept(key);
    if (here !== null && !here.synced) {
      if (!waiting.has(key)) push(key, 0);
      continue;
    }
    if ((touched.get(key) ?? 0) >= askedAt) continue;
    const there = theirs.get(key);
    if (there === undefined) {
      if (here === null || drafts.length >= LISTED) continue;
      keep(key, null);
    } else {
      const next = { text: there.body, mentions: there.mentions };
      if (here !== null && same(next, here)) continue;
      keep(key, { ...next, synced: true });
    }
    listeners.forEach((fn) => fn(key));
  }
}

/** Told when a draft changed because of another device. */
export function onDraftFromElsewhere(fn: (key: string) => void): () => void {
  listeners.add(fn);
  return () => void listeners.delete(fn);
}

/** Deleted on purpose, from the list of drafts. */
export function dropChatDraft(key: string): void {
  clearTimeout(waiting.get(key));
  waiting.delete(key);
  touched.set(key, Date.now());
  keep(key, null);
}

/** Signing out: the next person on this device finds none of them. */
export function forgetChatDrafts(): void {
  waiting.forEach((timer) => clearTimeout(timer));
  waiting.clear();
  touched.clear();
  try {
    Object.keys(window.localStorage)
      .filter((k) => k.startsWith(PREFIX))
      .forEach((k) => window.localStorage.removeItem(k));
  } catch {
    // Storage off: nothing was kept.
  }
}
