/**
 * KPIs on the web (WHIT-1511, design section 48): numbers read as money,
 * percent or plain, a hidden number says so and keeps its verdict, adding one
 * asks for what is missing, showing a number to everyone asks first, and Home
 * offers the KPIs in one menu.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const push = jest.fn();
jest.mock('next/navigation', () => ({ useRouter: () => ({ push, replace: jest.fn() }), useSearchParams: () => new URLSearchParams(), usePathname: () => '/goals/kpis' }));
let permissions: string[] = ['goals:read'];
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }) }));
jest.mock('@/lib/navigation-context', () => ({ useNavigation: () => ({ refresh: jest.fn() }) }));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
jest.mock('@/components/lazy-heavy', () => ({ Chart: () => <div data-testid="chart" /> }));
const GET = jest.fn();
const POST = jest.fn();
const PATCH = jest.fn();
const PUT = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...a: unknown[]) => GET(...a),
    POST: (...a: unknown[]) => POST(...a),
    PATCH: (...a: unknown[]) => PATCH(...a),
    PUT: (...a: unknown[]) => PUT(...a),
  },
}));

import GoalsPage from '@/app/(protected)/goals/kpis/page';
import KpiPage from '@/app/(protected)/goals/kpis/[id]/page';
import { HomeApps } from '@/app/(protected)/dashboard/home-apps';
import type { Dashboard } from '@/app/(protected)/dashboard/use-dashboard';
import { kpiText } from '@/lib/goals/api';

const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });
const value = (over: Record<string, unknown> = {}) => ({ period_from: '2026-11-01', period_to: '2026-11-30', running: false, value: '48215.75', source: 'counted', by: null, at: '2026-12-01T00:00:00Z', other_currencies: [], ...over });
const kpi = (over: Record<string, unknown> = {}) => ({
  id: 1,
  name: 'Invoiced',
  names: { en: 'Invoiced' },
  description: '',
  source: 'counted',
  metric: { key: 'invoiced', label: { en: 'Invoiced' }, available: true },
  unit: 'money',
  currency: 'USD',
  direction: 'up',
  cadence: 'month',
  branch: null,
  owner: { profile_id: 11, name: 'Amro Saleh' },
  shown_to_all: false,
  archived: false,
  number_visible: true,
  count_failed: false,
  latest: value(),
  last_complete: value(),
  target: { by_date: '2026-12-31', value: '48000.00' },
  verdict: 'reached',
  trend: [value()],
  targets: [{ by_date: '2026-12-31', value: '48000.00' }],
  can: { edit: true, edit_targets: true, show_to_all: true, enter: false, count: true },
  ...over,
});

const hidden = kpi({ id: 2, name: 'Overdue', names: { en: 'Overdue' }, number_visible: false, latest: value({ value: null }), last_complete: value({ value: null }), target: { by_date: '2026-12-31', value: null }, targets: [], verdict: 'missed', trend: [] });
const choices = { currency: 'USD', people: [{ profile_id: 11, name: 'Amro Saleh' }], branches: [], calendars: [], metrics: [] };

function respond(rows: unknown[], create = true) {
  GET.mockImplementation(async (path: string, options?: { params?: { path?: { id?: number } } }) => {
    if (path === '/api/v1/kpis') return ok({ data: rows, can: { create } });
    if (path === '/api/v1/kpis/choices') return ok({ data: choices });
    if (path === '/api/v1/kpis/{id}/values') return ok({ data: [{ ...value(), id: 9, note: '', replaces_id: null, replaced_at: null }] });
    return ok({ data: (rows as Array<{ id: number }>).find((r) => r.id === options?.params?.path?.id) });
  });
}

async function openRecord(id: number) {
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <KpiPage params={Promise.resolve({ id: String(id) })} />
      </Suspense>
    );
  });
}

beforeEach(() => {
  [GET, POST, PATCH, PUT, push, addToast].forEach((m) => m.mockReset());
  permissions = ['goals:read'];
});

it('writes money, percent and plain numbers the way people read them', () => {
  expect(kpiText('73194.25', 'money', 'USD')).toBe('$73,194.25');
  expect(kpiText('312.000', 'money', 'JOD')).toContain('312.000');
  expect(kpiText('25.5', 'percent')).toBe('25.5%');
  expect(kpiText('-1240', 'number')).toBe('−1,240');
});

it('lists the numbers, and says a hidden one is hidden while keeping its result', async () => {
  respond([kpi(), hidden], false);
  render(<GoalsPage />);
  expect(within(await screen.findByTestId('kpi-row-1')).getByText('$48,215.75')).toBeInTheDocument();
  const row = within(screen.getByTestId('kpi-row-2'));
  expect(row.getAllByText('Number hidden').length).toBeGreaterThan(0);
  expect(row.getByTestId('kpi-verdict')).toHaveAttribute('data-verdict', 'missed');
  expect(screen.queryByTestId('kpi-add')).not.toBeInTheDocument();
});

it('has no page without goals:read', () => {
  permissions = [];
  respond([]);
  render(<GoalsPage />);
  expect(screen.queryByTestId('kpi-table')).not.toBeInTheDocument();
  expect(screen.queryByTestId('kpi-add')).not.toBeInTheDocument();
});

it('adds a typed KPI, asking for a name and for a date with the target', async () => {
  respond([]);
  POST.mockResolvedValue(ok({ data: kpi({ id: 7 }) }, 201));
  render(<GoalsPage />);
  fireEvent.click(await screen.findByTestId('kpi-add'));
  const dialog = within(await screen.findByTestId('kpi-new'));
  fireEvent.click(dialog.getByTestId('kpi-save'));
  expect(await dialog.findByText('Give it a name.')).toBeInTheDocument();
  fireEvent.change(dialog.getByRole('textbox', { name: /English/ }), { target: { value: 'Walk-ins' } });
  fireEvent.change(dialog.getByTestId('kpi-target'), { target: { value: '1,200' } });
  fireEvent.click(dialog.getByTestId('kpi-save'));
  expect(await dialog.findByText('A target needs a number and a date.')).toBeInTheDocument();
  expect(POST).not.toHaveBeenCalled();
  fireEvent.change(dialog.getByTestId('kpi-target'), { target: { value: '' } });
  fireEvent.click(dialog.getByTestId('kpi-save'));
  await waitFor(() => expect(POST).toHaveBeenCalledWith('/api/v1/kpis', { body: { name: { en: 'Walk-ins' }, source: 'typed', unit: 'number', direction: 'up', cadence: 'month', branch_id: null, targets: [] } }));
  await waitFor(() => expect(push).toHaveBeenCalledWith('/goals/kpis/7'));
});

it('asks before showing a number to everyone', async () => {
  respond([kpi()]);
  PATCH.mockResolvedValue(ok({ data: kpi({ shown_to_all: true }) }));
  await openRecord(1);
  await userEvent.click(await screen.findByTestId('kpi-more'));
  await userEvent.click(await screen.findByText('Show the number to everyone'));
  expect(PATCH).not.toHaveBeenCalled();
  await userEvent.click(await screen.findByRole('button', { name: 'Show the number' }));
  await waitFor(() => expect(PATCH).toHaveBeenCalledWith('/api/v1/kpis/{id}', { params: { path: { id: 1 } }, body: { shown_to_all: true } }));
});

it('does not ask for the numbers of a KPI the person may not see', async () => {
  respond([hidden]);
  await openRecord(2);
  expect(await screen.findByTestId('kpi-hidden')).toBeInTheDocument();
  expect(GET.mock.calls.some(([path]) => path === '/api/v1/kpis/{id}/values')).toBe(false);
  expect(screen.queryByTestId('kpi-history-list')).not.toBeInTheDocument();
});

it('offers hidden KPIs on Home in one menu and draws an added one', async () => {
  respond([kpi()]);
  const widget = (id: number, isHidden: boolean) => ({ key: `core:kpi_${id}`, plugin: 'core', kind: 'stat', title: id === 1 ? 'Invoiced' : 'Walk-ins', icon: 'chart', href: `/goals/kpis/${id}`, source: null, sizes: ['small', 'medium'], size: 'small', hidden: isHidden, position: null, blocks: [], kpiId: id });
  render(<HomeApps dashboard={{ setup: [], offers: [], widgets: [widget(1, false), widget(2, true)] } as unknown as Dashboard} onDashboardChange={jest.fn()} />);
  expect(await screen.findByText('$48,215.75')).toBeInTheDocument();
  expect(screen.queryByText('Walk-ins')).not.toBeInTheDocument();
  await userEvent.click(screen.getByTestId('home-add-kpi'));
  expect(await screen.findByRole('menuitem', { name: 'Walk-ins' })).toBeInTheDocument();
});

it('names a period by its calendar and a unit with the units in it (#2863)', async () => {
  const term = (over: Record<string, unknown> = {}) =>
    value({ period_from: '2026-01-10', period_to: '2026-06-15', value: '81.5', period_names: { en: '2025/26 Term 2', ar: 'الفصل الثاني 2025/26' }, ...over });
  respond([
    kpi({
      id: 5,
      name: 'Pass rate',
      names: { en: 'Pass rate' },
      unit: 'percent',
      currency: null,
      cadence: 'period',
      period_calendar: { id: 3, name: 'Terms', names: { en: 'Terms', ar: 'الفصول' } },
      ou: { id: 21, name: 'School' },
      latest: term({ period_from: '2026-09-01', period_to: '2026-12-20', running: true, period_names: { en: '2026/27 Term 1' } }),
      last_complete: term(),
      trend: [term()],
    }),
  ]);
  render(<GoalsPage />);
  const row = within(await screen.findByTestId('kpi-row-5'));
  expect(row.getByText('2025/26 Term 2')).toBeInTheDocument();
  expect(row.getByText(/Each period of Terms/)).toBeInTheDocument();
  expect(row.getByText('School and the units in it')).toBeInTheDocument();
  expect(row.getAllByText('81.5%').length).toBeGreaterThan(0);
});
