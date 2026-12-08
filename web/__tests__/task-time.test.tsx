/**
 * Logging time from a Taskaat task (WHIT-1478, design section 44 §6): the
 * task's own code is used when one is linked, otherwise the person chooses;
 * the note starts with the task's name; the timer starts with it too; people
 * who can't log time see nothing.
 */

import React from 'react';
import { act, fireEvent, render, screen } from '@testing-library/react';

const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));

let permissions: string[] = ['time:log'];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }),
}));

const GET = jest.fn();
const POST = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { GET: (...a: unknown[]) => GET(...a), POST: (...a: unknown[]) => POST(...a) } }));

import { TaskTime } from '@/components/time/task-time';
import { dayKey } from '@/lib/time/api';

const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });
const code = (id: number, name: string, ref: string | null = null, billable = false) => ({
  id,
  code: name.toLowerCase(),
  name,
  names: { en: name },
  kind: 'general',
  billable,
  position: id,
  closed_at: null,
  taskaat_task_ref: ref,
});
const task = { id: 'f16f', short_id: 'BAK-12', title: 'Menu screens' };

beforeEach(() => {
  GET.mockReset();
  POST.mockReset();
  addToast.mockReset();
  permissions = ['time:log'];
});

it('logs on the code linked to the task, with its name in the note', async () => {
  GET.mockResolvedValue(ok({ data: [code(1, 'Internal'), code(7, 'Online ordering', 'f16f', true)] }));
  POST.mockResolvedValue(ok({ data: {} }, 201));
  render(<TaskTime task={task} />);
  fireEvent.click(await screen.findByTestId('task-time-log'));
  expect(screen.queryByTestId('task-time-code')).not.toBeInTheDocument();
  fireEvent.change(await screen.findByTestId('time-duration'), { target: { value: '1:30' } });
  await act(async () => {
    fireEvent.click(screen.getByTestId('time-save'));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/time/entries', {
    body: { work_date: dayKey(new Date()), minutes: 90, time_code_id: 7, billable: true, note: 'BAK-12 Menu screens' },
  });
  expect(addToast).toHaveBeenCalledWith('Time logged.', 'success');
});

it('lets the person choose when no code is linked, and starts the timer on it', async () => {
  GET.mockResolvedValue(ok({ data: [code(1, 'Client work'), code(2, 'Internal')] }));
  POST.mockResolvedValue(ok({ data: { entry: {}, stopped: null } }, 201));
  render(<TaskTime task={task} />);
  expect(await screen.findByTestId('task-time-code')).toHaveTextContent('Client work');
  await act(async () => {
    fireEvent.click(screen.getByTestId('task-time-start'));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/time/timer/start', { body: { time_code_id: 1, note: 'BAK-12 Menu screens', work_date: dayKey(new Date()) } });
});

it('shows nothing to someone who does not log time', () => {
  permissions = ['tasks:read'];
  const { container } = render(<TaskTime task={task} />);
  expect(container).toBeEmptyDOMElement();
  expect(GET).not.toHaveBeenCalled();
});
