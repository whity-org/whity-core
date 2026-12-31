/**
 * Live team chat in the browser (design section 47 §4, WHIT-1495).
 *
 * What would go wrong unnoticed: a message lost or posted twice when the
 * connection drops, one person's unsent words sent by the next person to sign
 * in, a chat that stops updating when live updates are off, and a person shown
 * as active who is not.
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { act, render, screen, waitFor } from '@testing-library/react';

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
const mockNavigation = { items: [{ href: '/chat' }], isLoading: false, isHidden: () => false } as { items: { href: string }[]; isLoading: boolean; isHidden: (href: string) => boolean };
jest.mock('@/lib/navigation-context', () => ({ useNavigation: () => mockNavigation }));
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
import { ChatLayoutSetting } from '@/components/chat/chat-layout-setting';
import { LiveUpdates } from '@/components/shell/live-updates';
import { forgetOutbox, OUTBOX_RETRY_MS } from '@/lib/chat-outbox';
import { receiveNudge, setActivePeople, setLiveConnected } from '@/lib/live-updates';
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
let posts: Record<string, unknown>[];
let saved: Record<string, unknown>[];
let fresh: ChatMessage[];
/** How the server answers the next posts; none left: it accepts. */
let trouble: ('offline' | 403)[];
let direct: boolean;
let hereStatus: number;
const asked = (part: string) => mockApiFetch.mock.calls.filter((c) => String(c[0]).includes(part)).length;

beforeEach(() => {
  forgetOutbox();
  setLiveConnected(false);
  setActivePeople([]);
  window.localStorage.clear();
  Element.prototype.scrollIntoView = jest.fn();
  posts = [];
  saved = [];
  fresh = [];
  trouble = [];
  direct = false;
  hereStatus = 200;
  messages = [line(21, AWSS, '2026-11-16T09:00:00Z', 'Good morning')];
  mockApiFetch.mockReset().mockImplementation((url: string, init?: RequestInit) => {
    const ok = (data: unknown) => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ data }) });
    const no = (status: number, error: string) => Promise.resolve({ ok: false, status, json: () => Promise.resolve({ error }) });
    const chat = direct ? { ...summary, type: 'direct', title: null, with: member(AWSS), people_count: 2 } : summary;
    if (url.endsWith('/chats/4/messages') && init?.method === 'POST') {
      const sent = JSON.parse(String(init.body)) as Record<string, unknown>;
      posts.push(sent);
      const bad = trouble.shift();
      if (bad === 'offline') return Promise.reject(new TypeError('Failed to fetch'));
      if (bad === 403) return no(403, 'You are no longer in this chat.');
      return ok(line(30 + posts.length, ME, '2026-11-16T09:10:00Z', String(sent.body), { client_id: String(sent.client_id) }));
    }
    if (url.includes('/chats/4/state')) {
      return ok({ messages: fresh, changed: [], read_marks: [], typing: [], pinned: [], now: '2026-11-16T09:10:00Z' });
    }
    if (url.endsWith('/chats/4')) return ok({ ...chat, members: (direct ? [ME, AWSS] : [ME, AWSS, EMAD]).map(member), messages, has_earlier: false });
    if (url.endsWith('/chat/active')) return hereStatus === 200 ? ok({ active: [8] }) : no(hereStatus, 'No');
    if (url.includes('/chat/preferences')) {
      if (init?.method === 'PUT') saved.push(JSON.parse(String(init.body)) as Record<string, unknown>);
      return ok({ layout: 'rows', show_active: true });
    }
    if (url.includes('/chat/inbox') || url.endsWith('/chat/chats')) return ok([chat]);
    return ok({});
  });
});

afterEach(() => jest.useRealTimers());

const box = () => screen.findByRole('textbox', { name: 'Message' });
const typer = () => userEvent.setup({ advanceTimers: jest.advanceTimersByTime });
const pass = (ms: number) => act(() => jest.advanceTimersByTimeAsync(ms));

test('a message shows at once, and the server copy takes its place once', async () => {
  const user = userEvent.setup();
  let answer: () => void = () => undefined;
  const server = mockApiFetch.getMockImplementation()!;
  mockApiFetch.mockImplementation((url: string, init?: RequestInit) =>
    init?.method === 'POST' && url.endsWith('/messages')
      ? new Promise((resolve) => {
          answer = () => resolve(server(url, init));
        })
      : server(url, init)
  );
  render(<ChatScreen />);
  await user.type(await box(), 'Bread is out{Enter}');

  expect(screen.getByText('Bread is out')).toBeInTheDocument();
  expect(screen.getByRole('img', { name: 'Sending' })).toBeInTheDocument();
  expect(await box()).toHaveValue('');

  await act(async () => answer());
  await waitFor(() => expect(screen.queryByRole('img', { name: 'Sending' })).not.toBeInTheDocument());
  expect(screen.getAllByText('Bread is out')).toHaveLength(1);
});

test('with no connection it tries again as the same message, then waits for the person', async () => {
  jest.useFakeTimers();
  const user = typer();
  trouble = ['offline', 'offline', 'offline'];
  render(<ChatScreen />);
  await user.type(await box(), 'Two more trays{Enter}');
  await pass(OUTBOX_RETRY_MS[0] + OUTBOX_RETRY_MS[1] + 100);

  expect(screen.getByText('Not sent')).toBeInTheDocument();
  expect(posts).toHaveLength(3);
  await user.click(screen.getByRole('button', { name: 'Try again' }));
  await pass(10);
  expect(screen.queryByText('Not sent')).not.toBeInTheDocument();
  expect(screen.getAllByText('Two more trays')).toHaveLength(1);
  expect(posts).toHaveLength(4);
  expect(new Set(posts.map((p) => p.client_id)).size).toBe(1);
});

test('a refusal is not tried again, says why, and can be deleted', async () => {
  const user = userEvent.setup();
  trouble = [403];
  render(<ChatScreen />);
  await user.type(await box(), 'Hello?{Enter}');
  expect(await screen.findByText('You are no longer in this chat.')).toBeInTheDocument();
  expect(posts).toHaveLength(1);
  await user.click(screen.getByRole('button', { name: 'Delete' }));
  expect(screen.queryByText('Hello?')).not.toBeInTheDocument();
  expect(Object.keys(window.localStorage).some((k) => k.includes('outbox'))).toBe(false);
});

test('a message whose answer was lost is not shown twice, nor sent again', async () => {
  jest.useFakeTimers();
  const user = typer();
  trouble = ['offline'];
  render(<ChatScreen />);
  await user.type(await box(), 'Sent, answer lost{Enter}');
  await pass(10);
  fresh = [line(31, ME, '2026-11-16T09:10:00Z', 'Sent, answer lost', { client_id: String(posts[0].client_id) })];
  act(() => receiveNudge('{"chat":4,"kind":"message"}'));
  await pass(10);
  expect(screen.getAllByText('Sent, answer lost')).toHaveLength(1);
  expect(screen.queryByRole('img', { name: 'Sending' })).not.toBeInTheDocument();
  await pass(10_000);
  expect(posts).toHaveLength(1);
});

test('signing out forgets what was not sent', async () => {
  const user = userEvent.setup();
  trouble = [403];
  render(<ChatScreen />);
  await user.type(await box(), 'Private{Enter}');
  await screen.findByText('You are no longer in this chat.');
  act(() => forgetOutbox());
  expect(screen.queryByText('Private')).not.toBeInTheDocument();
  expect(Object.keys(window.localStorage).some((k) => k.includes('outbox'))).toBe(false);
});

test('what was on its way carries on after a reload; what is old waits', async () => {
  const kept = (id: string, at: number, text: string, from = 7) =>
    window.localStorage.setItem(
      `whity:chat-outbox:${from}:${id}`,
      JSON.stringify({ id, from, chatId: 4, threadRoot: null, alsoToChat: false, text, mentions: [], replyTo: null, attachments: [], at: new Date(at).toISOString(), status: 'sending' })
    );
  kept('aaaa', Date.now() - 5_000, 'Just now');
  kept('bbbb', Date.now() - 3_600_000, 'An hour ago');
  kept('cccc', Date.now() - 5_000, 'Someone else', 8);
  render(<ChatScreen />);
  await waitFor(() => expect(posts.map((p) => p.client_id)).toEqual(['aaaa']));
  expect(await screen.findByText('An hour ago')).toBeInTheDocument();
  expect(screen.getByText('Not sent')).toBeInTheDocument();
  expect(screen.queryByText('Someone else')).not.toBeInTheDocument();
});

test('live updates load the chat at once and slow the polling; without them it polls as before', async () => {
  jest.useFakeTimers();
  render(<ChatScreen />);
  await pass(10);
  const before = asked('/chats/4/state');
  await pass(10_100);
  expect(asked('/chats/4/state') - before).toBe(2);

  act(() => setLiveConnected(true));
  await pass(1_000);
  const live = asked('/chats/4/state');
  await pass(10_000);
  expect(asked('/chats/4/state')).toBe(live);

  fresh = [line(25, AWSS, '2026-11-16T09:09:00Z', 'Oven is hot')];
  act(() => receiveNudge('{"chat":4,"kind":"message"}'));
  await pass(10);
  expect(screen.getByText('Oven is hot')).toBeInTheDocument();
  // Another chat's change, or anything else on the line, is not this chat's.
  const after = asked('/chats/4/state');
  act(() => receiveNudge('{"chat":5,"kind":"message"}'));
  act(() => receiveNudge('not json'));
  await pass(1_000);
  expect(asked('/chats/4/state')).toBe(after);

  act(() => setLiveConnected(false));
  await pass(5_100);
  expect(asked('/chats/4/state')).toBe(after + 1);
});

test('a direct chat says when the other person is active', async () => {
  direct = true;
  render(<ChatScreen />);
  await box();
  expect(screen.queryByText('Active now')).not.toBeInTheDocument();
  act(() => setActivePeople([8]));
  expect(screen.getAllByText('Active now').length).toBeGreaterThan(0);
});

test('a person can choose not to be shown as active', async () => {
  render(<ChatLayoutSetting />);
  const choice = await screen.findByRole('switch', { name: /Show when I am active/ });
  await waitFor(() => expect(choice).toBeChecked());
  await userEvent.click(choice);
  await waitFor(() => expect(saved).toEqual([{ show_active: false }]));
});

describe('the line', () => {
  const lines: { url: string; close: jest.Mock; onopen?: () => void; onerror?: () => void; onmessage?: (e: { data: string }) => void }[] = [];
  beforeEach(() => {
    lines.length = 0;
    (global as unknown as { EventSource: unknown }).EventSource = class {
      close = jest.fn();
      constructor(public url: string) {
        lines.push(this as never);
      }
    };
  });
  afterEach(() => {
    delete (global as unknown as { EventSource?: unknown }).EventSource;
  });

  test('opens once, and again after it ends', async () => {
    jest.useFakeTimers();
    render(<LiveUpdates />);
    await pass(10);
    expect(lines.map((l) => l.url)).toEqual(['/api/live-updates']);
    act(() => lines[0].onopen?.());
    act(() => lines[0].onerror?.());
    expect(lines[0].close).toHaveBeenCalled();
    await pass(3_100);
    expect(lines).toHaveLength(2);
  });

  test('asks nothing for someone whose menu has no Chat, once the menu is there', async () => {
    jest.useFakeTimers();
    const chat = mockNavigation.items;
    mockNavigation.items = [{ href: '/admin/inbox' }];
    try {
      const { rerender } = render(<LiveUpdates />);
      await pass(200_000);
      expect(lines).toHaveLength(0);
      expect(asked('/chat/active')).toBe(0);
      // Hidden from the menu by the operator: the menu can't tell, so the server says.
      mockNavigation.isHidden = (href) => href === '/chat';
      rerender(<LiveUpdates />);
      await pass(10);
      expect(asked('/chat/active')).toBe(1);
    } finally {
      mockNavigation.items = chat;
      mockNavigation.isHidden = () => false;
    }
  });

  test('is never opened for someone without team chat', async () => {
    jest.useFakeTimers();
    hereStatus = 403;
    render(<LiveUpdates />);
    await pass(200_000);
    expect(lines).toHaveLength(0);
    expect(asked('/chat/active')).toBe(1);
  });
});
