/**
 * Status, and the words and hours a person chooses for notifications
 * (design section 47 §6, WHIT-1499).
 */

import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const calls: { url: string; method: string; body: unknown }[] = [];
let answer: (url: string, method: string, body: unknown) => unknown = () => ({});

jest.mock('@/lib/api/client', () => ({
  apiFetch: jest.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET';
    const body = init?.body ? JSON.parse(String(init.body)) : undefined;
    calls.push({ url, method, body });
    const data = answer(url, method, body);
    return { ok: data !== null, status: data !== null ? 200 : 422, json: async () => (data !== null ? { data } : { error: 'Too many words.' }) };
  }),
  api: {
    GET: jest.fn(async () => ({ data: { data: { on: false, from: '20:00', to: '08:00', days_off: [], time_zone: null } } })),
    PUT: jest.fn(async (_url: string, { body }: { body: unknown }) => ({ data: { data: body } })),
  },
}));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@whity/features/i18n', () => ({
  useLanguageCode: () => 'en',
  useTranslation: () => (_k: string, fallback: string, p?: Record<string, string>) => fallback.replace(/\{(\w+)\}/g, (_m, n: string) => p?.[n] ?? ''),
}));
jest.mock('@whity/features/datetime', () => ({
  deviceTimeZone: () => 'Asia/Amman',
  useDateDisplay: () => ({ date: (v: string) => `date ${v.slice(0, 10)}`, time: () => '18:00' }),
}));

import { api as http, apiFetch } from '@/lib/api/client';
import { chatApi } from '@/components/chat/chat-api';
import { ChatKeywords } from '@/components/chat/chat-keywords';
import { MyStatus, StatusMark, StatusNotice, endsAt } from '@/components/chat/chat-status';
import { QuietHoursSettings } from '@/components/settings/quiet-hours-settings';
import { setStatuses } from '@/lib/live-updates';
import type { ChatStatus } from '@/lib/chat-wire';

const api = chatApi(apiFetch as never);
const status = (over: Partial<ChatStatus> = {}): ChatStatus => ({ profile_id: 8, emoji: null, text: null, until: null, paused: false, away: null, ...over });

beforeEach(() => {
  calls.length = 0;
  act(() => setStatuses([]));
  jest.clearAllMocks();
});

test('a suggestion fills the status, and saving shows it', async () => {
  const user = userEvent.setup();
  answer = (_u, _m, body) => ({ statuses: [status({ ...(body as object), profile_id: 7 })] });
  render(<MyStatus api={api} myId={7} />);
  await user.click(screen.getByRole('button', { name: 'Set a status' }));
  const dialog = screen.getByRole('dialog');
  expect(within(dialog).getByRole('button', { name: 'Save' })).toBeDisabled();
  await user.click(within(dialog).getByRole('button', { name: 'Out sick' }));
  await user.click(within(dialog).getByRole('checkbox'));
  await user.click(within(dialog).getByRole('button', { name: 'Save' }));

  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  expect(calls[0]).toMatchObject({ url: '/api/v1/chat/status', method: 'PUT', body: { emoji: '🤒', text: 'Out sick', paused: true } });
  const until = new Date(String((calls[0].body as { until: string }).until));
  expect(until.toDateString()).toBe(new Date().toDateString());
  expect(screen.getByRole('button', { name: /Out sick · Until 18:00/ })).toBeInTheDocument();
  expect(screen.getByRole('img', { name: 'Notifications paused' })).toBeInTheDocument();
});

test('an own status keeps its end, and can be cleared', async () => {
  const user = userEvent.setup();
  const until = new Date(Date.now() + 3 * 86_400_000).toISOString();
  act(() => setStatuses([status({ profile_id: 7, emoji: '🎧', text: 'Focus', until })]));
  answer = () => ({ statuses: [] });
  render(<MyStatus api={api} myId={7} />);
  await user.click(screen.getByRole('button', { name: /Focus/ }));
  await user.type(screen.getByRole('textbox'), ' time');
  await user.click(screen.getByRole('button', { name: 'Save' }));
  expect(calls[0].body).toEqual({ emoji: '🎧', text: 'Focus time', until, paused: false });

  act(() => setStatuses([status({ profile_id: 7, emoji: '🎧', text: 'Focus', until })]));
  await user.click(screen.getByRole('button', { name: /Focus/ }));
  await user.click(screen.getByRole('button', { name: 'Clear status' }));
  expect(calls[1].method).toBe('DELETE');
  expect(await screen.findByRole('button', { name: 'Set a status' })).toBeInTheDocument();
});

test('when a status ends', () => {
  const now = new Date(2026, 11, 3, 23, 40);
  expect(endsAt('never', now)).toBeNull();
  expect(new Date(endsAt('30m', now) ?? '')).toEqual(new Date(2026, 11, 4, 0, 10));
  expect(new Date(endsAt('today', now) ?? '')).toEqual(new Date(2026, 11, 3, 23, 59, 59));
  expect(new Date(endsAt('week', now) ?? '')).toEqual(new Date(2026, 11, 10, 23, 59, 59));
});

test('away shows beside the name and over the message box', () => {
  act(() => setStatuses([status({ away: { back_on: '2026-12-09', message: 'Ask Emad.' } }), status({ profile_id: 9, emoji: '☕' })]));
  const { container, rerender } = render(
    <>
      <StatusMark profileId={8} />
      <StatusNotice profileId={8} name="Awss Haddad" />
    </>
  );
  expect(screen.getByRole('img', { name: 'Away · Back on date 2026-12-09' })).toHaveTextContent('🌴');
  expect(screen.getByText(/Awss is away. Back on date 2026-12-09./)).toBeInTheDocument();
  expect(screen.getByText('Ask Emad.')).toBeInTheDocument();
  // An everyday status needs no notice, and nobody's status shows nothing.
  rerender(<StatusNotice profileId={9} name="Ahmad Khalil" />);
  expect(container).toBeEmptyDOMElement();
  rerender(<StatusMark profileId={null} />);
  expect(container).toBeEmptyDOMElement();
});

test('keywords are added and removed, and a refusal says why', async () => {
  const user = userEvent.setup();
  answer = (_u, method, body) => (method === 'PUT' ? body : { keywords: ['oven'] });
  render(<ChatKeywords />);
  await user.type(await screen.findByRole('textbox', { name: 'A word or phrase' }), ' طحين {Enter}');
  expect(await screen.findByText('طحين')).toBeInTheDocument();
  expect(calls[1]).toMatchObject({ url: '/api/v1/chat/keywords', method: 'PUT', body: { keywords: ['oven', 'طحين'] } });
  expect(screen.getByRole('textbox')).toHaveValue('');
  await user.click(screen.getByRole('button', { name: 'Remove oven' }));
  await waitFor(() => expect(screen.queryByText('oven')).toBeNull());

  answer = () => null;
  await user.type(screen.getByRole('textbox'), 'sugar{Enter}');
  expect(await screen.findByRole('alert')).toHaveTextContent('Too many words.');
  expect(screen.getByRole('textbox')).toHaveValue('sugar');
});

test('turning quiet hours on uses this device’s time zone; days off wait for Save', async () => {
  const user = userEvent.setup();
  render(<QuietHoursSettings />);
  await user.click(await screen.findByRole('switch', { name: 'Use quiet hours' }));
  expect(http.PUT).toHaveBeenLastCalledWith('/api/v1/me/quiet-hours', { body: { on: true, from: '20:00', to: '08:00', days_off: [], time_zone: 'Asia/Amman' } });
  const save = await screen.findByRole('button', { name: 'Save' });
  await waitFor(() => expect(save).toBeDisabled());
  await user.click(screen.getByRole('button', { name: 'Sat' }));
  await user.click(screen.getByRole('button', { name: 'Fri' }));
  act(() => screen.getByLabelText('From').focus());
  await user.keyboard('21:30');
  expect(http.PUT).toHaveBeenCalledTimes(1);
  await user.click(save);
  expect(http.PUT).toHaveBeenLastCalledWith('/api/v1/me/quiet-hours', { body: expect.objectContaining({ from: '21:30', days_off: [5, 6] }) });
});
