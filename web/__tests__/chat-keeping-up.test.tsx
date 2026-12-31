/**
 * Keeping up in the browser (design section 47 §6, WHIT-1498).
 *
 * What would go wrong unnoticed: a filter that isn't sent, a result that opens
 * its chat at the wrong place, a chat marked unread that reads itself again,
 * and a thread that stays new after it was read.
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { act, render, screen, waitFor, within } from '@testing-library/react';

const mockPush = jest.fn();
const mockReplace = jest.fn();
let mockParams = '';
jest.mock('next/navigation', () => ({
  useRouter: () => ({ replace: mockReplace, push: mockPush }),
  useSearchParams: () => new URLSearchParams(mockParams),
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
const mockT = (_key: string, fallback: string, values?: Record<string, string | number>) =>
  Object.entries(values ?? {}).reduce((s, [k, v]) => s.replace(`{${k}}`, String(v)), fallback);
jest.mock('@whity/features/i18n', () => ({ useTranslation: () => mockT, useLanguageCode: () => 'en', useLanguageDirection: () => 'ltr' }));
jest.mock('@whity/features/datetime', () => ({ deviceTimeZone: () => 'Asia/Amman',
  useDateDisplay: () => ({ dateTime: (v: string | null) => v, time: (v: string | null) => v, date: (v: string | null) => v }),
}));

import { ChatScreen } from '@/components/chat/chat-screen';
import { findWords, snippetAround } from '@/lib/chat-format';

const AWSS = { type: 'person', profile_id: 8, name: 'Awss Haddad' };
const message = (id: number, body: string, over: Record<string, unknown> = {}) => ({
  id, chat_id: 4, kind: 'message', body, author: AWSS, mentions: [], status: 'posted', waiting_for: null, can_decide: false, proposal: null, event: null,
  created_at: '2026-11-16T09:00:00Z', reply_to: null, thread_root_id: null, in_chat: true, thread: null, reactions: [], attachments: [], block: null,
  pinned: false, edited: false, deleted: false, can_edit: false, can_delete: false, ...over,
});
const chat = {
  id: 4, kind: 'team', type: 'group', title: 'Ovens', with: null, people_count: 2, agents_count: 0, link: null, unread: 0, pinned: false, muted: false,
  last_message: null, last_message_at: '2026-11-16T09:00:00Z', created_at: '2026-11-01T09:00:00Z', channel_info: null,
};
const person = (id: number, name: string) => ({ member_id: id, type: 'person', profile_id: id, name, added_by: null, joined_at: null });
const found = (id: number, over: Record<string, unknown> = {}) => ({
  id, thread_root_id: null, chat: { id: 4, kind: 'team', type: 'group', title: 'Ovens' }, author: { name: 'Awss Haddad', agent: false },
  body: 'وصل الطَّحين اليوم', files: [], created_at: '2026-11-16T09:00:00Z', ...over,
});

let asked: URL[];
let sent: { url: string; body: Record<string, unknown> }[];
let results: unknown[];
let more: boolean;
let messages: ReturnType<typeof message>[];
let following: boolean;

beforeEach(() => {
  window.localStorage.clear();
  Element.prototype.scrollIntoView = jest.fn();
  mockParams = '';
  asked = [];
  sent = [];
  results = [found(30)];
  more = false;
  following = true;
  messages = [message(20, 'one'), message(21, 'two')];
  mockPush.mockReset();
  mockReplace.mockReset();
  mockApiFetch.mockReset().mockImplementation((url: string, init?: RequestInit) => {
    const ok = (body: unknown) => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) });
    if (init?.method && init.method !== 'GET') sent.push({ url, body: JSON.parse(String(init.body ?? '{}')) as Record<string, unknown> });
    if (url.includes('/chat/search?')) {
      asked.push(new URL(url, 'http://x'));
      return ok({ data: results, words: ['طحين'], more });
    }
    if (url.includes('/chat/threads')) {
      return ok({
        data: [{ root: message(20, 'Who fixes oven 2?', { thread: { count: 3, last_at: null, people: [] } }), latest: [message(26, 'Done')], unread: 1, cursor: 26, chat: { id: 4, type: 'group', title: 'Ovens' } }],
        more: false,
      });
    }
    if (url.endsWith('/messages/20/thread')) return ok({ data: { root: messages[0], replies: [message(26, 'Done', { thread_root_id: 20, in_chat: false })], following } });
    if (url.includes('/state')) return ok({ data: { messages: [], changed: [], read_marks: [], typing: [], pinned: [], now: null } });
    if (url.includes('/chats/4/messages?before=')) return ok({ data: url.includes('before=20&') ? [message(11, 'long ago'), message(12, 'then')] : [] });
    if (url.endsWith('/chats/4')) return ok({ data: { ...chat, members: [person(8, 'Awss Haddad'), person(7, 'Amro Saleh')], my_member_id: 7, messages, has_earlier: true } });
    if (url.includes('/chat/preferences')) return ok({ data: { layout: 'rows', sections: { order: [], folded: [] } } });
    if (url.includes('/chat/inbox')) return ok({ data: [chat], customers: false, threads: { unread: 2 } });
    if (url.includes('/chat/directory')) return ok({ data: { people: [{ type: 'person', id: 8, name: 'Awss Haddad' }], agents: [] } });
    return ok({ data: [] });
  });
});

const last = () => Object.fromEntries(asked[asked.length - 1].searchParams);

test('words typed over the list search every message, and stay while narrowing', async () => {
  const user = userEvent.setup();
  const { rerender } = render(<ChatScreen />);
  await user.type(await screen.findByRole('searchbox', { name: 'Search chats' }), 'flour{Enter}');
  expect(mockReplace).toHaveBeenLastCalledWith('/chat?view=search', { scroll: false });
  mockParams = 'view=search';
  rerender(<ChatScreen />);

  const view = await screen.findByRole('region', { name: 'Search messages' });
  await waitFor(() => expect(asked).toHaveLength(1));
  expect(last()).toMatchObject({ q: 'flour' });

  await user.click(within(view).getByRole('button', { name: 'With a file' }));
  await user.click(within(view).getByRole('button', { name: 'From' }));
  await user.click(await screen.findByRole('button', { name: /Awss Haddad/, pressed: false }));
  await user.click(within(view).getByRole('button', { name: 'In' }));
  await user.click(await screen.findByRole('button', { name: 'Ovens', pressed: false }));
  await waitFor(() => expect(last()).toMatchObject({ q: 'flour', has: 'file', from: '8', in: '4' }));
});

test('a result marks the word whatever its vowel marks, and opens where it was written', async () => {
  const user = userEvent.setup();
  results = [found(30), found(26, { thread_root_id: 20, body: 'طحين' })];
  mockParams = 'view=search';
  render(<ChatScreen />);
  await user.type(await screen.findByRole('searchbox', { name: 'Words to find in all your chats' }), 'طحين');

  const hits = await waitFor(() => {
    const list = screen.getAllByRole('button', { name: /Awss Haddad/ });
    expect(list).toHaveLength(2);
    return list;
  });
  expect(hits[0].querySelector('mark')?.textContent).toBe('طَّحين');
  await user.click(hits[0]);
  expect(mockPush).toHaveBeenLastCalledWith('/chat?c=4&m=30', { scroll: false });
  await user.click(hits[1]);
  expect(mockPush).toHaveBeenLastCalledWith('/chat?c=4&m=26&t=20', { scroll: false });
});

test('an empty search asks for nothing', async () => {
  mockParams = 'view=search';
  render(<ChatScreen />);
  expect(await screen.findByText(/You can also type it all/)).toBeInTheDocument();
  expect(asked).toHaveLength(0);
});

test('opening at an old message loads back to it', async () => {
  mockParams = 'c=4&m=11';
  render(<ChatScreen />);
  expect(await screen.findByText('long ago')).toBeInTheDocument();
  expect(screen.getByText('then')).toBeInTheDocument();
});

test('a chat marked unread is not read again while it stays open', async () => {
  const user = userEvent.setup();
  mockParams = 'c=4';
  render(<ChatScreen />);
  await screen.findByText('two');
  const reads = () => sent.filter((s) => s.url.endsWith('/chats/4/read'));
  await waitFor(() => expect(reads()).toHaveLength(1));

  await user.click(screen.getAllByRole('button', { name: 'More actions', hidden: true })[0]);
  await user.click(await screen.findByRole('menuitem', { name: 'Mark unread' }));
  expect(sent.some((s) => s.url.endsWith('/messages/20/unread'))).toBe(true);
  expect(await screen.findByText(/2 new/)).toBeInTheDocument();
  await act(async () => {
    document.dispatchEvent(new Event('visibilitychange'));
  });
  expect(reads()).toHaveLength(1);
});

test('a thread is listed with what is new, read when opened, and left with one button', async () => {
  const user = userEvent.setup();
  const { unmount } = render(<ChatScreen />);
  const entry = await screen.findByRole('button', { name: /Threads/ });
  await waitFor(() => expect(within(entry).getByLabelText('2 unread')).toBeInTheDocument());
  await user.click(entry);
  expect(mockReplace).toHaveBeenLastCalledWith('/chat?view=threads', { scroll: false });
  unmount();

  mockParams = 'view=threads';
  const view = render(<ChatScreen />);
  const row = await screen.findByRole('button', { name: /Who fixes oven 2\?/ });
  expect(row).toHaveTextContent('1 new reply');
  expect(row).toHaveTextContent('2 more replies');
  await user.click(row);
  expect(mockPush).toHaveBeenLastCalledWith('/chat?c=4&t=20', { scroll: false });
  view.unmount();

  mockParams = 'c=4&t=20';
  render(<ChatScreen />);
  await screen.findByText('Done');
  await waitFor(() => expect(sent).toContainEqual({ url: '/api/v1/chat/messages/20/thread-read', body: { message_id: 26 } }));
  await user.click(screen.getByRole('button', { name: 'Stop following' }));
  expect(sent).toContainEqual({ url: '/api/v1/chat/messages/20/follow', body: { following: false } });
  expect(screen.getByRole('button', { name: 'Follow this thread' })).toBeInTheDocument();
});

test('a thread that is not followed keeps no read mark', async () => {
  following = false;
  mockParams = 'c=4&t=20';
  render(<ChatScreen />);
  await screen.findByRole('button', { name: 'Follow this thread' });
  expect(sent.some((s) => s.url.includes('thread-read'))).toBe(false);
});

test('words are found as search finds them', () => {
  const text = 'إلى المدرسة ١٢ Flour';
  const at = (words: string[]) => findWords(text, words).map(([a, b]) => text.slice(a, b));
  expect(at(['مدرسه', 'الى'])).toEqual(['إلى', 'مدرسة']);
  expect(at(['12', 'flour'])).toEqual(['١٢', 'Flour']);
  expect(at(['', 'a+b'])).toEqual([]);

  const long = `${'word '.repeat(100)}zebra ${'word '.repeat(100)}`;
  expect(snippetAround(long, ['zebra'])).toContain('zebra');
  expect(snippetAround(long, ['zebra']).length).toBeLessThan(260);
  expect(snippetAround('short', ['x'])).toBe('short');
});
