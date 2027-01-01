/**
 * Team chat calls (`/api/v1/chat/…`). Errors come back as plain-words
 * messages: the server's own sentence for a refusal, ours otherwise.
 */

import { deviceTimeZone } from '@whity/features/datetime';
import type { ChatAttachment, ChatBlockedSender, ChatBot, ChatChannelEvent, ChatDetail, ChatRecordBlock, CustomerBlockOptions, ChatChannelList, ChatDirectory, ChatFollowedThread, ChatCommandAnswer, ChatFoundPage, ChatInbox, ChatLater, ChatLayoutChoice, ChatMention, ChatMessage, ChatMode, ChatNotify, ChatPluginCommand, ChatReads, ChatState, ChatStatus, ChatSections, ChatSummary, ChatLink, ChatWebhook, ChatWebhookMade } from '@/lib/chat-wire';

/** What can be changed about a channel; the server decides who may change what. */
export interface ChannelChanges {
  title?: string;
  topic?: string;
  posting?: 'all' | 'managers';
  default?: boolean;
  visibility?: 'private';
  archived?: boolean;
}

/** What to search every chat for. */
export interface SearchAsked {
  q: string;
  from: { id: number; name: string } | null;
  in: { id: number; name: string } | null;
  /** Days, as YYYY-MM-DD: from this one on, and before this one. */
  after: string;
  before: string;
  file: boolean;
}

type ApiClient = (path: string, init?: RequestInit) => Promise<Response>;

export class ChatError extends Error {
  constructor(
    message: string,
    readonly status: number,
    /** Why, as the server names it, and what the words for it need. */
    readonly why: Readonly<Record<string, unknown>> = {}
  ) {
    super(message);
  }
}

/** A refusal another client already read: the server's sentence, and why. */
export function chatRefused(status: number, answer: unknown): ChatError {
  const body = (answer ?? {}) as { error?: unknown; details?: Record<string, unknown> };

  return new ChatError(status < 500 && typeof body.error === 'string' ? body.error : '', status, body.details);
}

async function whole<T>(api: ApiClient, path: string, init?: RequestInit): Promise<T> {
  const response = await api(path, init);
  const body = (await response.json().catch(() => null)) as (T & { error?: string; details?: Record<string, unknown> }) | null;
  if (!response.ok) {
    const plain = response.status >= 400 && response.status < 500 && body?.error ? body.error : '';
    throw new ChatError(plain, response.status, body?.details);
  }
  return body as T;
}

async function call<T>(api: ApiClient, path: string, init?: RequestInit): Promise<T> {
  return (await whole<{ data?: T }>(api, path, init))?.data as T;
}

function json(method: string, body: unknown): RequestInit {
  return {
    method,
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  };
}

/** Errors carry the server's sentence for a refusal, or an empty message for the caller to word ({@link chatErrorText}). */
export function chatApi(api: ApiClient) {
  return {
    list: () => call<ChatSummary[]>(api, '/api/v1/chat/chats'),
    // One chat (UC.1): team chats and customer conversations in one list.
    inbox: () => whole<ChatInbox>(api, '/api/v1/chat/inbox'),
    pin: (id: number, pinned: boolean) => call<unknown>(api, `/api/v1/chat/inbox/${id}/pin`, json('POST', { pinned })),
    readCustomer: (id: number, messageId: number) => call<unknown>(api, `/api/v1/chat/inbox/${id}/read`, json('POST', { message_id: messageId })),
    show: (id: number) => call<ChatDetail>(api, `/api/v1/chat/chats/${id}`),
    after: (id: number, after: number) => call<ChatMessage[]>(api, `/api/v1/chat/chats/${id}/messages?after=${after}`),
    before: (id: number, before: number, limit?: number) =>
      call<ChatMessage[]>(api, `/api/v1/chat/chats/${id}/messages?before=${before}${limit ? `&limit=${limit}` : ''}`),
    post: (
      id: number,
      body: string,
      mentions: Pick<ChatMention, 'type' | 'id'>[],
      extra: { reply_to?: number; thread_root?: number; also_to_chat?: boolean; attachments?: number[]; block?: Record<string, unknown>; client_id?: string } = {}
    ) => call<ChatMessage>(api, `/api/v1/chat/chats/${id}/messages`, json('POST', { body, mentions, ...extra })),
    // The parts of a message (UC.6–UC.12).
    state: (id: number, after: number, since: string | null) =>
      call<ChatState>(api, `/api/v1/chat/chats/${id}/state?after=${after}${since ? `&since=${encodeURIComponent(since)}` : ''}`),
    edit: (messageId: number, body: string) => call<ChatMessage>(api, `/api/v1/chat/messages/${messageId}`, json('PATCH', { body })),
    deleteMessage: (messageId: number) => call<ChatMessage>(api, `/api/v1/chat/messages/${messageId}`, { method: 'DELETE' }),
    react: (messageId: number, emoji: string) => call<ChatMessage>(api, `/api/v1/chat/messages/${messageId}/reactions`, json('POST', { emoji })),
    pinMessage: (messageId: number, pinned: boolean) => call<ChatMessage>(api, `/api/v1/chat/messages/${messageId}/pin`, json('POST', { pinned })),
    // Keeping up (WHIT-1498): search in every chat, followed threads, mark unread.
    searchEverywhere: (asked: SearchAsked, cursor?: number) => {
      const query = new URLSearchParams({ q: asked.q.trim(), tz: deviceTimeZone() ?? '' });
      if (asked.from !== null) query.set('from', String(asked.from.id));
      if (asked.in !== null) query.set('in', String(asked.in.id));
      if (asked.after !== '') query.set('after', asked.after);
      if (asked.before !== '') query.set('before', asked.before);
      if (asked.file) query.set('has', 'file');
      if (cursor !== undefined) query.set('cursor', String(cursor));
      return whole<ChatFoundPage>(api, `/api/v1/chat/search?${query.toString()}`);
    },
    threads: (unreadOnly: boolean, cursor?: number) => {
      const query = new URLSearchParams({ ...(unreadOnly ? { unread: '1' } : {}), ...(cursor !== undefined ? { cursor: String(cursor) } : {}) });
      return whole<{ data: ChatFollowedThread[]; more: boolean }>(api, `/api/v1/chat/threads?${query.toString()}`);
    },
    followThread: (messageId: number, following: boolean) => call<unknown>(api, `/api/v1/chat/messages/${messageId}/follow`, json('PUT', { following })),
    readThread: (messageId: number, upTo: number) => call<unknown>(api, `/api/v1/chat/messages/${messageId}/thread-read`, json('POST', { message_id: upTo })),
    markUnread: (messageId: number) => call<unknown>(api, `/api/v1/chat/messages/${messageId}/unread`, { method: 'POST' }),
    thread: (messageId: number) => call<{ root: ChatMessage; replies: ChatMessage[]; following?: boolean; read_to?: number | null }>(api, `/api/v1/chat/messages/${messageId}/thread`),
    search: (id: number, q: string, from: number | null) =>
      call<ChatMessage[]>(api, `/api/v1/chat/chats/${id}/search?q=${encodeURIComponent(q)}${from ? `&from=${from}` : ''}`),
    // Start a customer chat by email (UC.1); the reply comes back to Chat.
    messageCustomer: (to: string, name: string, body: string) =>
      call<{ id: number; conversation_id: number }>(api, '/api/v1/messages/conversations', json('POST', { to, channel: 'email', ...(name ? { name } : {}), body })),
    // Forward and customer blocks (UC.5, UC.9, UC.10).
    forward: (messageId: number, chatId: number) => call<ChatMessage>(api, `/api/v1/chat/messages/${messageId}/forward`, json('POST', { chat_id: chatId })),
    customerBlockOptions: (id: number) => call<CustomerBlockOptions>(api, `/api/v1/chat/inbox/${id}/block-options`),
    sendCustomerBlock: (id: number, body: Record<string, unknown>) => call<unknown>(api, `/api/v1/chat/inbox/${id}/send-block`, json('POST', body)),
    /** Whity Pay answers only when it is installed and set up for this workspace. */
    paymentsAvailable: async (): Promise<boolean> => {
      try {
        const response = await api('/api/v1/whity-pay/workspace/setup');
        return response.ok;
      } catch {
        return false;
      }
    },
    createPayment: (amount: string, currency: string, description: string) =>
      call<{ reference: string; url: string }>(
        api,
        '/api/v1/whity-pay/workspace/payments',
        json('POST', { amount, currency, description, return_url: `${window.location.origin}/` })
      ),
    // Mute, blocking and bots (UC.4, UC.8, UC.12).
    mute: (id: number, muted: boolean) => call<unknown>(api, `/api/v1/chat/inbox/${id}/mute`, json('POST', { muted })),
    blockStatus: (id: number) => call<ChatBlockedSender | null>(api, `/api/v1/chat/inbox/${id}/block`),
    block: (id: number, reportSpam: boolean) => call<ChatBlockedSender>(api, `/api/v1/chat/inbox/${id}/block`, json('POST', { report_spam: reportSpam })),
    blocked: () => call<ChatBlockedSender[]>(api, '/api/v1/chat/blocked'),
    unblock: (id: number) => call<unknown>(api, `/api/v1/chat/blocked/${id}`, { method: 'DELETE' }),
    bots: () => call<ChatBot[]>(api, '/api/v1/chat/bots'),
    saveBot: (kind: ChatBot['kind'], enabled: boolean, settings: Record<string, unknown>) =>
      call<ChatBot>(api, `/api/v1/chat/bots/${kind}`, json('PUT', { enabled, settings })),
    // Blocks inside messages (UC.5).
    vote: (messageId: number, choices: number[]) => call<ChatMessage>(api, `/api/v1/chat/messages/${messageId}/vote`, json('POST', { choices })),
    records: (type: 'booking' | 'document', q: string) =>
      call<ChatRecordBlock[]>(api, `/api/v1/chat/records?type=${type}&q=${encodeURIComponent(q)}`),
    // Files, photos and voice (UC.10).
    transcribe: (attachmentId: number, transcript: string) =>
      call<unknown>(api, `/api/v1/chat/attachments/${attachmentId}`, json('PATCH', { transcript })),
    media: (id: number, kind: 'photos' | 'files' | null) =>
      call<ChatAttachment[]>(api, `/api/v1/chat/chats/${id}/media${kind ? `?kind=${kind}` : ''}`),
    typing: (id: number) => call<unknown>(api, `/api/v1/chat/chats/${id}/typing`, { method: 'POST' }),
    // Live chat (WHIT-1495): say you have Whity open, and see who else does.
    here: () => call<{ active: number[]; statuses?: ChatStatus[] }>(api, '/api/v1/chat/active', { method: 'POST' }),
    // Notification levels, keywords and status (WHIT-1499).
    notify: (id: number, level: ChatNotify) => call<unknown>(api, `/api/v1/chat/inbox/${id}/notify`, json('PUT', { level })),
    setStatus: (status: { emoji: string; text: string; until: string | null; paused: boolean }) =>
      call<{ statuses: ChatStatus[] }>(api, '/api/v1/chat/status', json('PUT', status)),
    clearStatus: () => call<{ statuses: ChatStatus[] }>(api, '/api/v1/chat/status', { method: 'DELETE' }),
    keywords: () => call<{ keywords: string[] }>(api, '/api/v1/chat/keywords'),
    setKeywords: (keywords: string[]) => call<{ keywords: string[] }>(api, '/api/v1/chat/keywords', json('PUT', { keywords })),
    // For later (WHIT-1500): saved messages, reminders, send later and drafts.
    later: () => call<ChatLater>(api, '/api/v1/chat/later'),
    save: (messageId: number, remindAt: string | null) => call<unknown>(api, `/api/v1/chat/messages/${messageId}/saved`, json('PUT', { remind_at: remindAt })),
    unsave: (messageId: number) => call<unknown>(api, `/api/v1/chat/messages/${messageId}/saved`, { method: 'DELETE' }),
    addReminder: (chatId: number, body: string, at: string) => call<{ id: number }>(api, '/api/v1/chat/reminders', json('POST', { chat_id: chatId, body, at })),
    moveReminder: (id: number, at: string) => call<unknown>(api, `/api/v1/chat/reminders/${id}`, json('PATCH', { at })),
    reminderDone: (id: number) => call<unknown>(api, `/api/v1/chat/reminders/${id}`, { method: 'DELETE' }),
    // Commands that plugins add (WHIT-1503); each is the plugin's own route.
    commands: () => call<ChatPluginCommand[]>(api, '/api/v1/chat/commands'),
    runCommand: async (route: string, asked: { text: string; chat_id: number; thread_root: number | null }): Promise<ChatCommandAnswer> => {
      const answer = await call<{ text?: unknown; share?: unknown } | undefined>(api, route, json('POST', asked));
      const text = typeof answer?.text === 'string' ? answer.text.trim().slice(0, 4000) : '';
      // An answer with no words is not one.
      if (text === '') throw new ChatError('', 502);
      return { text, share: answer?.share === true };
    },
    schedule: (id: number, message: { body: string; at: string; mentions: ChatMention[]; thread_root?: number; also_to_chat?: boolean; attachments?: number[] }) =>
      call<{ id: number }>(api, `/api/v1/chat/chats/${id}/scheduled`, json('POST', message)),
    reschedule: (scheduledId: number, change: { body?: string; at?: string }) => call<unknown>(api, `/api/v1/chat/scheduled/${scheduledId}`, json('PATCH', change)),
    cancelScheduled: (scheduledId: number) => call<unknown>(api, `/api/v1/chat/scheduled/${scheduledId}`, { method: 'DELETE' }),
    sendScheduled: (scheduledId: number) => call<ChatMessage>(api, `/api/v1/chat/scheduled/${scheduledId}/send`, { method: 'POST' }),
    draft: (id: number, threadRoot: number | null, draft: { text: string; mentions: ChatMention[] }) =>
      call<unknown>(api, `/api/v1/chat/chats/${id}/draft`, json('PUT', { body: draft.text, mentions: draft.mentions, ...(threadRoot !== null ? { thread_root: threadRoot } : {}) })),
    layout: () => call<{ layout: ChatLayoutChoice; show_active?: boolean; sections?: ChatSections }>(api, '/api/v1/chat/preferences'),
    showActive: (shows: boolean) => call<unknown>(api, '/api/v1/chat/preferences', json('PUT', { show_active: shows })),
    setLayout: (layout: ChatLayoutChoice) => call<{ layout: ChatLayoutChoice }>(api, '/api/v1/chat/preferences', json('PUT', { layout })),
    setSections: (sections: ChatSections) => call<unknown>(api, '/api/v1/chat/preferences', json('PUT', { sections })),
    // Channels (WHIT-1496).
    channels: (q: string, archived = false) => whole<ChatChannelList>(api, `/api/v1/chat/channels?q=${encodeURIComponent(q.trim())}${archived ? '&archived=1' : ''}`),
    createChannel: (title: string, topic: string, visibility: 'public' | 'private', people: number[]) =>
      call<ChatDetail>(api, '/api/v1/chat/chats', json('POST', { type: 'channel', title, topic, visibility, people })),
    joinChannel: (id: number) => call<ChatDetail>(api, `/api/v1/chat/chats/${id}/join`, { method: 'POST' }),
    changeChannel: (id: number, changes: ChannelChanges) => call<ChatDetail>(api, `/api/v1/chat/chats/${id}`, json('PATCH', changes)),
    channelEvents: (id: number) => call<ChatChannelEvent[]>(api, `/api/v1/chat/chats/${id}/events`),
    setChannelEvents: (id: number, events: string[]) => call<ChatChannelEvent[]>(api, `/api/v1/chat/chats/${id}/events`, json('PUT', { events })),
    webhooks: (id: number) => call<ChatWebhook[]>(api, `/api/v1/chat/chats/${id}/webhooks`),
    addWebhook: (id: number, name: string) => call<ChatWebhookMade>(api, `/api/v1/chat/chats/${id}/webhooks`, json('POST', { name })),
    deleteWebhook: (id: number, webhook: number) => call<unknown>(api, `/api/v1/chat/chats/${id}/webhooks/${webhook}`, { method: 'DELETE' }),
    setForWorkspace: (choice: { admins_only?: boolean; link_previews?: boolean }) => call<unknown>(api, '/api/v1/chat/channels/settings', json('PUT', choice)),
    removePreview: (messageId: number) => call<ChatMessage>(api, `/api/v1/chat/messages/${messageId}/preview`, { method: 'DELETE' }),
    read: (id: number, messageId: number) => call<unknown>(api, `/api/v1/chat/chats/${id}/read`, json('POST', { message_id: messageId })),
    // WHIT-1077: no push for this chat while it is open in a focused window.
    focus: (id: number, focused: boolean) => call<unknown>(api, `/api/v1/chat/chats/${id}/focus`, json('POST', { focused })),
    createGroup: (title: string, people: number[], link: ChatLink | null) =>
      call<ChatDetail>(
        api,
        '/api/v1/chat/chats',
        json('POST', {
          type: 'group',
          title,
          people,
          ...(link ? { link } : {}),
        })
      ),
    // C2 (WHIT-1135): the group chat linked to a record, found or made. 200 when it existed, 201 when new.
    discuss: (link: ChatLink) =>
      whole<{ data: ChatDetail; created: boolean }>(api, '/api/v1/chat/chats/discuss', json('POST', { link })),
    direct: (target: { profile_id: number } | { agent_id: number }) => call<ChatDetail>(api, '/api/v1/chat/chats', json('POST', { type: 'direct', ...target })),
    addPerson: (id: number, profileId: number) => call<ChatDetail>(api, `/api/v1/chat/chats/${id}/members`, json('POST', { profile_id: profileId })),
    addAgent: (id: number, agentId: number, worksFor: number, reads: ChatReads, actions: Record<string, ChatMode>) =>
      call<ChatDetail>(
        api,
        `/api/v1/chat/chats/${id}/members`,
        json('POST', {
          agent_id: agentId,
          works_for: worksFor,
          reads,
          actions,
        })
      ),
    remove: (id: number, memberId: number) => call<unknown>(api, `/api/v1/chat/chats/${id}/members/${memberId}`, { method: 'DELETE' }),
    decide: (messageId: number, approve: boolean) =>
      call<ChatMessage>(api, `/api/v1/chat/messages/${messageId}/${approve ? 'approve' : 'decline'}`, { method: 'POST' }),
    directory: (q: string) => call<ChatDirectory>(api, `/api/v1/chat/directory?q=${encodeURIComponent(q)}`),
  };
}

export type ChatApi = ReturnType<typeof chatApi>;

/**
 * Upload one file to a chat with progress (UC.11: progress on the message).
 * XMLHttpRequest, because fetch reports no upload progress; it goes through
 * the same origin and cookie as every other call.
 */
export function uploadToChat(
  chatId: number,
  file: Blob,
  name: string,
  meta: { duration_ms?: number; width?: number; height?: number },
  onProgress: (fraction: number) => void
): Promise<ChatAttachment> {
  return new Promise((resolve, reject) => {
    const query = Object.entries(meta)
      .filter(([, v]) => typeof v === 'number' && v > 0)
      .map(([k, v]) => `${k}=${Math.round(v as number)}`)
      .join('&');
    const xhr = new XMLHttpRequest();
    xhr.open('POST', `/api/v1/chat/chats/${chatId}/attachments${query ? `?${query}` : ''}`);
    xhr.withCredentials = true;
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.upload.onprogress = (e) => {
      if (e.lengthComputable) onProgress(e.loaded / e.total);
    };
    xhr.onload = () => {
      let body: { data?: ChatAttachment; error?: string; details?: Record<string, unknown> } | null = null;
      try {
        body = JSON.parse(xhr.responseText) as { data?: ChatAttachment; error?: string; details?: Record<string, unknown> };
      } catch {
        body = null;
      }
      if (xhr.status >= 200 && xhr.status < 300 && body?.data) resolve(body.data);
      else reject(new ChatError(xhr.status >= 400 && xhr.status < 500 && body?.error ? body.error : '', xhr.status, body?.details));
    };
    xhr.onerror = () => reject(new ChatError('', 0));
    const form = new FormData();
    form.append('file', file, name);
    xhr.send(form);
  });
}
