/**
 * Team chat, everyday use (design section 47 §3, WHIT-1492).
 *
 * What would go wrong unnoticed: older messages out of reach, one person's
 * lines under another's name, a draft shown to the next person or sent twice,
 * a mention picked by keyboard that tells nobody, and Up editing someone
 * else's message.
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

jest.mock('next/navigation', () => ({
  useRouter: () => ({ replace: jest.fn(), push: jest.fn() }),
  useSearchParams: () => new URLSearchParams('c=4'),
}));
const mockApiFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  apiFetch: (...args: unknown[]) => mockApiFetch(...args),
  api: { GET: jest.fn(() => new Promise(() => undefined)) },
}));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 7, profile_id: 7 } }) }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ has: () => true, hasPermission: () => true, loading: false }) }));
jest.mock('@/lib/commands/new-intent', () => ({ useNewIntent: () => undefined }));
jest.mock('@whity/features/i18n', () => ({
  useLanguageCode: () => 'en',
  useTranslation:
    () =>
    (_key: string, fallback: string, values?: Record<string, string | number>) =>
      Object.entries(values ?? {}).reduce((s, [k, v]) => s.replace(`{${k}}`, String(v)), fallback),
  useLanguageDirection: () => 'ltr',
}));
jest.mock('@whity/features/datetime', () => ({
  useDateDisplay: () => ({
    dateTime: (v: string | null) => v,
    time: (v: string | null) => v?.slice(11, 16) ?? null,
    date: (v: string | null) => v?.slice(0, 10) ?? null,
  }),
}));

import { ChatScreen } from '@/components/chat/chat-screen';
import { chatDraftKey, forgetChatDrafts, readChatDraft } from '@/lib/chat-drafts';
import type { ChatMessage } from '@/lib/chat-wire';

const ME = { type: 'person' as const, profile_id: 7, name: 'Amro Saleh' };
const AWSS = { type: 'person' as const, profile_id: 8, name: 'Awss Haddad' };
const EMAD = { type: 'person' as const, profile_id: 9, name: 'Emad Nasser' };

function line(id: number, author: typeof AWSS, at: string, body: string, over: Partial<ChatMessage> = {}): ChatMessage {
  return {
    id,
    chat_id: 4,
    kind: 'message',
    body,
    author,
    mentions: [],
    status: 'posted',
    waiting_for: null,
    can_decide: false,
    proposal: null,
    event: null,
    created_at: at,
    reply_to: null,
    thread_root_id: null,
    in_chat: true,
    thread: null,
    reactions: [],
    attachments: [],
    block: null,
    pinned: false,
    edited: false,
    deleted: false,
    can_edit: false,
    can_delete: false,
    ...over,
  };
}

const member = (p: typeof AWSS) => ({ member_id: p.profile_id, type: 'person', profile_id: p.profile_id, name: p.name, added_by: null, joined_at: null });
const summary = {
  id: 4,
  kind: 'team',
  type: 'group',
  title: 'Abdali team',
  with: null,
  people_count: 3,
  agents_count: 0,
  link: null,
  unread: 0,
  pinned: false,
  muted: false,
  last_message: null,
  last_message_at: '2026-11-16T09:00:00Z',
  created_at: '2026-11-01T09:00:00Z',
};

let messages: ChatMessage[];
let older: ChatMessage[];
let posts: Record<string, unknown>[];
let failOlder: boolean;

beforeEach(() => {
  window.localStorage.clear();
  Element.prototype.scrollIntoView = jest.fn();
  posts = [];
  older = [];
  failOlder = false;
  messages = [
    line(20, AWSS, '2026-11-15T16:00:00Z', 'Oven 2 is fixed'),
    line(21, AWSS, '2026-11-16T09:00:00Z', 'Good morning'),
    line(22, AWSS, '2026-11-16T09:02:00Z', 'The flour is here'),
    line(23, EMAD, '2026-11-16T09:03:00Z', 'Thank you'),
    line(24, ME, '2026-11-16T09:04:00Z', 'On my way', { can_edit: true }),
  ];
  mockApiFetch.mockReset().mockImplementation((url: string, init?: RequestInit) => {
    const ok = (data: unknown) => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ data }) });
    if (url.includes('/chats/4/messages?before=')) {
      return failOlder ? Promise.resolve({ ok: false, status: 500, json: () => Promise.resolve({ error: 'No' }) }) : ok(older.splice(0));
    }
    if (url.endsWith('/chats/4/messages') && init?.method === 'POST') {
      const body = JSON.parse(String(init.body)) as Record<string, unknown>;
      posts.push(body);
      return ok(line(30 + posts.length, ME, '2026-11-16T09:10:00Z', String(body.body)));
    }
    if (url.includes('/chats/4/state')) return ok({ messages: [], changed: [], read_marks: [], typing: [], pinned: [], now: '2026-11-16T09:10:00Z' });
    if (url.endsWith('/chats/4')) return ok({ ...summary, members: [ME, AWSS, EMAD].map(member), messages, has_earlier: older.length > 0 || failOlder });
    if (url.includes('/chat/preferences')) return ok({ layout: 'rows' });
    if (url.includes('/chat/inbox') || url.endsWith('/chat/chats')) return ok([summary]);
    return ok({});
  });
});

const box = () => screen.findByRole('textbox', { name: 'Message' });

test('a day line where the day changes, and one name for lines that follow on', async () => {
  render(<ChatScreen />);
  await screen.findByText('The flour is here');
  expect(screen.getByRole('separator', { name: '2026-11-15' })).toBeInTheDocument();
  expect(screen.getByRole('separator', { name: '2026-11-16' })).toBeInTheDocument();
  const row = (id: number) => document.getElementById(`chat-msg-${id}`)!;
  // Awss again two minutes later: the name is only for a screen reader.
  expect(row(21).querySelector('b')).toHaveTextContent('Awss Haddad');
  expect(row(22).querySelector('b')).toBeNull();
  expect(row(22).querySelector('.sr-only')).toHaveTextContent('Awss Haddad');
  // Someone else, and a new day, are named.
  expect(row(23).querySelector('b')).toHaveTextContent('Emad Nasser');
  expect(row(20).querySelector('b')).toHaveTextContent('Awss Haddad');
});

test('older messages load from the top, and the button goes when there are none', async () => {
  const user = userEvent.setup();
  older = [line(10, EMAD, '2026-11-10T09:00:00Z', 'From last week')];
  render(<ChatScreen />);
  const more = await screen.findByRole('button', { name: 'Show older messages' });
  await user.click(more);
  expect(await screen.findByText('From last week')).toBeInTheDocument();
  expect(mockApiFetch.mock.calls.map((c) => String(c[0]))).toContain('/api/v1/chat/chats/4/messages?before=20');
  await user.click(screen.getByRole('button', { name: 'Show older messages' }));
  await waitFor(() => expect(screen.queryByRole('button', { name: 'Show older messages' })).not.toBeInTheDocument());
});

test('when older messages do not load, the button stays to try again', async () => {
  const user = userEvent.setup();
  failOlder = true;
  render(<ChatScreen />);
  await user.click(await screen.findByRole('button', { name: 'Show older messages' }));
  expect(await screen.findByRole('alert')).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Show older messages' })).toBeEnabled();
});

test('a draft comes back to its chat, is empty once sent, and goes when signing out', async () => {
  const user = userEvent.setup();
  const first = render(<ChatScreen />);
  await user.type(await box(), 'Half a thought');
  first.unmount();

  render(<ChatScreen />);
  expect(await box()).toHaveValue('Half a thought');
  // Another person on this device does not have it.
  expect(readChatDraft(chatDraftKey(8, 4)).text).toBe('');

  await user.type(await box(), '{Enter}');
  await waitFor(() => expect(posts).toHaveLength(1));
  await waitFor(() => expect(readChatDraft(chatDraftKey(7, 4)).text).toBe(''));

  await user.type(await box(), 'Another');
  expect(readChatDraft(chatDraftKey(7, 4)).text).toBe('Another');
  forgetChatDrafts();
  expect(readChatDraft(chatDraftKey(7, 4)).text).toBe('');
});

test('the mention list works from the keyboard and tells the person picked', async () => {
  const user = userEvent.setup();
  render(<ChatScreen />);
  await user.type(await box(), 'Hi @');
  const options = screen.getAllByRole('option');
  expect(options[0]).toHaveAttribute('aria-selected', 'true');
  await user.keyboard('{ArrowDown}');
  expect(screen.getAllByRole('option')[1]).toHaveAttribute('aria-selected', 'true');
  expect(await box()).toHaveAttribute('aria-activedescendant', screen.getAllByRole('option')[1].id);
  await user.keyboard('{Enter}');
  expect(await box()).toHaveValue('Hi @Awss Haddad ');
  expect(posts).toHaveLength(0);
  await user.keyboard('welcome{Enter}');
  await waitFor(() => expect(posts).toHaveLength(1));
  expect(posts[0]).toMatchObject({ body: 'Hi @Awss Haddad welcome', mentions: [{ type: 'person', id: 8 }] });
});

test('Up in an empty box edits your own last message, and Escape brings the empty box back', async () => {
  const user = userEvent.setup();
  render(<ChatScreen />);
  await user.click(await box());
  await user.keyboard('{ArrowUp}');
  expect(await box()).toHaveValue('On my way');
  await user.keyboard('{Escape}');
  expect(await box()).toHaveValue('');
  // With words in the box, Up is the text cursor's.
  await user.keyboard('x{ArrowUp}');
  expect(await box()).toHaveValue('x');
});

test('reading further up offers the way back to the newest line', async () => {
  const user = userEvent.setup();
  render(<ChatScreen />);
  await screen.findByText('The flour is here');
  const scroller = document.querySelector('[aria-live="polite"].overflow-y-auto') as HTMLElement;
  Object.defineProperty(scroller, 'scrollHeight', { configurable: true, value: 2000 });
  Object.defineProperty(scroller, 'clientHeight', { configurable: true, value: 500 });
  scroller.scrollTop = 600;
  fireEvent.scroll(scroller);
  await user.click(await screen.findByRole('button', { name: 'Jump to latest' }));
  expect(scroller.scrollTop).toBe(2000);
  expect(screen.queryByRole('button', { name: 'Jump to latest' })).not.toBeInTheDocument();
});
