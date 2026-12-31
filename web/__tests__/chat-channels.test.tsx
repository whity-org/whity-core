/**
 * Channels in the browser (design section 47 §5, WHIT-1496).
 *
 * What would go wrong unnoticed: reading a channel counted as being in it (read
 * marks, a message box that is refused), a folded section hiding unread
 * messages, an order that isn't kept, and a #link that leads nowhere.
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { render, screen, waitFor, within } from '@testing-library/react';

const replace = jest.fn();
jest.mock('next/navigation', () => ({
  useRouter: () => ({ replace, push: jest.fn() }),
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
  useDateDisplay: () => ({ dateTime: (v: string | null) => v, time: (v: string | null) => v, date: (v: string | null) => v }),
}));

import { ChatScreen } from '@/components/chat/chat-screen';
import { channelNameTyped } from '@/components/chat/channels';
import { moveSection } from '@/components/chat/chat-sections';
import type { ChatChannelInfo, ChatSections } from '@/lib/chat-wire';

const JOINED: ChatChannelInfo = {
  topic: 'Vans and times',
  visibility: 'public',
  posting: 'all',
  general: false,
  default: false,
  archived: false,
  joined: true,
  can_post: true,
  can_manage: false,
  can_administer: false,
};
const row = (over: Record<string, unknown> = {}) => ({
  id: 4,
  kind: 'team',
  type: 'channel',
  title: 'deliveries',
  with: null,
  people_count: 2,
  agents_count: 0,
  link: null,
  unread: 0,
  pinned: false,
  muted: false,
  last_message: null,
  last_message_at: '2026-11-16T09:00:00Z',
  created_at: '2026-11-01T09:00:00Z',
  channel_info: JOINED,
  ...over,
});
const person = (id: number, name: string) => ({ member_id: id, type: 'person', profile_id: id, name, added_by: null, joined_at: null });

let info: ChatChannelInfo;
let inbox: Record<string, unknown>[];
let sections: ChatSections;
let sent: { url: string; method: string; body: Record<string, unknown> }[];

beforeEach(() => {
  window.localStorage.clear();
  info = JOINED;
  inbox = [row()];
  sections = { order: ['starred', 'channels', 'direct', 'customers', 'agents'], folded: [] };
  sent = [];
  replace.mockReset();
  mockApiFetch.mockReset().mockImplementation((url: string, init?: RequestInit) => {
    const ok = (body: unknown) => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) });
    if (init?.method && init.method !== 'GET') sent.push({ url, method: init.method, body: JSON.parse(String(init.body ?? '{}')) as Record<string, unknown> });
    const detail = () => ({
      ...row({ channel_info: info }),
      members: [person(8, 'Awss Haddad'), ...(info.joined ? [person(7, 'Amro Saleh')] : [])],
      my_member_id: info.joined ? 7 : null,
      messages: [
        {
          id: 20, chat_id: 4, kind: 'message', body: 'See #general first', author: { type: 'person', profile_id: 8, name: 'Awss Haddad' },
          mentions: [{ type: 'channel', id: 1, name: 'general' }], status: 'posted', waiting_for: null, can_decide: false, proposal: null, event: null,
          created_at: '2026-11-16T09:00:00Z', reply_to: null, thread_root_id: null, in_chat: true, thread: null, reactions: [], attachments: [], block: null,
          pinned: false, edited: false, deleted: false, can_edit: false, can_delete: false,
        },
      ],
      has_earlier: false,
    });
    if (url.endsWith('/chats/4/join')) {
      info = JOINED;
      return ok({ data: detail() });
    }
    if (url.includes('/chats/4/state')) return ok({ data: { messages: [], changed: [], read_marks: [], typing: [], pinned: [], now: null } });
    if (url.endsWith('/chats/4/messages')) return ok({ data: { ...detail().messages[0], id: 21, body: 'x' } });
    if (url.endsWith('/chats/4')) return ok({ data: detail() });
    if (url.includes('/chat/preferences')) return ok({ data: { layout: 'auto', sections } });
    if (url.includes('/chat/inbox')) return ok({ data: inbox, customers: false });
    if (url.includes('/chat/channels')) {
      const c = (id: number, name: string, joined: boolean) => ({ id, name, topic: '', visibility: 'public', general: id === 1, default: false, archived: false, joined, people_count: 2 });
      return ok({ data: [c(1, 'general', true), c(4, 'deliveries', false)], can_create: true, can_administer: false, admins_only: false });
    }
    if (url.includes('/media')) return ok({ data: [] });
    return ok({ data: {} });
  });
});

const calls = (part: string) => sent.filter((s) => s.url.includes(part));

test('reading a public channel is not being in it: no box and no read mark until Join', async () => {
  const user = userEvent.setup();
  info = { ...JOINED, joined: false, can_post: false };
  inbox = [];
  render(<ChatScreen />);

  expect(await screen.findByText('You are reading #deliveries. Join to write here.')).toBeInTheDocument();
  expect(screen.queryByRole('textbox', { name: 'Message' })).not.toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Reply in thread' })).not.toBeInTheDocument();
  expect(calls('/read')).toHaveLength(0);
  expect(calls('/focus')).toHaveLength(0);

  await user.click(screen.getByRole('button', { name: 'Join channel' }));
  expect(await screen.findByRole('textbox', { name: 'Message' })).toBeInTheDocument();
  await waitFor(() => expect(calls('/read')).not.toHaveLength(0));
});

test('an archived channel can only be read, and only its people bring it back', async () => {
  info = { ...JOINED, archived: true, can_post: false };
  render(<ChatScreen />);
  expect(await screen.findByText(/This channel is archived/)).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Bring it back' })).not.toBeInTheDocument();
  expect(screen.queryByRole('textbox', { name: 'Message' })).not.toBeInTheDocument();
});

test('# finds a channel by keyboard, sends it as a link, and a link opens it', async () => {
  const user = userEvent.setup();
  render(<ChatScreen />);
  expect(await screen.findByRole('link', { name: '#general' })).toHaveAttribute('href', '/chat?c=1');

  const box = screen.getByRole('textbox', { name: 'Message' });
  await user.type(box, 'Look in #gen');
  await screen.findByRole('option', { name: /general/ });
  await user.keyboard('{Enter}');
  expect(box).toHaveValue('Look in #general ');
  await user.keyboard('{Enter}');
  await waitFor(() => expect(calls('/chats/4/messages')).toHaveLength(1));
  expect(calls('/chats/4/messages')[0].body).toMatchObject({ body: 'Look in #general', mentions: [{ type: 'channel', id: 1 }] });
});

test('a folded section keeps its unread count and the open chat, and the choice is kept', async () => {
  const user = userEvent.setup();
  inbox = [row(), row({ id: 5, title: 'ovens', unread: 3 }), row({ id: 6, title: 'noise', unread: 9, muted: true })];
  render(<ChatScreen />);
  const list = await screen.findByRole('navigation', { name: 'Chats' });
  await user.click(await within(list).findByRole('button', { name: 'Channels' }));

  expect(within(list).queryByText('ovens')).not.toBeInTheDocument();
  expect(within(list).getByText('deliveries')).toBeInTheDocument();
  // A muted channel doesn't ask for attention.
  expect(within(list).getByLabelText('3 unread')).toBeInTheDocument();
  expect(calls('/preferences')[0].body).toEqual({ sections: { ...sections, folded: ['channels'] } });
});

test('a section moves past the one on screen beside it, not past hidden ones', () => {
  const order = sections.order;
  expect(moveSection(order, ['channels', 'agents'], 'agents', -1)).toEqual(['starred', 'agents', 'channels', 'direct', 'customers']);
  expect(moveSection(order, ['channels', 'agents'], 'channels', 1)).toEqual(['starred', 'direct', 'customers', 'agents', 'channels']);
  expect(moveSection(order, ['channels', 'agents'], 'channels', -1)).toEqual(order);
});

test('a channel name has no spaces while it is typed, in any language', () => {
  expect(channelNameTyped('#New Ideas')).toBe('new-ideas');
  expect(channelNameTyped('طلبات اليوم')).toBe('طلبات-اليوم');
});

test('the browser joins a channel and opens it', async () => {
  const user = userEvent.setup();
  render(<ChatScreen />);
  await user.click(await screen.findByRole('button', { name: 'All channels' }));
  await user.click(await screen.findByRole('button', { name: 'Join #deliveries' }));
  await waitFor(() => expect(replace).toHaveBeenCalledWith('/chat?c=4', { scroll: false }));
  expect(calls('/chats/4/join')).toHaveLength(1);
});
