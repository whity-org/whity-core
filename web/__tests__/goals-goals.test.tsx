/**
 * Goals on the web (WHIT-1512, design section 48 §3, §10): a verdict reads in
 * words, a hidden percentage says so and keeps its verdict, a typed one says
 * who typed it, a check-in asks for its sentence, the person's view sits
 * beside the counted verdict, and Home shows the person's own goals.
 */

import React, { Suspense } from 'react';
import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const push = jest.fn();
jest.mock('next/navigation', () => ({ useRouter: () => ({ push, replace: jest.fn() }), useSearchParams: () => new URLSearchParams(), usePathname: () => '/goals' }));
let permissions: string[] = ['goals:read'];
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }) }));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
jest.mock('@/components/lazy-heavy', () => ({ Chart: () => <div data-testid="chart" /> }));
const GET = jest.fn();
const POST = jest.fn();
const PATCH = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...a: unknown[]) => GET(...a),
    POST: (...a: unknown[]) => POST(...a),
    PATCH: (...a: unknown[]) => PATCH(...a),
  },
}));

import GoalsOverviewPage from '@/app/(protected)/goals/page';
import GoalPage from '@/app/(protected)/goals/[id]/page';
import { MyGoals } from '@/app/(protected)/dashboard/my-goals';
import { percentText } from '@/lib/goals/api';

const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });
const goal = (over: Record<string, unknown> = {}) => ({
  id: 1,
  title: 'Supply ten new cafes by the end of December',
  reason: '',
  level: 'workspace',
  branch: null,
  person: null,
  owner: { profile_id: 13, name: 'Ahmad Khalil' },
  parent: null,
  period_from: '2026-12-01',
  period_to: '2026-12-31',
  progress_from: 'hand',
  check_in_every: 'week',
  kpi: null,
  progress: 2000,
  progress_visible: true,
  typed: { by: { profile_id: 13, name: 'Ahmad Khalil' }, at: '2026-12-16T09:00:00Z' },
  time_gone: 5161,
  verdict: 'behind',
  state: 'open',
  result: null,
  lesson: '',
  closed: null,
  last_check_in_at: '2026-12-16T09:00:00Z',
  goals_below: 0,
  can: { edit: false, check_in: true, close: false, edit_target: false },
  ...over,
});
const record = (over: Record<string, unknown> = {}) => ({
  ...goal(over),
  children: [],
  snapshots: [],
  updates: [
    { id: 5, kind: 'check_in', by: { profile_id: 13, name: 'Ahmad Khalil' }, at: '2026-12-16T09:00:00Z', view: 'on_track', body: 'Four new cafes said yes.', progress: 2000, counted_verdict: 'behind', field: null, old_value: null, new_value: null },
  ],
});
const hidden = goal({
  id: 2,
  title: 'Grow the wholesale side',
  progress_from: 'kpi',
  progress: null,
  progress_visible: false,
  typed: null,
  verdict: 'on_track',
  kpi: { id: 4, name: 'Cafes supplied', names: { en: 'Cafes supplied' }, unit: 'number', currency: null, number_visible: false, start: null, target: null, latest: null },
});

function respond(goals: unknown[], one?: unknown) {
  GET.mockImplementation(async (path: string) => {
    if (path === '/api/v1/goals') return ok({ data: goals, can: { create: false }, today: '2026-12-16' });
    if (path === '/api/v1/kpis') return ok({ data: [], can: { create: false } });
    if (path === '/api/v1/goals/{id}') return ok({ data: one });
    return ok({ data: [] });
  });
}

async function openGoal(id: number) {
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <GoalPage params={Promise.resolve({ id: String(id) })} />
      </Suspense>
    );
  });
}

beforeEach(() => {
  [GET, POST, PATCH, push, addToast].forEach((m) => m.mockReset());
  permissions = ['goals:read'];
});

it('writes progress as people read it', () => {
  expect(percentText(2000)).toBe('20%');
  expect(percentText(4250)).toBe('42.5%');
  expect(percentText(4205)).toBe('42.05%');
  expect(percentText(10000)).toBe('100%');
});

it('lists goals by what needs a look, and says a hidden percentage is hidden while keeping its verdict', async () => {
  respond([hidden, goal()]);
  render(<GoalsOverviewPage />);
  const behind = within(await screen.findByTestId('goal-row-1'));
  expect(behind.getAllByText('20%').length).toBeGreaterThan(0);
  expect(behind.getByTestId('goal-verdict')).toHaveTextContent('Behind');
  const secret = within(screen.getByTestId('goal-row-2'));
  expect(secret.getAllByText('Progress hidden').length).toBeGreaterThan(0);
  expect(secret.getByTestId('goal-verdict')).toHaveAttribute('data-verdict', 'on_track');
  const rows = screen.getAllByTestId(/^goal-row-/);
  expect(rows[0]).toHaveAttribute('data-testid', 'goal-row-1');
  expect(screen.queryByTestId('goal-add')).not.toBeInTheDocument();
});

it('has no page without goals:read', () => {
  permissions = [];
  respond([goal()]);
  render(<GoalsOverviewPage />);
  expect(screen.queryByTestId('goals-overview')).not.toBeInTheDocument();
});

it('says who typed the progress and shows their view beside the counted verdict', async () => {
  respond([], record());
  await openGoal(1);
  expect(await screen.findByTestId('goal-typed')).toHaveTextContent('Typed by Ahmad Khalil');
  const checkIn = within(screen.getByTestId('goal-check-in-row'));
  expect(checkIn.getByText('Their view: On track')).toBeInTheDocument();
  expect(checkIn.getByText('Counted: Behind')).toBeInTheDocument();
  expect(screen.queryByTestId('goal-edit-open')).not.toBeInTheDocument();
});

it('asks a check-in for its sentence before sending it', async () => {
  respond([], record());
  POST.mockResolvedValue(ok({ data: record() }, 201));
  await openGoal(1);
  await userEvent.click(await screen.findByTestId('goal-check-in-open'));
  await userEvent.click(screen.getByTestId('goal-check-in-save'));
  expect(POST).not.toHaveBeenCalled();
  expect(screen.getByText('Write a sentence or two: what moved, and what is in the way.')).toBeInTheDocument();

  await userEvent.type(screen.getByTestId('goal-check-in-body'), 'Two more cafes signed.');
  await userEvent.type(screen.getByTestId('goal-check-in-progress'), '35');
  await userEvent.click(screen.getByTestId('goal-check-in-save'));
  expect(POST).toHaveBeenCalledWith('/api/v1/goals/{id}/check-ins', { params: { path: { id: 1 } }, body: { view: 'on_track', body: 'Two more cafes signed.', progress: '35' } });
  expect(addToast).toHaveBeenCalledWith('Check-in saved.', 'success');
});

it('says a hidden goal is hidden and shows no amount', async () => {
  respond([], { ...record(), ...hidden, updates: [] });
  await openGoal(2);
  expect(await screen.findByTestId('goal-hidden')).toBeInTheDocument();
  expect(screen.getAllByText('Number hidden').length).toBe(3);
});

it('puts the person’s own goals on Home and leaves the card out when there are none', async () => {
  respond([goal({ last_check_in_at: '2026-12-01T09:00:00Z' })]);
  await act(async () => {
    render(<MyGoals />);
  });
  const card = within(await screen.findByTestId('home-my-goals'));
  expect(card.getByText('Time for a check-in')).toBeInTheDocument();
  expect(GET).toHaveBeenCalledWith('/api/v1/goals', { params: { query: { mine: 'true' } } });
});

it('leaves Home alone when the person has no goals', async () => {
  respond([]);
  const { container } = render(<MyGoals />);
  await act(async () => {});
  expect(container).toBeEmptyDOMElement();
});
