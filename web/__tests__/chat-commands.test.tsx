/**
 * Commands in the message box (design section 47 §6, WHIT-1503).
 *
 * What would go wrong unnoticed: words meant for a command sent to everyone,
 * what was typed lost when a dialog is closed or a plugin refuses, a plugin's
 * answer in the chat before anyone sends it, and commands for things the
 * person may not do.
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { render, screen, waitFor, within } from '@testing-library/react';

jest.mock('next/navigation', () => ({
  useRouter: () => ({ replace: jest.fn(), push: jest.fn() }),
  useSearchParams: () => new URLSearchParams('c=4'),
}));
const mockApiFetch = jest.fn();
const mockToast = jest.fn();
let mockCan: (slug: string) => boolean = () => true;
jest.mock('@/lib/api/client', () => ({
  apiFetch: (...args: unknown[]) => mockApiFetch(...args),
  api: { GET: jest.fn(() => new Promise(() => undefined)) },
}));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 7, profile_id: 7 } }) }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: mockToast }) }));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ has: (p: string) => mockCan(p), hasPermission: (p: string) => mockCan(p), loading: false }) }));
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
  wallClockAt: jest.requireActual('@whity/features/datetime').wallClockAt,
  zonedDate: jest.requireActual('@whity/features/datetime').zonedDate,
  useDateDisplay: () => ({
    dateTime: (v: string | null) => v,
    time: (v: string | null) => v?.slice(11, 16) ?? null,
    date: (v: string | null) => v?.slice(0, 10) ?? null,
  }),
}));

import { ChatScreen } from '@/components/chat/chat-screen';
import { commandQuery, nextHalfHour, readCommand } from '@/components/chat/commands';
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
let reminders: Record<string, unknown>[];
let asked: Record<string, unknown>[];
let stock: () => Promise<unknown>;
let listed: () => Promise<unknown>;

beforeEach(() => {
  window.localStorage.clear();
  Element.prototype.scrollIntoView = jest.fn();
  posts = [];
  reminders = [];
  asked = [];
  mockCan = () => true;
  mockToast.mockClear();
  listed = () =>
    Promise.resolve([
      { name: 'stock', plugin: { en: 'Bakery', ar: 'المخبز' }, description: { en: 'How many are left', ar: 'كم بقي منها' }, hint: { en: 'product', ar: 'المنتج' }, route: '/api/v1/bakery/stock' },
      { name: 'today', plugin: { en: 'Bakery', ar: 'المخبز' }, description: { en: 'What is baked today', ar: 'خبز اليوم' }, hint: null, route: '/api/v1/bakery/today' },
    ]);
  stock = () => Promise.resolve({ text: '**Sourdough**: 14 left', share: true });
  messages = [
    line(20, AWSS, '2026-11-15T16:00:00Z', 'Oven 2 is fixed'),
    line(21, AWSS, '2026-11-16T09:00:00Z', 'Good morning'),
    line(22, AWSS, '2026-11-16T09:02:00Z', 'The flour is here'),
    line(23, EMAD, '2026-11-16T09:03:00Z', 'Thank you'),
    line(24, ME, '2026-11-16T09:04:00Z', 'On my way', { can_edit: true }),
  ];
  mockApiFetch.mockReset().mockImplementation((url: string, init?: RequestInit) => {
    const ok = (data: unknown) => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ data }) });
    const no = (status: number, error: string) => Promise.resolve({ ok: false, status, json: () => Promise.resolve({ error }) });
    if (url.endsWith('/chat/commands')) return listed().then(ok, () => no(500, ''));
    if (url.includes('/api/v1/bakery/')) {
      asked.push({ url, ...(JSON.parse(String(init?.body)) as Record<string, unknown>) });
      return stock().then(ok, (e: Error) => no(404, e.message));
    }
    if (url.endsWith('/chat/reminders')) {
      reminders.push(JSON.parse(String(init?.body)) as Record<string, unknown>);
      return ok({ id: 1 });
    }
    if (url.endsWith('/chats/4/messages') && init?.method === 'POST') {
      const body = JSON.parse(String(init.body)) as Record<string, unknown>;
      posts.push(body);
      return ok(line(30 + posts.length, ME, '2026-11-16T09:10:00Z', String(body.body)));
    }
    if (url.includes('/chats/4/state')) return ok({ messages: [], changed: [], read_marks: [], typing: [], pinned: [], now: '2026-11-16T09:10:00Z' });
    if (url.endsWith('/chats/4')) return ok({ ...summary, members: [ME, AWSS, EMAD].map(member), messages, has_earlier: false });
    if (url.includes('/chat/preferences')) return ok({ layout: 'rows' });
    if (url.includes('/chat/inbox') || url.endsWith('/chat/chats')) return ok([summary]);
    return ok({});
  });
});

const box = () => screen.findByRole<HTMLTextAreaElement>('textbox', { name: 'Message' });
const sent = () => posts.map((p) => p.body);

test('a slash alone looks for commands; a path or a slash later on does not', () => {
  expect(commandQuery('/')).toBe('');
  expect(commandQuery('/Re')).toBe('re');
  expect(commandQuery('/remind call')).toBeNull();
  expect(commandQuery('and/or')).toBeNull();
  expect(readCommand('/Remind  call Sara\nat noon ')).toEqual({ name: 'remind', words: 'call Sara\nat noon' });
  expect(readCommand('/etc/hosts is wrong')).toBeNull();
  expect(readCommand('ask /remind')).toBeNull();
});

test('a meeting starts at the next half hour of the workspace, and late in the evening tomorrow at nine', () => {
  expect(nextHalfHour(new Date('2026-12-03T08:10:00Z'), 'Asia/Amman')).toEqual({ day: { year: 2026, month: 12, day: 3 }, minute: 11 * 60 + 30 });
  expect(nextHalfHour(new Date('2026-12-31T19:40:00Z'), 'Asia/Amman')).toEqual({ day: { year: 2027, month: 1, day: 1 }, minute: 540 });
});

test('the list has Whity’s commands and the plugins’, only those the person can use', async () => {
  mockCan = (p) => p !== 'tasks:write';
  const user = userEvent.setup();
  render(<ChatScreen />);
  await user.type(await box(), '/');
  const list = await screen.findByRole('listbox', { name: 'Commands' });
  await within(list).findByRole('option', { name: /\/stock\s*product\s*How many are left\s*·\s*Bakery/ });
  expect(within(list).getAllByRole('option').map((o) => o.textContent?.split(/[^/a-z]/)[0])).toEqual(['/remind', '/poll', '/away', '/meet', '/stock', '/today'].map((n) => expect.stringContaining(n)));
  await user.type(await box(), 'po');
  expect(within(screen.getByRole('listbox', { name: 'Commands' })).getAllByRole('option')).toHaveLength(1);
  await user.keyboard('{Escape}');
  expect(screen.queryByRole('listbox', { name: 'Commands' })).not.toBeInTheDocument();
});

test('/remind keeps the words until the reminder is set, and sends nothing to the chat', async () => {
  const user = userEvent.setup();
  render(<ChatScreen />);
  await user.type(await box(), '/remind Call Sara{Enter}');
  const dialog = await screen.findByRole('dialog', { name: 'Remind me' });
  expect(within(dialog).getByRole('textbox', { name: 'What about?' })).toHaveValue('Call Sara');
  await user.keyboard('{Escape}');
  expect(await box()).toHaveValue('/remind Call Sara');

  await user.click(await screen.findByRole('button', { name: 'Run /remind' }));
  await user.click(within(await screen.findByRole('dialog', { name: 'Remind me' })).getByRole('button', { name: /In 1 hour/ }));
  await waitFor(() => expect(reminders).toEqual([{ chat_id: 4, body: 'Call Sara', at: expect.stringMatching(/Z$/) }]));
  await waitFor(async () => expect(await box()).toHaveValue(''));
  expect(posts).toEqual([]);
});

test('a reminder of nothing can’t be set', async () => {
  const user = userEvent.setup();
  render(<ChatScreen />);
  await user.type(await box(), '/rem{Enter}');
  expect(within(await screen.findByRole('dialog', { name: 'Remind me' })).getByRole('button', { name: /In 1 hour/ })).toBeDisabled();
});

test('/poll opens the poll with its question', async () => {
  const user = userEvent.setup();
  render(<ChatScreen />);
  await user.type(await box(), '/poll Friday or Sunday?{Enter}');
  expect(await screen.findByDisplayValue('Friday or Sunday?')).toBeInTheDocument();
});

test('what a plugin answers is the person’s until they send it', async () => {
  const user = userEvent.setup();
  render(<ChatScreen />);
  // One that needs words waits for them.
  await user.type(await box(), '/sto');
  await screen.findByRole('option', { name: /stock/ });
  await user.keyboard('{Enter}');
  expect(await box()).toHaveValue('/stock ');
  expect(asked).toEqual([]);
  await user.type(await box(), 'sourdough{Enter}');
  const answer = await screen.findByRole('region', { name: 'Answer to /stock' });
  expect(asked).toEqual([{ url: '/api/v1/bakery/stock', text: 'sourdough', chat_id: 4, thread_root: null }]);
  expect(answer).toHaveTextContent('Only you see this');
  expect(answer).toHaveTextContent('Sourdough: 14 left');
  expect(await box()).toHaveValue('');
  expect(posts).toEqual([]);
  await user.click(within(answer).getByRole('button', { name: 'Send it to the chat' }));
  await waitFor(() => expect(sent()).toEqual(['**Sourdough**: 14 left']));
  await waitFor(() => expect(screen.queryByRole('region', { name: 'Answer to /stock' })).not.toBeInTheDocument());
});

test('a plugin’s refusal is said, and what was typed stays', async () => {
  stock = () => Promise.reject(new Error('There is no product called “brioche”.'));
  const user = userEvent.setup();
  render(<ChatScreen />);
  await user.type(await box(), '/stock brioche{Enter}');
  expect(await screen.findByText('There is no product called “brioche”.')).toBeInTheDocument();
  expect(await box()).toHaveValue('/stock brioche');
  expect(posts).toEqual([]);
});

test('words for a command never go to everyone because the list could not be read', async () => {
  listed = () => Promise.reject(new Error());
  const user = userEvent.setup();
  render(<ChatScreen />);
  await user.type(await box(), '/stock salaries{Enter}');
  expect(await screen.findByText(/could not be read just now/)).toBeInTheDocument();
  expect(posts).toEqual([]);
});

test('a slash that names no command is an ordinary message', async () => {
  const user = userEvent.setup();
  render(<ChatScreen />);
  await user.type(await box(), '/shrug fine{Enter}');
  await waitFor(() => expect(sent()).toEqual(['/shrug fine']));
});
