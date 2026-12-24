/**
 * Private chats (WHIT-1745, design section 51).
 *
 * What would go wrong unnoticed: a customer's calls going to the session's
 * workspace instead of the handle's, a message box where nobody may write, the
 * words of a failed message lost, staff who can't tell a private chat from a
 * team chat, a private chat section shown to people it has nothing to do with,
 * and Reply privately that forgets what it answers.
 */

import React from 'react';
import userEvent from '@testing-library/user-event';
import { act, render, renderHook, screen, waitFor, within } from '@testing-library/react';

const mockApiFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({ apiFetch: (...args: unknown[]) => mockApiFetch(...args), api: { GET: jest.fn(() => new Promise(() => undefined)) } }));
let mockPerson = 7;
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: mockPerson, profile_id: mockPerson } }) }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, fallback: string, values?: Record<string, string | number>) => Object.entries(values ?? {}).reduce((s, [k, v]) => s.replace(`{${k}}`, String(v)), fallback);
  return { useTranslation: () => t, useLanguageDirection: () => 'ltr', useLanguageCode: () => 'en' };
});
jest.mock('@whity/features/datetime', () => {
  const show = (v: string | null) => v;
  const dates = { dateTime: show, time: show, date: (v: string | null) => v?.slice(0, 10) ?? null };
  return { useDateDisplay: () => dates };
});

import { areaBase, privateChatApi, SESSION_BASE } from '@/components/private-chats/private-chat-api';
import { GroupPanel } from '@/components/private-chats/group-panel';
import { PrivateChatsHome } from '@/components/private-chats/private-chats-home';
import { PrivateComposer } from '@/components/private-chats/private-composer';
import { PrivateStaffSection } from '@/components/private-chats/staff-section';
import { usePrivateChats } from '@/components/private-chats/use-private-chats';
import { sinceMessage, withFresh } from '@/components/private-chats/private-thread';
import { daysLine } from '@/components/private-chats/words';
import { receiveNudge } from '@/lib/live-updates';
import { nameInSentence } from '@/lib/chat-format';
import { forgetPrivateDrafts } from '@/lib/private-chat-drafts';

const AREA = areaBase('learnco');
const group = { id: 4, type: 'group', name: { en: 'Class 4B', ar: 'الصف 4ب' }, my_role: 'person', can_write: false, why_not: 'managers_only', unread: 1, last_message_at: '2026-12-22T09:00:00Z' };
const groupDetail = {
  ...group,
  managers: [{ profile_id: 10, name: 'Carla Coach' }],
  people_count: 12,
  settings: { everyone_writes: false, reply_privately: true, show_names: false, files: true },
  paused_until: null,
  ends_on: null,
  stopped_until: null,
  notify: 'usual',
  readable_until: null,
};
const direct = { id: 9, type: 'direct', with: { profile_id: 10, name: 'Carla Coach' }, my_role: 'person', can_write: true, why_not: null, closed_as: null, unread: 0, last_message_at: '2026-12-22T08:00:00Z' };
const directDetail = { ...direct, lists: [{ en: 'Class 4B', ar: null }], files: false, staff: { takes_messages: true, note: null, usual: { days: [0, 1, 2, 3, 4], from: '09:00', to: '15:00', now: true, next: '2026-12-23T07:00:00Z' } }, notify: 'usual', readable_until: null };
const line = (over: Record<string, unknown>) => ({ id: 70, body: 'Bring your books', author: { profile_id: 10, name: 'Carla Coach', role: 'manager' }, mine: false, can_edit: false, can_delete: false, can_report: true, files: [], edited_at: null, removed: null, created_at: '2026-12-22T09:00:00Z', ...over });

type Answer = { status?: number; data?: unknown; error?: string; details?: Record<string, unknown> };
let answers: Record<string, Answer | ((init: RequestInit) => Answer)>;

function serve(base: string) {
  mockApiFetch.mockImplementation((url: string, init: RequestInit = {}) => {
    const key = `${init.method ?? 'GET'} ${url.startsWith(base) ? url.slice(base.length) : `ELSEWHERE ${url}`}`;
    const found = answers[key] ?? {};
    const { status = 200, ...body } = typeof found === 'function' ? found(init) : found;
    return Promise.resolve({ ok: status < 400, status, json: () => Promise.resolve(body) });
  });
}

const asked = (key: string) => mockApiFetch.mock.calls.filter(([url, init]) => `${init?.method ?? 'GET'} ${url}` === key);

beforeEach(() => {
  forgetPrivateDrafts();
  mockPerson = 7;
  mockApiFetch.mockReset();
  answers = {
    'GET ': { data: { on: true, groups: [group], lists: [] } },
    'GET /direct': { data: [] },
    'GET /contacts': { data: { staff: [], lists: [] } },
    'GET /reports': { data: [] },
    'GET /4': { data: groupDetail },
    'GET /4/messages/70/report': { data: { somebody: true, outside_contact: null } },
    'GET /4/messages': { data: [line({})] },
    'GET /direct/9': { data: directDetail },
    'GET /direct/9/messages': { data: [] },
  };
});

function Home({ base = AREA, start = null as number | null }) {
  const [selected, setSelected] = React.useState(start);
  return <PrivateChatsHome base={base} selected={selected} onSelect={setSelected} />;
}

test('a customer reads and answers in the workspace of the address', async () => {
  serve(AREA);
  answers['POST /direct'] = { data: directDetail };
  answers['POST /direct/9/messages'] = { status: 201, data: line({ id: 80, body: 'Which books?', mine: true }) };
  render(<Home />);

  await userEvent.click(await screen.findByText('Class 4B'));
  await screen.findByText('Bring your books');
  // Only managers write here: words instead of a box.
  expect(screen.getByTestId('private-why-not')).toHaveTextContent('choose Reply privately');
  expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
  await waitFor(() => expect(asked(`POST ${AREA}/4/read`)).toHaveLength(1));

  // The list leaves out a chat nobody has written in, as the server does.
  await userEvent.click(screen.getByRole('button', { name: /^Actions for/ }));
  await userEvent.click(await screen.findByRole('menuitem', { name: 'Reply privately' }));

  const box = await screen.findByRole('textbox', { name: 'Message' });
  expect(screen.getByText('Answering privately')).toBeInTheDocument();
  expect(screen.getByText('Usually answers Sunday to Thursday, ⁦09:00⁩ to ⁦15:00⁩')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Add a photo or file' })).not.toBeInTheDocument();
  await userEvent.type(box, 'Which books?{Enter}');

  await waitFor(() => expect(asked(`POST ${AREA}/direct/9/messages`)).toHaveLength(1));
  expect(JSON.parse(asked(`POST ${AREA}/direct/9/messages`)[0][1].body)).toMatchObject({ body: 'Which books?', quote_message_id: 70 });
  await waitFor(() => expect(box).toHaveValue(''));
  expect(mockApiFetch.mock.calls.every(([url]) => String(url).startsWith(AREA))).toBe(true);
});

test('a message that failed keeps its words, and trying again sends the same one', async () => {
  serve(AREA);
  answers['GET '] = { data: { on: true, groups: [], lists: [] } };
  answers['GET /direct'] = { data: [direct] };
  answers['POST /direct/9/messages'] = { status: 429, error: 'Said by the server', details: { code: 'too_many_messages' } };
  render(<Home start={9} />);

  const box = await screen.findByRole('textbox', { name: 'Message' });
  await userEvent.type(box, 'Hello');
  await userEvent.click(screen.getByRole('button', { name: 'Send' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('Wait a few minutes, then send it.');
  expect(box).toHaveValue('Hello');

  answers['POST /direct/9/messages'] = { status: 201, data: line({ id: 81, body: 'Hello', mine: true }) };
  await userEvent.click(screen.getByRole('button', { name: 'Send' }));
  await waitFor(() => expect(box).toHaveValue(''));
  const [first, second] = asked(`POST ${AREA}/direct/9/messages`).map(([, init]) => JSON.parse(init.body).client_id);
  expect(second).toBe(first);
});

test('somebody chooses what one chat tells them, from the choices that differ', async () => {
  serve(AREA);
  answers['PATCH /4/notify'] = { data: { level: 'nothing' } };
  render(<Home start={4} />);

  await userEvent.click(await screen.findByRole('button', { name: 'Notifications' }));
  // Announcements only: as usual already is every one of them.
  expect(screen.getAllByRole('menuitemradio').map((one) => one.textContent)).toEqual(['Every announcement', 'Nothing']);
  expect(screen.getByRole('menuitemradio', { name: 'Every announcement' })).toBeChecked();
  answers['GET /4'] = { data: { ...groupDetail, notify: 'nothing', settings: { ...groupDetail.settings, everyone_writes: true } } };
  await userEvent.click(screen.getByRole('menuitemradio', { name: 'Nothing' }));

  await waitFor(() => expect(asked(`PATCH ${AREA}/4/notify`)).toHaveLength(1));
  expect(JSON.parse(asked(`PATCH ${AREA}/4/notify`)[0][1].body)).toEqual({ level: 'nothing' });
  await userEvent.click(await screen.findByRole('button', { name: 'Notifications' }));
  await waitFor(() => expect(screen.getAllByRole('menuitemradio')).toHaveLength(3));
  expect(screen.getByRole('menuitemradio', { name: 'Nothing' })).toBeChecked();
});

test('a group that ended says until when it can be read', async () => {
  serve(AREA);
  answers['GET /4'] = { data: { ...groupDetail, why_not: 'ended', readable_until: '2027-12-22' } };
  render(<Home start={4} />);
  expect(await screen.findByTestId('private-why-not')).toHaveTextContent('You can read it until 2027-12-22. Then it is deleted.');
});

test('a report asks for a reason and says who sees it', async () => {
  serve(AREA);
  answers['POST /4/messages/70/report'] = { status: 201, data: { id: 1 } };
  render(<Home start={4} />);
  await userEvent.click(await screen.findByRole('button', { name: /^Actions for/ }));
  await userEvent.click(await screen.findByRole('menuitem', { name: 'Report' }));

  const dialog = await screen.findByRole('dialog');
  expect(dialog).toHaveTextContent('Carla Coach isn’t told');
  expect(within(dialog).getByRole('button', { name: 'Send report' })).toBeDisabled();
  await userEvent.click(within(dialog).getByRole('radio', { name: 'A threat' }));
  answers['GET /reports'] = { data: [{ message_id: 70, chat_id: 4, handled: false }] };
  await userEvent.click(within(dialog).getByRole('button', { name: 'Send report' }));
  expect(await screen.findByText('Your report was sent')).toBeInTheDocument();
  expect(JSON.parse(asked(`POST ${AREA}/4/messages/70/report`)[0][1].body)).toEqual({ reason: 'threat' });
  expect(await screen.findByText('You reported this')).toBeInTheDocument();
});

test('somebody who doesn’t take messages now can’t be opened', async () => {
  serve(AREA);
  answers['GET /contacts'] = { data: { staff: [{ profile_id: 11, name: 'Omar Coach', lists: [], takes_messages: false, note: 'Ask me on Mondays', usual: null }], lists: [] } };
  render(<Home />);
  const row = await screen.findByTestId('private-staff-row');
  expect(row).toBeDisabled();
  expect(row).toHaveTextContent('Doesn’t take private messages now');
  expect(row).toHaveTextContent('Ask me on Mondays');
});

function Section({ onOpen = () => undefined }: { onOpen?: (id: number) => void }) {
  const api = React.useMemo(() => privateChatApi(SESSION_BASE), []);
  return <PrivateStaffSection api={api} chats={usePrivateChats(api)} selected={null} onOpen={onOpen} />;
}

test('staff see a section of its own with every row marked, and nothing at all when it isn’t for them', async () => {
  serve(SESSION_BASE);
  answers['GET '] = { data: { on: true, groups: [{ ...group, my_role: 'manager', can_write: true, why_not: null }], lists: [{ type: 'acme:class', id: '43', name: { en: 'Class 5A', ar: null } }] } };
  answers['POST '] = { status: 201, data: { id: 12 } };
  const opened = jest.fn();
  const { unmount } = render(<Section onOpen={opened} />);
  expect(within(await screen.findByTestId('private-chat-row')).getByText('Private')).toBeInTheDocument();
  await userEvent.click(screen.getByRole('button', { name: 'New private chat' }));
  await userEvent.click(await screen.findByRole('button', { name: /Class 5A/ }));
  await waitFor(() => expect(opened).toHaveBeenCalledWith(12));
  expect(JSON.parse(asked(`POST ${SESSION_BASE}`)[0][1].body)).toEqual({ type: 'acme:class', id: '43' });
  unmount();

  answers['GET '] = { data: { on: false, groups: [], lists: [] } };
  mockApiFetch.mockClear();
  render(<Section />);
  await act(async () => undefined);
  expect(screen.queryByTestId('private-section')).not.toBeInTheDocument();
  expect(asked(`GET ${SESSION_BASE}/direct`)).toHaveLength(0);
});

test('every message on screen is asked again, and none is left out when more than a page came in', async () => {
  // 1 to 230, of which 100 to 230 are on the server's newest pages; 120 is the oldest on screen.
  const page = jest.fn(async (before = 231) => Array.from({ length: 50 }, (_, i) => line({ id: before - 50 + i, body: 'as it is now' })) as never[]);
  const { messages, start } = await sinceMessage(page, 120);
  expect(start).toBe(false);
  expect(page.mock.calls.map(([before]) => before)).toEqual([undefined, 181, 131]);
  expect(messages.map((m: { id: number }) => m.id)).toEqual(Array.from({ length: 150 }, (_, i) => 81 + i));

  const m = (id: number, body: string) => line({ id, body }) as never;
  const bodies = (all: unknown[]) => (all as { id: number; body: string }[]).map((x) => [x.id, x.body]);
  expect(bodies(withFresh([m(1, 'opened meanwhile'), m(5, 'typo'), m(6, 'gone')], [m(5, 'fixed'), m(7, 'new')], false))).toEqual([[1, 'opened meanwhile'], [5, 'fixed'], [7, 'new']]);
  // From the chat's start: what the server no longer has goes.
  expect(bodies(withFresh([m(1, 'deleted'), m(5, 'typo')], [m(5, 'fixed')], true))).toEqual([[5, 'fixed']]);
  expect(withFresh([m(1, 'deleted')], [], true)).toEqual([]);
});

test('what one person wrote never shows to the next on the same page', async () => {
  serve(AREA);
  answers['GET /direct'] = { data: [direct] };
  const first = render(<Home start={9} />);
  await userEvent.type(await screen.findByRole('textbox', { name: 'Message' }), 'A secret');
  first.unmount();

  // Still there for whoever wrote it, and for nobody else.
  mockPerson = 8;
  const second = render(<Home start={9} />);
  expect(await screen.findByRole('textbox', { name: 'Message' })).toHaveValue('');
  second.unmount();
  mockPerson = 7;
  const third = render(<Home start={9} />);
  expect(await screen.findByRole('textbox', { name: 'Message' })).toHaveValue('A secret');
  third.unmount();
  forgetPrivateDrafts();
  render(<Home start={9} />);
  expect(await screen.findByRole('textbox', { name: 'Message' })).toHaveValue('');
});

test('a quote that was taken away doesn’t come back with the chat', async () => {
  serve(AREA);
  answers['POST /direct'] = { data: directDetail };
  answers['GET /direct'] = { data: [direct] };
  render(<Home start={4} />);
  await userEvent.click(await screen.findByRole('button', { name: /^Actions for/ }));
  await userEvent.click(await screen.findByRole('menuitem', { name: 'Reply privately' }));
  await screen.findByText('Answering privately');
  await userEvent.click(screen.getByRole('button', { name: 'Stop replying' }));

  await userEvent.click(within(screen.getByRole('navigation')).getByText('Class 4B'));
  await screen.findByTestId('private-why-not');
  await userEvent.click(within(screen.getByRole('navigation')).getByText('Carla Coach'));
  await screen.findByRole('textbox', { name: 'Message' });
  expect(screen.queryByText('Answering privately')).not.toBeInTheDocument();
});

test('switched off: the staff’s names go, and nothing more is asked', async () => {
  serve(AREA);
  answers['GET /contacts'] = { data: { staff: [{ profile_id: 11, name: 'Karim Coach', takes_messages: true, note: null, usual: null, lists: [] }], lists: [] } };
  const api = privateChatApi(AREA);
  const { result } = renderHook(() => usePrivateChats(api));
  const names = () => result.current.contacts.staff.map((s) => s.name);
  await waitFor(() => expect(names()).toEqual(['Karim Coach']));

  answers['GET '] = { data: { on: false, groups: [], lists: [] } };
  mockApiFetch.mockClear();
  await act(() => result.current.reload());
  expect(names()).toEqual([]);
  expect(asked(`GET ${AREA}/contacts`)).toHaveLength(0);

  answers['GET '] = { data: { on: true, groups: [], lists: [] } };
  await act(() => result.current.reload());
  expect(names()).toEqual(['Karim Coach']);
  answers['GET '] = { status: 404, error: 'Not found' };
  await act(() => result.current.reload());
  expect(names()).toEqual([]);
});

test('a chat that can’t be reached can be left, and tried again', async () => {
  serve(AREA);
  answers['GET '] = { status: 500 };
  render(<Home start={4} />);
  await userEvent.click(await screen.findByRole('button', { name: 'Try again' }));
  // The list, which says so, isn't the part a phone hides.
  expect(screen.getByRole('navigation').className).not.toContain('hidden');
  answers['GET '] = { data: { on: true, groups: [group], lists: [] } };
  await userEvent.click(screen.getByRole('button', { name: 'Try again' }));
  expect(await screen.findByText('Bring your books')).toBeInTheDocument();
});

test('a new message is read out once, not the whole chat, and a hidden name stays hidden', async () => {
  serve(AREA);
  answers['GET /4/messages'] = { data: [line({ id: 70 }), line({ id: 71, body: 'Which one?', author: { profile_id: null, name: null, role: 'person' } })] };
  render(<Home start={4} />);
  expect(await screen.findByText('Somebody in the group')).toBeInTheDocument();
  const news = screen.getByTestId('private-news');
  expect(news).toBeEmptyDOMElement();
  expect(screen.getByRole('button', { name: 'Actions for the message of Carla Coach, 2026-12-22T09:00:00Z' })).toBeInTheDocument();

  answers['GET /4/messages'] = { data: [line({ id: 70 }), line({ id: 72, body: 'The blue one' })] };
  act(() => receiveNudge(JSON.stringify({ chat: 4, kind: 'message' })));
  await waitFor(() => expect(news).toHaveTextContent('Carla Coach: The blue one'));
  // Removed since: it isn't on screen any more.
  expect(screen.queryByText('Which one?')).not.toBeInTheDocument();
});

test('days that follow each other read as a range, over the week’s end too', () => {
  const to = (a: string, b: string) => `${a} to ${b}`;
  expect(daysLine([4, 3, 2, 1, 0], 'en', to)).toBe('Sunday to Thursday');
  expect(daysLine([5, 6, 0], 'en', to)).toBe('Friday to Sunday');
  expect(daysLine([1, 3], 'en', to)).toBe('Monday and Wednesday');
});

test('whoever deletes or edits is told that a report still shows it, and a deleted message can be reported', async () => {
  serve(AREA);
  answers['GET /direct'] = { data: [direct] };
  answers['GET /direct/9/messages'] = {
    data: [line({ id: 90, body: 'Hello', mine: true, can_edit: true, can_delete: true, can_report: false }), line({ id: 91, body: '', removed: 'author' }), line({ id: 92, body: '', removed: 'author', can_report: false })],
  };
  answers['POST /direct/9/messages/91/report'] = { status: 201, data: { id: 1 } };
  render(<Home start={9} />);

  // The third has no menu: its words are gone for good.
  const [mine, gone] = await screen.findAllByRole('button', { name: /^Actions for/ });
  expect(screen.getAllByRole('button', { name: /^Actions for/ })).toHaveLength(2);
  await userEvent.click(mine);
  await userEvent.click(await screen.findByRole('menuitem', { name: 'Edit' }));
  expect(await screen.findByText(/^The earlier words disappear for everyone here\./)).toHaveTextContent('can still see them for 30 days');
  await userEvent.click(mine);
  await userEvent.click(await screen.findByRole('menuitem', { name: 'Delete' }));
  const sure = await screen.findByRole('alertdialog');
  expect(sure).toHaveTextContent('It disappears for everyone here. If somebody reports it, those who handle reports can still see it for 30 days.');
  await userEvent.click(within(sure).getByRole('button', { name: 'Keep it' }));

  await userEvent.click(gone);
  expect((await screen.findAllByRole('menuitem')).map((item) => item.textContent)).toEqual(['Report']);
});

test('a report nobody here can read says so before it is sent, with who to turn to', async () => {
  serve(AREA);
  answers['GET /4/messages/70/report'] = { data: { somebody: false, outside_contact: 'help@example.com' } };
  answers['POST /4/messages/70/report'] = { status: 201, data: { id: 1 } };
  render(<Home start={4} />);
  await userEvent.click(await screen.findByRole('button', { name: /^Actions for/ }));
  await userEvent.click(await screen.findByRole('menuitem', { name: 'Report' }));

  const warning = await screen.findByTestId('private-report-nobody');
  expect(warning).toHaveTextContent('Nobody else in this workspace can read this report now');
  expect(warning).toHaveTextContent('help@example.com');
  expect(asked(`POST ${AREA}/4/messages/70/report`)).toHaveLength(0);
  await userEvent.click(screen.getAllByRole('radio')[1]);
  await userEvent.click(screen.getByRole('button', { name: 'Send report' }));
  expect(await screen.findByText(/Nobody else here can read it yet/)).toBeInTheDocument();
  expect(screen.getByText('help@example.com')).toBeInTheDocument();
});

test('a plugin’s own words name the staff section and the people to write to', async () => {
  const labels = { section: { en: 'Class chats', ar: 'محادثات الصفوف' }, people: { en: 'Your coaches', ar: 'مدربوك' } };
  answers['GET '] = { data: { on: true, groups: [group], lists: [], labels } };
  answers['GET /contacts'] = { data: { staff: [{ profile_id: 11, name: 'Omar Coach', lists: [], takes_messages: true, note: null, usual: null }], lists: [] } };
  serve(AREA);
  const { unmount } = render(<Home />);
  expect(await screen.findByText('Your coaches')).toBeInTheDocument();
  expect(screen.queryByText('People you can write to')).not.toBeInTheDocument();
  unmount();

  serve('/api/v1/me/private-chats');
  render(<Section onOpen={jest.fn()} />);
  expect(await screen.findByRole('region', { name: 'Class chats' })).toBeInTheDocument();
  expect(screen.queryByText('Private chats')).not.toBeInTheDocument();
});

const invites = { on: true, people: [{ name: 'Lina Learner', state: 'account' }, { name: 'Nour Learner', state: 'not_invited' }, { name: 'Omar Learner', state: 'invited' }], new: 1, again: 1, not_allowed: 0, waiting: 0, next_at: null as string | null };

test('a manager invites the people with no account, and a number that changed is shown before sending again', async () => {
  serve(SESSION_BASE);
  answers['GET /4'] = { data: { ...groupDetail, my_role: 'manager' } };
  answers['GET /4/people'] = { data: [] };
  answers['GET /4/invitations'] = { data: invites };
  render(<GroupPanel api={privateChatApi(SESSION_BASE)} chat={{ ...groupDetail, my_role: 'manager' } as never} onClose={jest.fn()} onChat={jest.fn()} onChanged={jest.fn()} />);

  const section = await screen.findByTestId('invite-people');
  expect(section).toHaveTextContent('Nour LearnerNot invited');
  expect(section).not.toHaveTextContent('Lina Learner');
  await userEvent.click(within(section).getByRole('button', { name: 'Invite 1' }));
  expect(asked(`POST ${SESSION_BASE}/4/invitations`)).toHaveLength(0);

  answers['POST /4/invitations'] = { status: 409, error: 'The list changed.' };
  answers['GET /4/invitations'] = { data: { ...invites, new: 2 } };
  const dialog = await screen.findByRole('dialog', { name: /Send an invitation to 1/ });
  await userEvent.click(within(dialog).getByRole('button', { name: 'Send' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('The list just changed');
  const again = await screen.findByRole('dialog', { name: /Send an invitation to 2/ });

  answers['POST /4/invitations'] = { status: 202, data: { ...invites, new: 0, waiting: 2, next_at: '2026-12-24T09:00:00Z' } };
  await userEvent.click(within(again).getByRole('button', { name: 'Send' }));
  await waitFor(() => expect(section).toHaveTextContent('Emails waiting to go: 2. Today’s limit is reached; the next goes after 2026-12-24T09:00:00Z.'));
  expect(asked(`POST ${SESSION_BASE}/4/invitations`).map(([, init]) => JSON.parse(init.body))).toEqual([{ who: 'new', count: 1 }, { who: 'new', count: 2 }]);
});

test('nothing about inviting shows to a manager who may not, or to somebody who only reads', async () => {
  serve(SESSION_BASE);
  answers['GET /4/people'] = { data: [] };
  answers['GET /4/invitations'] = { data: { ...invites, on: false, people: [] } };
  const panel = (role: string) => <GroupPanel api={privateChatApi(SESSION_BASE)} chat={{ ...groupDetail, my_role: role } as never} onClose={jest.fn()} onChat={jest.fn()} onChanged={jest.fn()} />;
  const { unmount } = render(panel('manager'));
  await waitFor(() => expect(asked(`GET ${SESSION_BASE}/4/invitations`)).toHaveLength(1));
  expect(screen.queryByTestId('invite-people')).not.toBeInTheDocument();
  unmount();
  render(panel('helper'));
  await waitFor(() => expect(asked(`GET ${SESSION_BASE}/4/people`)).toHaveLength(2));
  expect(asked(`GET ${SESSION_BASE}/4/invitations`)).toHaveLength(1);
});

test('an address of a chat that is gone says so', async () => {
  serve(AREA);
  answers['GET /direct/77'] = { status: 404, error: 'Not found' };
  answers['GET /direct/77/messages'] = { status: 404, error: 'Not found' };
  render(<Home start={77} />);
  expect(await screen.findByText('You can’t open this chat any more')).toBeInTheDocument();
});

test('a plugin’s question about a file waits for an answer before anything is sent, and never refuses (WHIT-1794)', async () => {
  serve(AREA);
  answers['GET /4'] = { data: { ...groupDetail, my_role: 'manager', can_write: true, why_not: null } };
  let id = 30;
  answers['POST /4/files'] = () => ({ status: 201, data: { id: ++id, kind: 'file', content_type: 'application/pdf', byte_size: 4, filename: 'test.pdf', ask: id === 33 ? null : { en: 'This is the test of Class 4B.', ar: 'هذا اختبار الصف 4ب.' } } });
  answers['POST /4/messages'] = { status: 201, data: line({ id: 90, body: 'Read this', mine: true }) };
  render(<Home start={4} />);

  await userEvent.type(await screen.findByRole('textbox', { name: 'Message' }), 'Read this');
  const pick = () => userEvent.upload(screen.getByTestId('private-file'), new File(['test'], 'test.pdf', { type: 'application/pdf' }));
  await pick();
  expect(await screen.findByTestId('private-file-question')).toHaveTextContent('test.pdfThis is the test of Class 4B.');
  expect(screen.getByRole('button', { name: 'Send' })).toBeDisabled();

  // Taken off: the words can go without it.
  await userEvent.click(within(screen.getByTestId('private-file-question')).getByRole('button', { name: 'Remove test.pdf' }));
  expect(screen.queryByTestId('private-file-question')).not.toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Send' })).toBeEnabled();

  await pick();
  await userEvent.click(await screen.findByRole('button', { name: 'Attach anyway' }));
  expect(screen.queryByTestId('private-file-question')).not.toBeInTheDocument();
  await pick();
  await waitFor(() => expect(screen.getAllByText('test.pdf')).toHaveLength(2));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Send' })).toBeEnabled());
  await userEvent.click(screen.getByRole('button', { name: 'Send' }));
  await waitFor(() => expect(asked(`POST ${AREA}/4/messages`)).toHaveLength(1));
  expect(JSON.parse(asked(`POST ${AREA}/4/messages`)[0][1].body).files).toEqual([32, 33]);
});

describe('a name with Arabic and Latin letters on an Arabic page (WHIT-1840)', () => {
  const NAME = 'هياكل البيانات CS 201 · الفصل الأول';
  const real = window.matchMedia;
  const narrow = (phone: boolean) => {
    window.matchMedia = ((q: string) => ({ matches: phone === q.includes('max-width'), media: q, addEventListener: () => undefined, removeEventListener: () => undefined })) as never;
  };
  const composer = () => <PrivateComposer api={privateChatApi(AREA)} chat={{ type: 'group', id: 4 }} title={NAME} files={false} quote={null} editing={null} onDone={() => undefined} onStop={() => undefined} />;
  beforeEach(() => {
    document.documentElement.dir = 'rtl';
  });
  afterEach(() => {
    document.documentElement.dir = '';
    window.matchMedia = real;
  });

  test('the hint keeps the name in one piece and follows the page until something is typed', async () => {
    narrow(false);
    render(composer());
    const box = screen.getByRole('textbox', { name: 'Message' });
    expect(box).toHaveAttribute('placeholder', `Message \u2068${NAME}\u2069`);
    // An empty field with dir="auto" is laid out left to right, hint and all.
    expect(box).not.toHaveAttribute('dir');
    await userEvent.type(box, 'Hello');
    expect(box).toHaveAttribute('dir', 'auto');
  });

  test('on a phone the hint is one word', () => {
    narrow(true);
    render(composer());
    expect(screen.getByRole('textbox', { name: 'Message' })).toHaveAttribute('placeholder', 'Message…');
  });

  test('it is kept together in an English sentence too, and a Latin name is left alone', () => {
    document.documentElement.dir = 'ltr';
    expect(nameInSentence(NAME)).toBe(`\u2068${NAME}\u2069`);
    expect(nameInSentence('Class 4B')).toBe('Class 4B');
  });
});
