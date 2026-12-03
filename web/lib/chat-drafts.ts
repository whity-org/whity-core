/**
 * What someone was writing in a chat, kept on this device until it is sent
 * (design section 47 §3, WHIT-1492). A draft belongs to one person and one
 * chat or thread, and signing out removes them all.
 */

import type { ChatMention } from './chat-wire';

const PREFIX = 'whity:chat-draft:';

export interface ChatDraft {
  text: string;
  /** The people and agents picked from the mention list, so they are still told. */
  mentions: ChatMention[];
}

export function chatDraftKey(profileId: number, chatId: number, threadRoot?: number): string {
  return `${PREFIX}${profileId}:${chatId}${threadRoot ? `:${threadRoot}` : ''}`;
}

export function readChatDraft(key: string): ChatDraft {
  try {
    const saved = JSON.parse(window.localStorage.getItem(key) ?? 'null') as Partial<ChatDraft> | null;
    if (saved && typeof saved.text === 'string') {
      return { text: saved.text, mentions: Array.isArray(saved.mentions) ? saved.mentions : [] };
    }
  } catch {
    // Storage off or unreadable: start with an empty box.
  }
  return { text: '', mentions: [] };
}

export function saveChatDraft(key: string, draft: ChatDraft): void {
  try {
    if (draft.text.trim() === '') window.localStorage.removeItem(key);
    else window.localStorage.setItem(key, JSON.stringify(draft));
  } catch {
    // Storage off or full: the box still works, the draft is not kept.
  }
}

/** Signing out: the next person on this device finds none of them. */
export function forgetChatDrafts(): void {
  try {
    Object.keys(window.localStorage)
      .filter((k) => k.startsWith(PREFIX))
      .forEach((k) => window.localStorage.removeItem(k));
  } catch {
    // Storage off: nothing was kept.
  }
}
