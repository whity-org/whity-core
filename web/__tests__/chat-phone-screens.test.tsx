/**
 * Chat on a phone (UC.13, WHIT-2295): each screen is a step in the history.
 *
 * What would go wrong unnoticed: Back leaving Chat from inside a conversation,
 * a notification whose Back closes the app, a thread that takes its
 * conversation with it, and a phone that slides the page twice.
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { fireEvent, act, render, screen, waitFor } from '@testing-library/react';

// The real address: what the router does with the browser's own history.
jest.mock('next/navigation', () => {
  const { useSyncExternalStore } = jest.requireActual<typeof import('react')>('react');
  const listeners = new Set<() => void>();
  const tell = () => listeners.forEach((l) => l());
  const push = window.history.pushState.bind(window.history);
  const replace = window.history.replaceState.bind(window.history);
  // Like the router: a change that carries the router's own state isn't told.
  window.history.pushState = (data: Record<string, unknown> | null, title: string, url?: string | URL | null) => {
    push({ __NA: true, ...data }, title, url);
    if (!data?.__NA) tell();
  };
  window.history.replaceState = (data: Record<string, unknown> | null, title: string, url?: string | URL | null) => {
    replace({ __NA: true, ...data }, title, url);
    if (!data?.__NA) tell();
  };
  window.addEventListener('popstate', tell);
  const subscribe = (l: () => void) => {
    listeners.add(l);
    return () => listeners.delete(l);
  };
  return {
    useRouter: () => ({ push: jest.fn(), replace: jest.fn() }),
    useSearchParams: () => new URLSearchParams(useSyncExternalStore(subscribe, () => window.location.search)),
  };
});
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
jest.mock('@whity/features/i18n', () => ({ useTranslation: () => mockT, useLanguageDirection: () => 'ltr', useLanguageCode: () => 'en' }));
jest.mock('@whity/features/datetime', () => ({ deviceTimeZone: () => 'Asia/Amman',
  useDateDisplay: () => ({ dateTime: (v: string | null) => v, time: (v: string | null) => v, date: (v: string | null) => v }),
}));

import { ChatScreen } from '@/components/chat/chat-screen';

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
const root = message(20, 'Who fixes oven 2?', { thread: { count: 1, last_at: null, people: [] } });

const realMedia = window.matchMedia;
const realAgent = Object.getOwnPropertyDescriptor(window.navigator, 'userAgent');
beforeEach(() => {
  window.localStorage.clear();
  Element.prototype.scrollIntoView = jest.fn();
  window.matchMedia = ((q: string) => ({ matches: q.includes('max-width: 639'), media: q, addEventListener: () => undefined, removeEventListener: () => undefined })) as never;
  mockApiFetch.mockReset().mockImplementation((url: string) => {
    const ok = (body: unknown) => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) });
    if (url.includes('/chat/threads')) {
      return ok({ data: [{ root, latest: [message(26, 'Done')], unread: 1, cursor: 26, chat: { id: 4, type: 'group', title: 'Ovens' } }], more: false });
    }
    if (url.endsWith('/messages/20/thread')) return ok({ data: { root, replies: [message(26, 'He is here', { thread_root_id: 20, in_chat: false })], following: false } });
    if (url.includes('/state')) return ok({ data: { messages: [], changed: [], read_marks: [], typing: [], pinned: [], now: null } });
    if (url.endsWith('/chats/4')) return ok({ data: { ...chat, members: [{ ...person(8, 'Awss Haddad'), started: true }, person(7, 'Amro Saleh'), { ...person(9, 'Emad Nasser'), started: false }], my_member_id: 7, messages: [root], has_earlier: false } });
    if (url.includes('/chat/inbox')) return ok({ data: [chat], customers: false, threads: { unread: 0 } });
    if (url.includes('/chat/later')) return ok({ data: { saved: [], reminders: [], scheduled: [], drafts: [] } });
    return ok({ data: [] });
  });
});
afterEach(() => {
  window.matchMedia = realMedia;
  if (realAgent) Object.defineProperty(window.navigator, 'userAgent', realAgent);
  else delete (window.navigator as { userAgent?: string }).userAgent;
});

/** A page before Chat, then this address, as if a link had been followed. */
function arrive(address: string) {
  window.history.pushState(null, '', '/dashboard');
  window.history.pushState(null, '', address);
}
const at = () => window.location.pathname + window.location.search;
async function phoneBack() {
  await act(async () => {
    const gone = new Promise((done) => window.addEventListener('popstate', done, { once: true }));
    window.history.back();
    await gone;
  });
}
const conversation = () => screen.findByRole('region', { name: 'Ovens' });

test('Back goes thread, conversation, list, out', async () => {
  const user = userEvent.setup();
  arrive('/chat');
  render(<ChatScreen />);
  await user.click(await screen.findByRole('button', { name: /Ovens/ }));
  await conversation();
  expect(at()).toBe('/chat?c=4');
  await user.click(await screen.findByRole('button', { name: /1 reply/ }));
  await screen.findByRole('complementary', { name: 'Thread' });
  expect(at()).toBe('/chat?c=4&t=20');

  await phoneBack();
  expect(at()).toBe('/chat?c=4');
  await waitFor(() => expect(screen.queryByRole('complementary', { name: 'Thread' })).not.toBeInTheDocument());
  await phoneBack();
  expect(at()).toBe('/chat');
  await waitFor(() => expect(screen.queryByRole('region', { name: 'Ovens' })).not.toBeInTheDocument());
  await phoneBack();
  expect(at()).toBe('/dashboard');
});

test('the arrow does the same as Back, and leaves nothing behind it', async () => {
  const user = userEvent.setup();
  arrive('/chat');
  render(<ChatScreen />);
  const before = window.history.length;
  await user.click(await screen.findByRole('button', { name: /Ovens/ }));
  await conversation();
  await user.click(screen.getByRole('button', { name: 'Show details' }));
  expect(at()).toBe('/chat?c=4&pane=details');
  await user.click((await screen.findAllByRole('button', { name: 'Close details' }))[0]);
  await waitFor(() => expect(at()).toBe('/chat?c=4'));
  await user.click(screen.getByRole('button', { name: 'Back to chats' }));
  await waitFor(() => expect(at()).toBe('/chat'));
  expect(window.history.length).toBe(before + 2);
  await phoneBack();
  expect(at()).toBe('/dashboard');
});

test('a link to a reply opens it, and Back shows its conversation, then the list', async () => {
  arrive('/chat?c=4&m=26&t=20');
  render(<ChatScreen />);
  await screen.findByRole('complementary', { name: 'Thread' });
  expect(at()).toBe('/chat?c=4&m=26&t=20');
  await phoneBack();
  expect(at()).toBe('/chat?c=4&m=20');
  await conversation();
  await phoneBack();
  expect(at()).toBe('/chat');
  expect(await screen.findByRole('button', { name: /Ovens/ })).toBeInTheDocument();
  await phoneBack();
  expect(at()).toBe('/dashboard');
});

test('a reload puts no second list under the conversation', async () => {
  arrive('/chat?c=4');
  const first = render(<ChatScreen />);
  await conversation();
  first.unmount();
  const before = window.history.length;
  render(<ChatScreen />);
  await conversation();
  expect(window.history.length).toBe(before);
});

test('from Threads, Back returns to Threads', async () => {
  const user = userEvent.setup();
  arrive('/chat?view=threads');
  render(<ChatScreen />);
  await user.click((await screen.findAllByRole('button', { name: /Who fixes oven 2/ }))[0]);
  await screen.findByRole('complementary', { name: 'Thread' });
  await phoneBack();
  expect(at()).toBe('/chat?c=4&m=20');
  await phoneBack();
  expect(at()).toBe('/chat?view=threads');
});

test('an iPhone moves the page for the swipe, so Chat does not move it again; the arrow does', async () => {
  const user = userEvent.setup();
  Object.defineProperty(window.navigator, 'userAgent', { value: 'Mozilla/5.0 (iPhone; CPU iPhone OS 19_0 like Mac OS X)', configurable: true });
  arrive('/chat');
  const { container } = render(<ChatScreen />);
  const leaving = () => container.querySelector('[data-chat-screen="out"]');
  await user.click(await screen.findByRole('button', { name: /Ovens/ }));
  await conversation();
  await phoneBack();
  expect(at()).toBe('/chat');
  expect(leaving()).toBeNull();
  await user.click(await screen.findByRole('button', { name: /Ovens/ }));
  await conversation();
  await user.click(screen.getByRole('button', { name: 'Back to chats' }));
  await waitFor(() => expect(leaving()).not.toBeNull());
});

test('leaving a chat from its details goes to the list, not to the chat that has gone', async () => {
  const user = userEvent.setup();
  arrive('/chat');
  render(<ChatScreen />);
  await user.click(await screen.findByRole('button', { name: /Ovens/ }));
  await conversation();
  await user.click(screen.getByRole('button', { name: 'Show details' }));
  await user.click(await screen.findByRole('button', { name: 'Leave this chat' }));
  await waitFor(() => expect(at()).toBe('/chat'));
});

test('the details name one person as having started the chat', async () => {
  arrive('/chat?c=4&pane=details');
  render(<ChatScreen />);
  await screen.findByText('Emad Nasser');
  expect(screen.getAllByText('Started the chat')).toHaveLength(1);
  expect(screen.getAllByText('Joined')).toHaveLength(1);
});

test('Threads, Later and the status are behind one button', async () => {
  const user = userEvent.setup();
  arrive('/chat');
  render(<ChatScreen />);
  await screen.findByRole('button', { name: /Ovens/ });
  expect(screen.queryByRole('button', { name: /Threads$/ })).not.toBeInTheDocument();
  await user.click(screen.getByRole('button', { name: 'Threads, Later and your status' }));
  await user.click(await screen.findByRole('menuitem', { name: 'Later' }));
  expect(at()).toBe('/chat?view=later');
});

describe('where a thread opens', () => {
  const reply = (id: number, body: string, who = { type: 'person', profile_id: 8, name: 'Awss Haddad' }) => message(id, body, { thread_root_id: 20, in_chat: false, author: who });
  const serve = (thread: Record<string, unknown>) => {
    const others = mockApiFetch.getMockImplementation() as (url: string) => Promise<unknown>;
    mockApiFetch.mockImplementation((url: string) =>
      url.endsWith('/messages/20/thread') ? Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: { root, following: true, ...thread } }) }) : others(url)
    );
  };
  const tall = Object.getOwnPropertyDescriptor(Element.prototype, 'scrollHeight') as PropertyDescriptor;
  beforeEach(() => Object.defineProperty(Element.prototype, 'scrollHeight', { configurable: true, get: () => 2000 }));
  afterEach(() => Object.defineProperty(Element.prototype, 'scrollHeight', tall));
  const scroller = (line: HTMLElement) => line.closest('.overflow-y-auto') as HTMLElement;

  test('at the newest reply when all are read, with the first message one tap away', async () => {
    const user = userEvent.setup();
    serve({ replies: [reply(26, 'He is here'), reply(27, 'All done')], read_to: 27 });
    arrive('/chat?c=4&t=20');
    render(<ChatScreen />);
    const pane = scroller(await screen.findByText('All done'));
    expect(pane.scrollTop).toBe(2000);
    expect(screen.queryByText(/new$/)).not.toBeInTheDocument();
    pane.scrollTo = (({ top }: { top: number }) => {
      pane.scrollTop = top;
      fireEvent.scroll(pane);
    }) as never;
    await user.click(await screen.findByRole('button', { name: 'First message' }));
    expect(pane.scrollTop).toBe(0);
    expect(screen.queryByRole('button', { name: 'First message' })).not.toBeInTheDocument();
  });

  test('at the first unread reply from somebody else', async () => {
    serve({ replies: [reply(26, 'He is here'), reply(27, 'My own', { type: 'person', profile_id: 7, name: 'Amro Saleh' }), reply(28, 'New one'), reply(29, 'And another')], read_to: 26 });
    arrive('/chat?c=4&t=20');
    render(<ChatScreen />);
    const line = await screen.findByText('2 new');
    expect(line.parentElement?.parentElement?.textContent).toContain('New one');
    expect(scroller(line).scrollTop).not.toBe(2000);
  });
});
