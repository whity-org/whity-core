/**
 * Reported messages and the workspace's settings for private chats (WHIT-1745,
 * design section 51 §8, §9).
 *
 * What would go wrong unnoticed: a decision that sends something else than was
 * chosen, a group offered "close" or a one to one chat "stop", a way from a
 * report into the rest of the chat, a report that names the reader shown as a
 * failure, private chats turned on with nobody to handle reports, and a save
 * that sends settings nobody touched.
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { render, screen, waitFor, within } from '@testing-library/react';

const mockApiFetch = jest.fn();
const mockGet = jest.fn();
const mockPatch = jest.fn();
const mockDelete = jest.fn();
jest.mock('@/lib/api/client', () => ({
  apiFetch: (...args: unknown[]) => mockApiFetch(...args),
  api: { GET: (...args: unknown[]) => mockGet(...args), PATCH: (...args: unknown[]) => mockPatch(...args), DELETE: (...args: unknown[]) => mockDelete(...args) },
}));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 7, profile_id: 7 } }) }));
jest.mock('@/lib/toast-context', () => {
  const toasts = { addToast: jest.fn() };
  return { useToast: () => toasts };
});
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, fallback: string, values?: Record<string, string | number>) => Object.entries(values ?? {}).reduce((s, [k, v]) => s.replace(`{${k}}`, String(v)), fallback);
  return { useTranslation: () => t, useLanguageDirection: () => 'ltr', useLanguageCode: () => 'en' };
});
jest.mock('@whity/features/datetime', () => {
  const show = (v: string | null) => v;
  const dates = { dateTime: show, time: show, date: show };
  return { useDateDisplay: () => dates };
});

import PrivateChatsSettingsPage from '@/app/(protected)/admin/settings/private-chats/page';
import { privateReportInboxHref } from '@/components/private-chats/private-chat-api';
import { PrivateReports } from '@/components/private-chats/private-reports';

const BASE = '/api/v1/me/private-chats/reports';
const report = {
  id: 3,
  chat_id: 4,
  type: 'group',
  group: { en: 'Class 4B', ar: null },
  message_id: 70,
  about: { profile_id: 22, name: 'Nour Learner' },
  reported_by: { profile_id: 20, name: 'Lina Learner' },
  reason: 'unkind',
  note: 'It hurt',
  outcome: null as string[] | null,
  can_open_again: false,
  decided_by: null as string | null,
  decided_at: null as string | null,
  created_at: '2026-12-22T09:00:00Z',
};
const lines = [
  { message_id: 69, author: { profile_id: 20, name: 'Lina Learner' }, body: 'Who has the book?', files: [], sent_at: '2026-12-22T08:58:00Z', was: null, until: null },
  { message_id: 70, author: { profile_id: 22, name: 'Nour Learner' }, body: 'Not you', files: [], sent_at: '2026-12-22T08:59:00Z', was: null, until: null },
];

type Answer = { status?: number; data?: unknown; error?: string };
let answers: Record<string, Answer>;
const asked = (key: string) => mockApiFetch.mock.calls.filter(([url, init]) => `${init?.method ?? 'GET'} ${url}` === key);

beforeEach(() => {
  jest.clearAllMocks();
  answers = { [`GET ${BASE}/to-decide`]: { data: [report] }, [`GET ${BASE}/3`]: { data: { ...report, messages: lines } } };
  mockApiFetch.mockImplementation((url: string, init: RequestInit = {}) => {
    const { status = 200, ...body } = answers[`${init.method ?? 'GET'} ${url}`] ?? { status: 404, error: 'Not found.' };
    return Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) });
  });
});

function Screen({ start = null as number | null }) {
  const [selected, setSelected] = React.useState(start);
  return <PrivateReports selected={selected} onSelect={setSelected} />;
}

test('a report in a group: the message marked, and what was chosen is what is sent', async () => {
  render(<Screen />);
  await userEvent.click(await screen.findByTestId('private-report-row'));
  expect(await screen.findByTestId('private-reported-message')).toHaveTextContent('Not you');
  const open = screen.getByTestId('private-report');
  expect(open).toHaveTextContent('Who has the book?');
  expect(open).toHaveTextContent('It hurt');
  expect(within(open).queryByRole('link')).not.toBeInTheDocument();
  expect(within(open).queryByRole('checkbox', { name: /Close this chat/ })).not.toBeInTheDocument();

  const go = within(open).getByRole('button', { name: 'Do this' });
  expect(go).toBeDisabled();
  await userEvent.click(within(open).getByRole('checkbox', { name: 'Remove the message for everybody' }));
  await userEvent.click(within(open).getByRole('checkbox', { name: 'Stop Nour Learner from writing in this group' }));
  await userEvent.click(within(open).getByRole('radio', { name: 'For 1 week' }));
  await userEvent.click(go);

  const sure = await screen.findByRole('alertdialog');
  expect(sure).toHaveTextContent('can’t be brought back');
  expect(asked(`POST ${BASE}/3/decide`)).toHaveLength(0);
  answers[`POST ${BASE}/3/decide`] = { data: { ...report, messages: [], outcome: ['remove', 'stop'], decided_by: 'Adam Admin', decided_at: '2026-12-22T10:00:00Z' } };
  answers[`GET ${BASE}/to-decide`] = { data: [] };
  await userEvent.click(within(sure).getByRole('button', { name: 'Do this' }));

  expect(await screen.findByTestId('private-report-outcome')).toHaveTextContent('Handled by Adam Admin');
  expect(JSON.parse(asked(`POST ${BASE}/3/decide`)[0][1].body)).toEqual({ actions: ['remove', 'stop'], stop_for: 'week' });
  expect(await screen.findByText('Nothing to look at')).toBeInTheDocument();
});

test('one to one: nothing is wrong sends no action, and a chat closed after a report can be opened again', async () => {
  const direct = { ...report, type: 'direct', group: null };
  answers[`GET ${BASE}/3`] = { data: { ...direct, messages: lines } };
  answers[`POST ${BASE}/3/decide`] = { data: { ...direct, messages: [], outcome: ['close'], can_open_again: true, decided_by: 'Adam Admin', decided_at: '2026-12-22T10:00:00Z' } };
  answers[`POST ${BASE}/3/open-again`] = { data: { ...direct, messages: [], outcome: ['close'], can_open_again: false, decided_by: 'Adam Admin', decided_at: '2026-12-22T10:00:00Z' } };
  render(<Screen start={3} />);

  expect(await screen.findByRole('checkbox', { name: /Close this chat/ })).toBeInTheDocument();
  expect(screen.queryByRole('checkbox', { name: /Stop/ })).not.toBeInTheDocument();
  await userEvent.click(screen.getByRole('button', { name: 'Nothing is wrong' }));
  await userEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Nothing is wrong' }));
  await waitFor(() => expect(asked(`POST ${BASE}/3/decide`)).toHaveLength(1));
  expect(JSON.parse(asked(`POST ${BASE}/3/decide`)[0][1].body)).toEqual({ actions: [] });

  await userEvent.click(await screen.findByRole('button', { name: 'Open this chat again' }));
  await userEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Open this chat again' }));
  await waitFor(() => expect(screen.queryByRole('button', { name: 'Open this chat again' })).not.toBeInTheDocument());
});

test('a message changed and taken back shows every wording, and nothing is left to remove', async () => {
  const messages = [lines[0], { ...lines[1], body: 'Kumquat', was: 'changed', until: '2026-12-22T09:01:00Z' }, { ...lines[1], body: 'Have a nice day', was: 'taken_back', until: '2026-12-22T09:02:00Z' }];
  answers[`GET ${BASE}/3`] = { data: { ...report, messages } };
  render(<Screen start={3} />);
  const shown = await screen.findAllByTestId('private-reported-message');
  expect(shown).toHaveLength(2);
  expect(shown[0]).toHaveTextContent('Before it was changed, 2026-12-22T09:01:00Z');
  expect(shown[0]).toHaveTextContent('Kumquat');
  expect(shown[1]).toHaveTextContent('Taken back, 2026-12-22T09:02:00Z');
  expect(screen.queryByRole('checkbox', { name: 'Remove the message for everybody' })).not.toBeInTheDocument();
  expect(screen.getByText(/nothing to remove/)).toBeInTheDocument();
  expect(screen.getByRole('checkbox', { name: 'Stop Nour Learner from writing in this group' })).toBeInTheDocument();
});

test('a report that isn’t the reader’s says so', async () => {
  answers[`GET ${BASE}/3`] = { status: 404, error: 'Not found.' };
  render(<Screen start={3} />);
  expect(await screen.findByText('This report isn’t for you')).toBeInTheDocument();
});

test('the page is not for somebody who handles no reports', async () => {
  answers[`GET ${BASE}/to-decide`] = { status: 403, error: 'Not for you.' };
  render(<Screen />);
  expect(await screen.findByText('Reported messages are for the people who handle them.')).toBeInTheDocument();
  expect(screen.queryByTestId('private-reports')).not.toBeInTheDocument();
});

test('the Inbox leads to the report, or to Roles when nobody can handle it', () => {
  expect(privateReportInboxHref({ resource_type: 'private_chat_report', resource_id: '3' })).toBe('/private-chats/reports?r=3');
  expect(privateReportInboxHref({ resource_type: 'private_chat_report_for_nobody', resource_id: null })).toBe('/admin/roles');
  expect(privateReportInboxHref({ resource_type: 'private_chat_few_handlers', resource_id: 'roles' })).toBe('/admin/roles');
  expect(privateReportInboxHref({ resource_type: 'private_chat_few_handlers', resource_id: null })).toBe('/private-chats/reports');
  expect(privateReportInboxHref({ resource_type: 'chat', resource_id: '3' })).toBeNull();
});

const settings = { enabled: false, groups_by: 'managers', everyone_may_write: true, may_reply_privately: true, may_show_names: false, may_send_files: true, private_messages: true, file_max_mb: 10, read_only_after_days: 14, keep_months: 12, outside_contact: null, moderators: 2, may_invite: false, invite_role_id: null as number | null, invite_domains: '', invite_any_address: false, suggested_domain: null as string | null, can_invite: false, invite_roles: [] as { id: number; name: string }[] };
const ok = (data: unknown) => Promise.resolve({ data: { data }, response: { ok: true, status: 200 } });

test('private chats can’t be turned on before two people handle reports', async () => {
  mockGet.mockImplementation(() => ok({ ...settings, moderators: 1 }));
  render(<PrivateChatsSettingsPage />);
  expect(await screen.findByTestId('private-chats-enabled')).toBeDisabled();
  expect(screen.getByTestId('private-chats-moderators')).toHaveTextContent('You need two before you turn this on');
  expect(screen.getByRole('link', { name: 'Choose them in Roles' })).toHaveAttribute('href', '/admin/roles');
});

test('saving sends only what was changed, and a wrong size is not sent', async () => {
  mockGet.mockImplementation(() => ok(settings));
  mockPatch.mockImplementation(() => ok({ ...settings, enabled: true }));
  render(<PrivateChatsSettingsPage />);
  await userEvent.click(await screen.findByTestId('private-chats-enabled'));
  // Changed and changed back: nothing to send.
  await userEvent.click(screen.getByTestId('private-chats-may_show_names'));
  await userEvent.click(screen.getByTestId('private-chats-may_show_names'));
  const size = screen.getByRole('spinbutton', { name: /Largest file/ });
  await userEvent.clear(size);
  await userEvent.type(size, '20');
  await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
  expect(await screen.findByText(/whole number from 1 to 10/)).toBeInTheDocument();
  expect(mockPatch).not.toHaveBeenCalled();

  await userEvent.clear(size);
  await userEvent.type(size, '5');
  await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
  await waitFor(() => expect(mockPatch).toHaveBeenCalledWith('/api/v1/private-chats/settings', { body: { enabled: true, file_max_mb: 5 } }));
});

test('a shorter time says how many chats it would delete, before saving', async () => {
  mockGet.mockImplementation((path: string) => (path.endsWith('/keeping') ? ok({ chats: 3 }) : ok({ ...settings, enabled: true })));
  render(<PrivateChatsSettingsPage />);
  const months = await screen.findByRole('spinbutton', { name: /Months they can read/ });
  await userEvent.clear(months);
  await userEvent.type(months, '18');
  expect(screen.queryByTestId('private-chats-would-go')).not.toBeInTheDocument();
  await userEvent.clear(months);
  await userEvent.type(months, '6');
  expect(await screen.findByTestId('private-chats-would-go')).toHaveTextContent('Chats this would delete a week from now, with their files: 3');
  expect(mockGet).toHaveBeenLastCalledWith('/api/v1/private-chats/keeping', { params: { query: { keep_months: 6 } } });
  expect(mockPatch).not.toHaveBeenCalled();
});

test('where no plugin supplies a list there is nothing to set', async () => {
  mockGet.mockImplementation(() => Promise.resolve({ error: {}, response: { ok: false, status: 404 } }));
  render(<PrivateChatsSettingsPage />);
  expect(await screen.findByText('No plugin here uses private chats')).toBeInTheDocument();
});

test('chats that are on stay on with one handler, and the page warns', async () => {
  mockGet.mockImplementation(() => ok({ ...settings, enabled: true, moderators: 1 }));
  mockPatch.mockImplementation(() => ok(settings));
  render(<PrivateChatsSettingsPage />);
  expect(await screen.findByTestId('private-chats-few-handlers')).toHaveTextContent('Only one person handles reported messages now');
  expect(screen.getByTestId('private-chats-enabled')).toBeEnabled();
  await userEvent.type(screen.getByRole('textbox', { name: /outside this workspace/ }), 'help@example.com');
  await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
  await waitFor(() => expect(mockPatch.mock.calls[0][1].body).toEqual({ outside_contact: 'help@example.com' }));
});

test('inviting people on a list needs their role and where to, and shows only where a plugin can do it', async () => {
  mockGet.mockImplementation((path: string) => (path.endsWith('/invitations') ? ok({ waiting: 0, lists: [], next_at: null }) : ok(settings)));
  const { unmount } = render(<PrivateChatsSettingsPage />);
  await screen.findByTestId('private-chats-enabled');
  expect(screen.queryByTestId('private-chats-invites')).not.toBeInTheDocument();
  unmount();

  mockGet.mockImplementation((path: string) => (path.endsWith('/invitations') ? ok({ waiting: 0, lists: [], next_at: null }) : ok({ ...settings, can_invite: true, suggested_domain: 'learnco.example', invite_roles: [{ id: 31, name: 'Learner' }, { id: 32, name: 'Guest' }] })));
  mockPatch.mockImplementation(() => Promise.resolve({ error: { error: 'x', details: { code: 'customer_area_off' } }, response: { ok: false, status: 409 } }));
  render(<PrivateChatsSettingsPage />);
  const may = await screen.findByTestId('private-chats-may_invite');
  await userEvent.click(may);
  await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
  expect(await screen.findByText('Choose the role that invited people get.')).toBeInTheDocument();
  await userEvent.click(screen.getByRole('radio', { name: 'Learner' }));
  // An empty box is not a yes to any address.
  await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
  expect(await screen.findByText(/or choose any address/)).toBeInTheDocument();
  expect(mockPatch).not.toHaveBeenCalled();
  await userEvent.click(screen.getByRole('button', { name: 'Use yours: learnco.example' }));
  await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
  await waitFor(() => expect(mockPatch.mock.calls[0][1].body).toEqual({ invite_role_id: 31, may_invite: true, invite_domains: 'learnco.example' }));
  expect(await screen.findByText(/First turn on the customer area/)).toBeInTheDocument();

  await userEvent.click(screen.getByRole('radio', { name: /^Any address/ }));
  await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
  await waitFor(() => expect(mockPatch.mock.calls[1]?.[1].body).toMatchObject({ may_invite: true, invite_any_address: true }));
});

test('the only role there is comes chosen', async () => {
  mockGet.mockImplementation((path: string) => (path.endsWith('/invitations') ? ok({ waiting: 0, lists: [], next_at: null }) : ok({ ...settings, can_invite: true, invite_roles: [{ id: 31, name: 'Learner' }] })));
  render(<PrivateChatsSettingsPage />);
  await userEvent.click(await screen.findByTestId('private-chats-may_invite'));
  expect(screen.getByRole('radio', { name: 'Learner' })).toBeChecked();
});

test('an administrator sees what waits in the workspace and stops it', async () => {
  let waiting = 40;
  mockGet.mockImplementation((path: string) => (path.endsWith('/invitations') ? ok({ waiting, lists: [], next_at: '2026-12-24T09:00:00Z' }) : ok({ ...settings, can_invite: true, may_invite: true, invite_role_id: 31, invite_any_address: true, invite_roles: [{ id: 31, name: 'Learner' }] })));
  mockDelete.mockImplementation(() => {
    waiting = 0;
    return ok({ stopped: 40 });
  });
  render(<PrivateChatsSettingsPage />);
  expect(await screen.findByTestId('private-chats-waiting')).toHaveTextContent('Invitations waiting to go: 40. Today’s limit is reached; the next goes after 2026-12-24T09:00:00Z.');
  await userEvent.click(screen.getByRole('button', { name: 'Stop them' }));
  expect(mockDelete).not.toHaveBeenCalled();
  await userEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Stop them' }));
  await waitFor(() => expect(screen.queryByTestId('private-chats-waiting')).not.toBeInTheDocument());
});
