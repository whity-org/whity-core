/** WHIT-2133: everything that waits for an approval, a reminder, and handing over. */

import React from 'react';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () =>
  jest.requireActual('./helpers/client-via-mock').clientVia(() => (url: string, options?: RequestInit) => mockApiClient(url, options))
);
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 7 } }) }));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => true, loading: false }) }));
let mockQuery = '';
jest.mock('next/navigation', () => ({
  useSearchParams: () => new URLSearchParams(mockQuery),
  usePathname: () => '/admin/waiting-approvals',
  useRouter: () => ({ push: jest.fn() }),
}));

import { WaitingApprovals } from '@/components/documents/waiting-approvals';

const json = (status: number, body: unknown) => Promise.resolve({ ok: status < 300, status, json: () => Promise.resolve(body) });

const person = (item: number, name: string, over = {}) => ({
  item_id: item, profile_id: item + 100, name, since: '2026-12-01 08:00:00', late_by: 0, can_answer: true, can_remind: true, can_hand_over: true, ...over,
});
const row = (over = {}) => ({
  route_id: 5, step_id: 4, subject_type: 'form_submission', subject_id: 12, title: 'Leave request', stage: 'Head', since: '2026-12-01 08:00:00',
  late_by: 0, stuck: false, sent_back: false, can_move: false, can_end: false, people: [person(1, 'Awss Haddad')], people_total: 1, ...over,
});

let rows: unknown[];
let remind: () => Promise<unknown>;

function show() {
  render(<WaitingApprovals />);
}

const asked = () => mockApiClient.mock.calls.map(([url]) => String(url)).filter((url) => url.startsWith('/api/v1/routes/waiting'));

function phone(is: boolean) {
  window.matchMedia = ((query: string) => ({ matches: is && query.includes('max-width'), media: query, addEventListener: jest.fn(), removeEventListener: jest.fn() })) as unknown as typeof window.matchMedia;
}

describe('Waiting for approval', () => {
  const real = window.matchMedia;
  afterAll(() => {
    window.matchMedia = real;
  });
  beforeEach(() => {
    mockQuery = '';
    phone(false);
    addToast.mockReset();
    rows = [row()];
    remind = () => json(200, { data: { item_id: 1, name: 'Awss Haddad', stands_in: false } });
    mockApiClient.mockReset();
    mockApiClient.mockImplementation((url: string, options?: RequestInit) => {
      if (url.includes('/remind')) return remind();
      if (url.includes('/move-to')) return options?.method === 'POST' ? json(200, { data: { step_id: 4, profile_id: 9 } }) : json(200, { data: { step_id: 4, people: [{ id: 9, name: 'Ahmad Khalil' }, { id: 7, name: 'Amro Saleh' }], more: false } });
      return json(200, { data: rows, pagination: { page: 1, per_page: 50, total: rows.length }, late: 1, stuck: 0, too_many: false, holders: [{ id: 101, name: 'Awss Haddad' }] });
    });
  });

  it('says what waits, with whom, and what is late', async () => {
    rows = [
      row({ route_id: 1, stuck: true, can_move: true, people: [person(3, 'Emad Nasser', { can_answer: false, can_remind: false, can_hand_over: false })] }),
      row({ route_id: 2, late_by: 3 }),
      row({ route_id: 3, late_by: 1, title: null, subject_id: null }),
    ];
    show();
    const [stuck, late, hidden] = await screen.findAllByTestId('waiting-row');
    expect(within(stuck).getByText('Nobody can answer')).toBeInTheDocument();
    expect(within(stuck).getByRole('button', { name: 'Move "Leave request" to somebody' })).toBeInTheDocument();
    expect(within(stuck).queryByRole('button', { name: /Remind/ })).not.toBeInTheDocument();
    expect(within(late).getByText('Late by 3 days')).toBeInTheDocument();
    expect(within(late).getByRole('link', { name: 'Leave request' })).toHaveAttribute('href', '/admin/routes/form_submission/12');
    expect(late).toHaveTextContent('With Awss Haddad at "Head"');
    expect(within(hidden).getByText('A form')).toBeInTheDocument();
    expect(within(hidden).getByText('Late by 1 day')).toBeInTheDocument();
    expect(within(hidden).queryByRole('link')).not.toBeInTheDocument();
  });

  it('reminds the person, and says so when they were reminded already', async () => {
    show();
    fireEvent.click(await screen.findByRole('button', { name: 'Remind Awss Haddad of "Leave request"' }));
    await waitFor(() => expect(addToast).toHaveBeenCalledWith('Awss Haddad was reminded.', 'success'));
    const [url, options] = mockApiClient.mock.calls.find(([one]) => String(one).includes('/remind')) as [string, RequestInit];
    expect(url).toBe('/api/v1/routes/5/remind');
    expect(JSON.parse(String(options.body))).toEqual({ item_id: 1 });

    remind = () => json(409, { error: 'They were reminded of this in the last day.', details: { code: 'reminded' } });
    await waitFor(() => expect(screen.getByRole('button', { name: /^Remind Awss/ })).toBeEnabled());
    fireEvent.click(screen.getByRole('button', { name: /^Remind Awss/ }));
    await waitFor(() => expect(addToast).toHaveBeenCalledWith('Awss Haddad was already reminded in the last day.', 'info'));
  });

  it('hands over one person’s item with a reason, and reads the list again', async () => {
    show();
    fireEvent.click(await screen.findByRole('button', { name: 'Hand over "Leave request" from Awss Haddad' }));
    expect(screen.getByText('Hand over from Awss Haddad')).toBeInTheDocument();
    fireEvent.click(await screen.findByLabelText('Amro Saleh'));
    expect(screen.getByText(/You are taking it yourself/)).toBeInTheDocument();
    fireEvent.click(screen.getByLabelText('Ahmad Khalil'));
    expect(screen.queryByText(/You are taking it yourself/)).not.toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Why'), { target: { value: 'On leave' } });
    const before = asked().length;
    fireEvent.click(screen.getByRole('button', { name: 'Move it' }));
    await waitFor(() => expect(asked().length).toBeGreaterThan(before));
    const moves = mockApiClient.mock.calls.filter(([one]) => String(one).includes('/move-to'));
    expect(String(moves[0][0])).toContain('item_id=1');
    expect(JSON.parse(String((moves.at(-1) as [string, RequestInit])[1].body))).toEqual({ step_id: 4, profile_id: 9, reason: 'On leave', item_id: 1 });
  });

  it('lists the people when a step waits for several', async () => {
    rows = [row({ people: [person(1, 'Awss Haddad', { late_by: 2 }), person(2, 'Ibrahim Mansour', { can_remind: false })], people_total: 22 })];
    show();
    expect(await screen.findByTestId('waiting-row')).toHaveTextContent('With Awss Haddad and 21 more');
    fireEvent.click(screen.getByRole('button', { name: 'Remind or hand over: Leave request' }));
    const dialog = screen.getByRole('dialog');
    expect(within(dialog).getByText('Late by 2 days')).toBeInTheDocument();
    expect(within(dialog).getByText('And 20 more.')).toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: /^Remind Ibrahim/ })).not.toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Hand over "Leave request" from Ibrahim Mansour' }));
    expect(screen.getByText('Hand over from Ibrahim Mansour')).toBeInTheDocument();
  });

  it('says who stands in for somebody who is away', async () => {
    rows = [
      row({ people: [person(1, 'Awss Haddad', { stand_in: 'Emad Nasser' })] }),
      row({ route_id: 6, stage: null, people: [person(2, 'Awss Haddad', { stand_in: 'Emad Nasser' })] }),
      row({ route_id: 7, people: [person(3, 'Awss Haddad', { stand_in: null })] }),
    ];
    show();
    const [at, alone, there] = await screen.findAllByTestId('waiting-row');
    expect(at).toHaveTextContent('With Awss Haddad (Emad Nasser stands in) at "Head"');
    expect(alone).toHaveTextContent('With Awss Haddad, Emad Nasser stands in');
    expect(there).not.toHaveTextContent('stands in');
  });

  it('says what to do when nobody here may take it', async () => {
    rows = [row({ stuck: true, sent_back: true, can_move: true, can_end: true, people: [person(3, 'Emad Nasser', { can_answer: false, can_remind: false, can_hand_over: false })] })];
    const others = mockApiClient.getMockImplementation() as (url: string, options?: RequestInit) => Promise<unknown>;
    mockApiClient.mockImplementation((url: string, options?: RequestInit) => (url.includes('/move-to') ? json(200, { data: { step_id: 4, people: [], more: false } }) : others(url, options)));
    show();
    fireEvent.click(await screen.findByRole('button', { name: 'Move "Leave request" to somebody' }));
    const dialog = screen.getByRole('dialog');
    expect(await within(dialog).findByText(/Nobody here may take it/)).toBeInTheDocument();
    expect(within(dialog).getByRole('link', { name: 'Invite somebody' })).toHaveAttribute('href', '/admin/users');
    expect(within(dialog).queryByLabelText('Why')).not.toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: 'Move it' })).not.toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: 'End it' }));
    expect(await screen.findByText('End this?')).toBeInTheDocument();
  });

  it('has one button a row on a phone', async () => {
    phone(true);
    show();
    const one = await screen.findByTestId('waiting-row');
    await waitFor(() => expect(within(one).getAllByRole('button')).toHaveLength(1));
    fireEvent.click(within(one).getByRole('button'));
    expect(within(screen.getByRole('dialog')).getByRole('button', { name: /^Remind Awss/ })).toBeInTheDocument();
  });

  it('opens on what is late from the notice, and searches', async () => {
    mockQuery = 'show=late';
    rows = [];
    show();
    expect(await screen.findByText('Nothing matches')).toBeInTheDocument();
    expect(asked()[0]).toContain('late=true');
    fireEvent.click(screen.getByRole('button', { name: 'Show everything' }));
    expect(await screen.findByText('Nothing is waiting for approval.')).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Search by name or title'), { target: { value: 'leave' } });
    await waitFor(() => expect(asked().at(-1)).toContain('q=leave'));
  });

  it('says it plainly to somebody who may not see it', async () => {
    mockApiClient.mockImplementation(() => json(403, { error: 'No' }));
    show();
    expect(await screen.findByText('You can’t see what waits for everybody')).toBeInTheDocument();
    expect(screen.queryByLabelText('Search by name or title')).not.toBeInTheDocument();
  });
});
