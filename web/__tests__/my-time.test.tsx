/**
 * My time on the web (WHIT-1466, design section 44 §6, PQ.10): the week's
 * time as codes by days with the totals, logging time with a typed duration,
 * the timer starting and stopping, a locked entry that can't change, and no
 * page without time:log.
 */

import React from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { dayKey, hoursMinutes, parseDuration, weekOf } from '@/lib/time/api';

jest.mock('next/navigation', () => ({
  useRouter: () => ({ push: jest.fn(), replace: jest.fn() }),
  useSearchParams: () => new URLSearchParams(),
}));

let permissions: string[] = ['time:log'];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }),
}));

const GET = jest.fn();
const POST = jest.fn();
const PATCH = jest.fn();
const DELETE = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...a: unknown[]) => GET(...a),
    POST: (...a: unknown[]) => POST(...a),
    PATCH: (...a: unknown[]) => PATCH(...a),
    DELETE: (...a: unknown[]) => DELETE(...a),
  },
}));

import MyTimePage from '@/app/(protected)/time/page';

const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });

const codes = [
  { id: 1, code: 'client', name: 'Client work', names: { en: 'Client work', ar: 'عمل للعملاء' }, kind: 'general', billable: true, position: 0, closed_at: null },
  { id: 2, code: 'internal', name: 'Internal', names: { en: 'Internal' }, kind: 'general', billable: false, position: 1, closed_at: null },
];

const days = weekOf(new Date(), 1);
const entry = (over: Record<string, unknown> = {}) => ({
  id: 5,
  profile_id: 11,
  person_name: 'Amro Saleh',
  work_date: days[0],
  minutes: 90,
  time_code_id: 1,
  code: 'client',
  code_name: 'Client work',
  code_names: { en: 'Client work' },
  billable: true,
  note: 'Menu screens for Example Bakery',
  source: 'manual',
  running_since: null,
  locked: false,
  agent_id: null,
  external_ref: null,
  created_at: '2026-12-02 09:00:00',
  ...over,
});

function respond(list: unknown[], running: unknown = null) {
  GET.mockImplementation(async (path: string) => {
    if (path === '/api/v1/time/codes') return ok({ data: codes });
    if (path === '/api/v1/time/entries') return ok({ data: list, total_minutes: 120, billable_minutes: 90 });
    if (path === '/api/v1/time/timer') return ok({ data: running });
    if (path === '/api/v1/calendar/settings') return ok({ data: { week_start: 'monday' } });
    return ok({ data: [] });
  });
}

beforeEach(() => {
  GET.mockReset();
  POST.mockReset();
  PATCH.mockReset();
  DELETE.mockReset();
  permissions = ['time:log'];
});

it('reads durations the way people type them', () => {
  expect(parseDuration('1:30')).toBe(90);
  expect(parseDuration('1.5')).toBe(90);
  expect(parseDuration('90m')).toBe(90);
  expect(parseDuration('abc')).toBeNull();
  expect(hoursMinutes(125)).toBe('2:05');
  expect(weekOf(new Date(2026, 11, 2), 6)[0]).toBe('2026-11-28');
});

it('shows the week as codes by days with the totals', async () => {
  respond([entry(), entry({ id: 6, minutes: 30, time_code_id: 2, code: 'internal', code_name: 'Internal', code_names: { en: 'Internal' }, billable: false, note: '' })]);
  render(<MyTimePage />);
  const grid = await screen.findByTestId('time-grid');
  await waitFor(() => expect(grid).toHaveTextContent('Client work'));
  expect(grid).toHaveTextContent('1:30');
  expect(grid).toHaveTextContent('2:00');
  expect(screen.getByTestId('time-week-total')).toHaveTextContent('Week: 2:00, billable 1:30');
  expect(screen.getAllByTestId('time-entry')).toHaveLength(2);
});

it('logs time with a typed duration on the chosen code', async () => {
  respond([]);
  POST.mockResolvedValue(ok({ data: entry() }, 201));
  render(<MyTimePage />);
  await waitFor(() => expect(screen.getByTestId('time-new')).not.toBeDisabled());
  fireEvent.click(screen.getByTestId('time-new'));
  fireEvent.change(await screen.findByTestId('time-duration'), { target: { value: '1:30' } });
  await act(async () => {
    fireEvent.click(screen.getByTestId('time-save'));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/time/entries', { body: expect.objectContaining({ minutes: 90, time_code_id: 1, billable: true }) });
});

it('refuses a duration it cannot read before asking the server', async () => {
  respond([]);
  render(<MyTimePage />);
  await waitFor(() => expect(screen.getByTestId('time-new')).not.toBeDisabled());
  fireEvent.click(screen.getByTestId('time-new'));
  fireEvent.change(await screen.findByTestId('time-duration'), { target: { value: 'soon' } });
  fireEvent.click(screen.getByTestId('time-save'));
  expect(await screen.findByText('Write how long, such as 1:30 for an hour and a half.')).toBeInTheDocument();
  expect(POST).not.toHaveBeenCalled();
});

it('starts and stops the timer', async () => {
  respond([]);
  POST.mockResolvedValue(ok({ data: { entry: entry({ running_since: '2026-12-02 09:00:00', minutes: 0 }), stopped: null } }, 201));
  render(<MyTimePage />);
  await waitFor(() => expect(screen.getByTestId('time-start')).not.toBeDisabled());
  await act(async () => {
    fireEvent.click(screen.getByTestId('time-start'));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/time/timer/start', { body: { time_code_id: 1, note: '', work_date: dayKey(new Date()) } });

  respond([], entry({ running_since: '2026-12-02 09:00:00', minutes: 0 }));
  render(<MyTimePage />);
  const stop = await screen.findByTestId('time-stop');
  POST.mockResolvedValue(ok({ data: entry() }));
  await act(async () => {
    fireEvent.click(stop);
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/time/timer/stop');
});

it('opens a locked entry without a way to change it', async () => {
  respond([entry({ locked: true })]);
  render(<MyTimePage />);
  fireEvent.click(await screen.findByTestId('time-entry'));
  expect(await screen.findByText('This time fed an approved hourly rate, so it can’t change.')).toBeInTheDocument();
  expect(screen.queryByTestId('time-save')).not.toBeInTheDocument();
  expect(screen.queryByTestId('time-delete')).not.toBeInTheDocument();
});

it('shows no access without time:log', () => {
  permissions = [];
  respond([]);
  render(<MyTimePage />);
  expect(screen.queryByTestId('time-grid')).not.toBeInTheDocument();
});
