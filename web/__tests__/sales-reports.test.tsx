/**
 * Sales › Reports and the dashboard card (WHIT-1460, design section 42 §9):
 * the report shows its figures with a trend and a table, amounts one line
 * per currency; another report and a period ask the server again; Forecast
 * takes no period; someone with deals:reports can pick a person and nobody
 * else can; the spreadsheet link carries the reader's language; the card
 * shows open value per currency and the deals going quiet.
 */

import React from 'react';
import { act, fireEvent, render, screen, within } from '@testing-library/react';

jest.mock('next/navigation', () => ({
  useRouter: () => ({ push: jest.fn(), replace: jest.fn() }),
  useSearchParams: () => new URLSearchParams(),
}));

let permissions: string[] = ['deals:read', 'leads:read'];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }),
}));

// The workspace's select is a Radix popover; a plain select stands in, as in the other page tests.
jest.mock('@/components/field-select', () => ({
  FieldSelect: ({ id, value, options, onChange }: { id: string; value: string; options: { value: string; label: string }[]; onChange: (v: string) => void }) => (
    <select id={id} value={value} onChange={(e) => onChange(e.target.value)}>
      {options.map((o) => (
        <option key={o.value} value={o.value}>
          {o.label}
        </option>
      ))}
    </select>
  ),
}));

const GET = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { GET: (...a: unknown[]) => GET(...a) } }));

import SalesReportsPage from '@/app/(protected)/sales/reports/page';
import { SalesPipelineCard } from '@/components/crm/sales-pipeline-card';

const ok = (data: unknown) => ({ data, error: undefined, response: new Response(null, { status: 200 }) });

const byStage = {
  key: 'by_stage',
  from: '2026-11-30 21:00:00',
  to: '2026-12-31 21:00:00',
  previous_from: '2026-10-31 21:00:00',
  own: false,
  totals: { count: 3, money: [{ currency: 'JOD', count: 1, value_minor: 120500, weighted_minor: 12050 }, { currency: 'USD', count: 2, value_minor: 480000, weighted_minor: 120000 }] },
  previous: null,
  rows: [
    { key: '1', label: { en: 'New', ar: 'جديدة' }, count: 1, probability: 10, money: [{ currency: 'JOD', count: 1, value_minor: 120500, weighted_minor: 12050 }] },
    { key: '2', label: { en: 'Qualified', ar: 'مؤهلة' }, count: 2, probability: 25, money: [{ currency: 'USD', count: 2, value_minor: 480000, weighted_minor: 120000 }] },
  ],
};
const winRate = {
  key: 'win_rate',
  by: 'owner',
  from: '2026-11-30 21:00:00',
  to: '2026-12-31 21:00:00',
  previous_from: '2026-10-31 21:00:00',
  own: false,
  totals: { won: 2, lost: 1, rate: 0.6667, money: [] },
  previous: { won: 1, lost: 1, rate: 0.5, money: [] },
  rows: [{ key: '11', label: 'Amro Saleh', won: 2, lost: 1, rate: 0.6667, money: [{ currency: 'USD', won_minor: 6000, lost_minor: 3000, rate: 0.6667 }] }],
};

function respond() {
  GET.mockImplementation(async (path: string, init?: { params?: { path?: { key?: string } } }) => {
    if (path === '/api/v1/crm/reports/{key}') return ok({ data: init?.params?.path?.key === 'win_rate' ? winRate : { ...byStage, key: init?.params?.path?.key ?? 'by_stage' } });
    if (path === '/api/v1/crm/pipelines') return ok({ data: [{ id: 9, name: 'Sales', names: { en: 'Sales' }, is_default: true, stages: [] }] });
    if (path === '/api/v1/crm/people') return ok({ data: [{ id: 11, display_name: 'Amro Saleh' }, { id: 13, display_name: 'Ahmad Khalil' }] });
    if (path === '/api/v1/crm/dashboard-card')
      return ok({
        data: {
          open: [{ currency: 'USD', count: 2, value_minor: 480000, weighted_minor: 120000 }],
          won: [{ currency: 'USD', count: 1, value_minor: 65000, weighted_minor: 0 }],
          won_previous: [],
          going_quiet: 3,
          no_next_step: 2,
          owner_profile_id: null,
          own: false,
        },
      });
    return ok({ data: [] });
  });
}

beforeEach(() => {
  GET.mockReset();
  permissions = ['deals:read', 'leads:read'];
});

it('shows the pipeline by stage with each currency on its own line', async () => {
  respond();
  render(<SalesReportsPage />);

  expect(await screen.findByTestId('reports-table')).toBeInTheDocument();
  expect(screen.getByTestId('report-tile-count')).toHaveTextContent('3');
  expect(screen.getByTestId('report-tile-value')).toHaveTextContent('JOD 120.500');
  expect(screen.getByTestId('report-tile-value')).toHaveTextContent('$4,800.00');
  expect(within(screen.getByTestId('reports-row-2')).getByText('Qualified')).toBeInTheDocument();
  expect(screen.getByTestId('reports-row-2')).toHaveTextContent('25%');
  expect(GET).toHaveBeenCalledWith('/api/v1/crm/reports/{key}', { params: { path: { key: 'by_stage' }, query: { period: 'this_month' } } });
  expect(screen.queryByLabelText('Period')).not.toBeInTheDocument();
  expect(screen.queryByLabelText('Person')).not.toBeInTheDocument();
  expect(screen.getByTestId('sales-tabs')).toHaveTextContent('Reports');
});

it('shows the win rate with its trend and asks again by source', async () => {
  respond();
  render(<SalesReportsPage />);
  await screen.findByTestId('reports-table');

  fireEvent.change(screen.getByLabelText('Report'), { target: { value: 'win_rate' } });
  expect(await screen.findByTestId('report-tile-rate')).toHaveTextContent('66.7%');
  expect(screen.getByTestId('report-tile-rate')).toHaveTextContent('Up 16.7 points on the period before');
  expect(screen.getByTestId('report-tile-won')).toHaveTextContent('Up 1 on the period before');

  await act(async () => {
    fireEvent.click(within(screen.getByTestId('reports-by')).getByText('Where it came from'));
  });
  expect(GET).toHaveBeenCalledWith('/api/v1/crm/reports/{key}', { params: { path: { key: 'win_rate' }, query: { period: 'this_month', by: 'source' } } });
});

it('lets someone with deals:reports pick a person, and links the spreadsheet in their language', async () => {
  permissions = ['deals:read', 'deals:reports'];
  respond();
  render(<SalesReportsPage />);
  await screen.findByTestId('reports-table');

  fireEvent.change(await screen.findByLabelText('Person'), { target: { value: '13' } });
  expect(GET).toHaveBeenCalledWith('/api/v1/crm/reports/{key}', { params: { path: { key: 'by_stage' }, query: { period: 'this_month', owner: '13' } } });
  expect(screen.getByTestId('reports-csv')).toHaveAttribute('href', '/api/v1/crm/reports/by_stage?period=this_month&owner=13&format=csv&lang=en');
  expect(screen.queryByRole('option', { name: 'Leads' })).not.toBeInTheDocument();
});

it('shows the dashboard card with open value per currency and the deals going quiet', async () => {
  respond();
  render(<SalesPipelineCard />);

  const card = await screen.findByTestId('home-sales');
  expect(card).toHaveTextContent('$4,800.00');
  expect(card).toHaveTextContent('$1,200.00');
  expect(card).toHaveTextContent('$650.00');
  expect(screen.getByTestId('home-sales-won-trend')).toHaveTextContent('Deals won: 1 · last month: 0');
  expect(card).toHaveTextContent('2 with no next step');
  expect(card.querySelector('a[href="/sales/reports"]')).not.toBeNull();
});

it('says why a period can’t be used, and only that it failed when the server broke', async () => {
  const refuse = (status: number, error: unknown) => GET.mockImplementation(async (path: string) => (path.includes('reports') ? { data: undefined, error, response: new Response(null, { status }) } : ok([])));
  refuse(422, { error: 'to is on or after from, and at most two years later', details: { field: 'to', code: 'period_wrong' } });
  const { unmount } = render(<SalesReportsPage />);
  expect(await screen.findByText(/Choose up to two years/)).toBeTruthy();
  unmount();
  refuse(500, { error: 'Something went wrong' });
  render(<SalesReportsPage />);
  expect(await screen.findByText('The report could not be loaded.')).toBeTruthy();
});
