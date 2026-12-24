/**
 * Opinions on a submission (WHIT-1712): who asks the server at all, what the
 * holder of the step can do with an answer, and that a reviewer sends one.
 */

import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const mockApiClient = jest.fn();
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));

import { MyOpinions, RouteOpinionsPanel, useRouteOpinions, type MyOpinion } from '@/components/documents/route-opinions';

const COORDINATOR = 11;

function opinion(overrides: Record<string, unknown> = {}) {
  return {
    id: 5,
    reviewer: { profile_id: 13, name: 'Dana Reviewer' },
    requested_by: { profile_id: COORDINATOR, name: 'Sam Coordinator' },
    requested_at: '2026-12-01T08:00:00+00:00',
    message: null,
    due_at: '2026-12-08T08:00:00+00:00',
    late: false,
    status: 'answered',
    answered_at: '2026-12-02T08:00:00+00:00',
    subject_version: 1,
    used: false,
    can_cancel: false,
    can_decide: true,
    decision: null,
    text: null,
    history: [{ kind: 'original', text: 'Say how long you keep the data.', by: { profile_id: 13, name: 'Dana Reviewer' }, at: '2026-12-02T08:00:00+00:00' }],
    ...overrides,
  };
}

const page = (overrides: Record<string, unknown> = {}) => ({
  can_ask: true,
  default_days: 7,
  reviewers: [
    { profile_id: 13, name: 'Dana Reviewer' },
    { profile_id: 14, name: 'Lee Reviewer' },
  ],
  opinions: [],
  undecided: 0,
  note: '',
  ...overrides,
});

const route = (opinionRoleId: number | null) =>
  ({
    id: 70,
    steps: [{ id: 1, position: 1, opinion_role_id: opinionRoleId }],
    recipients: [{ id: 1, step_id: 1, profile_id: COORDINATOR }],
  }) as unknown as Parameters<typeof useRouteOpinions>[0];

function Panel({ viewer = COORDINATOR, roleId = 102 }: { viewer?: number; roleId?: number | null }) {
  const state = useRouteOpinions(route(roleId), viewer, 1);
  return <RouteOpinionsPanel routeId={70} state={state} />;
}

function answer(status: number, body: unknown) {
  return Promise.resolve({ ok: status < 300, status, json: () => Promise.resolve(body) });
}

let current: Record<string, unknown>;
const posts = () => mockApiClient.mock.calls.filter(([, init]) => init?.method === 'POST');
const sent = (index = 0) => JSON.parse(posts()[index][1].body as string) as Record<string, unknown>;

beforeEach(() => {
  addToast.mockReset();
  mockApiClient.mockReset();
  current = page();
  mockApiClient.mockImplementation(() => answer(200, { data: current }));
});

describe('the person holding the step', () => {
  it('asks the people they pick, with the days and the question', async () => {
    const user = userEvent.setup();
    render(<Panel />);
    await user.click(await screen.findByRole('button', { name: 'Ask for an opinion' }));
    const dialog = screen.getByRole('dialog');
    const send = within(dialog).getByRole('button', { name: 'Ask' });
    expect(send).toBeDisabled();

    await user.click(within(dialog).getByRole('checkbox', { name: 'Lee Reviewer' }));
    const days = within(dialog).getByLabelText('Days to answer');
    expect(days).toHaveValue(7);
    await user.clear(days);
    await user.type(days, '91');
    expect(send).toBeDisabled();
    await user.clear(days);
    await user.type(days, '3');
    await user.type(within(dialog).getByLabelText(/What to look at/), 'Is the consent form clear?');
    await user.click(send);

    await waitFor(() => expect(posts()).toHaveLength(1));
    expect(posts()[0][0]).toBe('/api/v1/routes/70/opinions');
    expect(sent()).toEqual({ reviewers: [14], days: 3, message: 'Is the consent form clear?' });
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  });

  it('keeps, edits and removes an answer', async () => {
    current = page({ opinions: [opinion()] });
    const user = userEvent.setup();
    render(<Panel />);

    await user.click(await screen.findByRole('button', { name: 'Keep' }));
    await waitFor(() => expect(posts()).toHaveLength(1));
    expect(posts()[0][0]).toBe('/api/v1/route-opinions/5/note');
    expect(sent()).toEqual({ decision: 'kept', text: null });

    await user.click(await screen.findByRole('button', { name: 'Edit' }));
    const box = screen.getByLabelText('Your wording for the note to the applicant');
    expect(box).toHaveValue('Say how long you keep the data.');
    await user.clear(box);
    await user.type(box, 'State the retention period.');
    await user.click(screen.getByRole('button', { name: 'Save my wording' }));
    await waitFor(() => expect(posts()).toHaveLength(2));
    expect(sent(1)).toEqual({ decision: 'edited', text: 'State the retention period.' });

    await user.click(await screen.findByRole('button', { name: 'Remove' }));
    await waitFor(() => expect(posts()).toHaveLength(3));
    expect(sent(2)).toEqual({ decision: 'removed', text: null });
  });

  it('only reads what they can no longer change', async () => {
    current = page({ can_ask: false, opinions: [opinion({ can_decide: false, decision: 'kept', text: 'Say how long you keep the data.', used: true })] });
    render(<Panel />);

    expect(await screen.findByText('From an earlier round')).toBeInTheDocument();
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
  });

  it('says why a change was refused, in the server’s words', async () => {
    current = page({ opinions: [opinion()] });
    mockApiClient.mockImplementation((url: string, init?: { method?: string }) =>
      init?.method === 'POST' ? answer(409, { error: 'This has already been passed on.' }) : answer(200, { data: current })
    );
    const user = userEvent.setup();
    render(<Panel />);
    await user.click(await screen.findByRole('button', { name: 'Keep' }));

    await waitFor(() => expect(addToast).toHaveBeenCalledWith('This has already been passed on.', 'error'));
  });
});

describe('everybody else', () => {
  it.each([
    ['somebody without an item at the step', 15, 102],
    ['a step that asks nobody', COORDINATOR, null],
  ])('asks the server nothing for %s', async (_who, viewer, roleId) => {
    const { container } = render(<Panel viewer={viewer} roleId={roleId} />);
    await Promise.resolve();

    expect(mockApiClient).not.toHaveBeenCalled();
    expect(container).toBeEmptyDOMElement();
  });
});

// WHIT-1856
describe('when nobody can be asked', () => {
  const nobody = (reason: string, more = {}) => ({ reason, role: 'Reviewer', invited: 0, invited_people: [], ...more });
  it.each([
    [nobody('no_holder'), /no one has the role “Reviewer” yet/],
    [nobody('left_out'), /Only you, the person who applied/],
    [nobody('all_asked'), /Everybody who can be asked has been asked/],
    [nobody('invited', { invited: 2 }), /haven’t accepted: 2\./],
    [nobody('invited', { invited: 1, invited_people: ['dana@example.test'] }), /Invited: dana@example\.test\./],
  ])('says why: %j', async (why, words) => {
    current = page({ reviewers: [], nobody: why });
    render(<Panel />);
    expect(await screen.findByText(words)).toBeInTheDocument();
  });
});

describe('the person who was asked', () => {
  const mine = (overrides: Partial<MyOpinion> = {}): MyOpinion =>
    ({
      id: 5,
      route_id: 70,
      status: 'waiting',
      requested_by: 'Sam Coordinator',
      requested_at: '2026-12-01T08:00:00+00:00',
      message: 'Is the consent form clear?',
      due_at: '2026-12-08T08:00:00+00:00',
      late: false,
      answered_at: null,
      text: null,
      ...overrides,
    }) as MyOpinion;

  it('reads the question and sends one opinion', async () => {
    const user = userEvent.setup();
    const onSent = jest.fn();
    render(<MyOpinions opinions={[mine()]} onSent={onSent} />);
    expect(screen.getByText('Is the consent form clear?')).toBeInTheDocument();
    const send = screen.getByRole('button', { name: 'Send your opinion' });
    expect(send).toBeDisabled();

    await user.type(screen.getByLabelText('Your opinion'), 'It is clear.');
    await user.click(send);

    await waitFor(() => expect(onSent).toHaveBeenCalled());
    expect(posts()[0][0]).toBe('/api/v1/route-opinions/5/answer');
    expect(sent()).toEqual({ text: 'It is clear.' });
  });

  it('shows what was sent, with nothing left to change', () => {
    render(<MyOpinions opinions={[mine({ status: 'answered', answered_at: '2026-12-02T08:00:00+00:00', text: 'It is clear.' })]} onSent={jest.fn()} />);

    expect(screen.getByText('It is clear.')).toBeInTheDocument();
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
  });
});
