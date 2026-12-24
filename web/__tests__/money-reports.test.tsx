/**
 * Money on the web, reports and the Overview (WHIT-1318 A5, design section
 * 32 §8, `TplMoney`, `TplReports`): the Overview shows money in the bank and
 * cash, what is owed both ways with how much is late, and this month's
 * profit; profit and loss shows its sections, net profit and the change
 * against the period before; the balance sheet names this year's profit in
 * words; and someone who does not read the books never sees the Overview or
 * the reports, nor fetches them.
 */

import React, { Suspense } from 'react';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const replace = jest.fn();
let mockAddress = '';
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push: jest.fn(), replace }),
  useSearchParams: () => new URLSearchParams(mockAddress),
}));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/lib/branding-context', () => ({ useWorkspaceCurrency: () => 'JOD' }));

let permissions: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }),
}));

const GET = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { GET: (...a: unknown[]) => GET(...a), POST: jest.fn(), PATCH: jest.fn() } }));

import MoneyPage from '@/app/(protected)/money/page';
import ReportsPage from '@/app/(protected)/money/reports/page';

const ok = (data: unknown) => ({ data: { data }, error: undefined, response: new Response(null, { status: 200 }) });
const month = (m: string, inMinor: number, outMinor: number) => ({ month: m, from: `${m}-01`, to: `${m}-28`, in_minor: inMinor, out_minor: outMinor, net_minor: inMinor - outMinor });

const OVERVIEW = {
  as_of: '2026-11-30',
  currency: 'JOD',
  money: { cash_minor: 400000, bank_minor: 800000, cheques_to_collect_minor: 500000, at_providers_minor: 0 },
  to_collect: { total_minor: 2740320, late_minor: 660000, late_count: 1 },
  to_pay: { total_minor: 132000, late_minor: 0, late_count: 0 },
  sales_tax: { due_minor: 120420 },
  this_month: { from: '2026-11-01', to: '2026-11-30', income_minor: 3020000, cost_of_sales_minor: 0, gross_profit_minor: 3020000, running_costs_minor: 247500, net_profit_minor: 2772500 },
  cash_flow: [month('2026-10', 0, 0), month('2026-11', 1300000, 247500)],
};

const PL = {
  from: '2026-11-01',
  to: '2026-11-30',
  currency: 'JOD',
  sections: [
    { key: 'income', rows: [{ account_id: 30, code: '4100', name: 'Sales', names: {}, amount_minor: 3020000, compare_minor: 1000000 }], total_minor: 3020000 },
    { key: 'cost_of_sales', rows: [], total_minor: 0 },
    { key: 'running_costs', rows: [{ account_id: 40, code: '6200', name: 'Rent', names: {}, amount_minor: 247500, compare_minor: 247500 }], total_minor: 247500 },
  ],
  totals: { income_minor: 3020000, cost_of_sales_minor: 0, gross_profit_minor: 3020000, running_costs_minor: 247500, net_profit_minor: 2772500 },
  compare: { from: '2026-10-01', to: '2026-10-31', kind: 'previous_period', totals: { income_minor: 1000000, cost_of_sales_minor: 0, gross_profit_minor: 1000000, running_costs_minor: 247500, net_profit_minor: 752500 } },
};

async function renderAsync(node: React.ReactElement) {
  await act(async () => {
    render(<Suspense fallback={null}>{node}</Suspense>);
  });
}

beforeEach(() => {
  GET.mockReset();
  replace.mockReset();
  mockAddress = '';
  permissions = ['accounting:read', 'invoices:read', 'bills:read'];
});

it('shows the Overview: money, owed both ways with what is late, and this month', async () => {
  GET.mockResolvedValue(ok(OVERVIEW));
  await renderAsync(<MoneyPage />);

  expect(await screen.findByTestId('tile-money')).toHaveTextContent('JOD 1,200.000');
  expect(screen.getByTestId('tile-collect')).toHaveTextContent('JOD 2,740.320');
  expect(screen.getByTestId('tile-collect')).toHaveTextContent('1 late: JOD 660.000');
  expect(screen.getByTestId('tile-pay')).toHaveTextContent('Nothing late.');
  expect(screen.getByTestId('this-month')).toHaveTextContent('Profit');
  expect(screen.getByTestId('this-month')).toHaveTextContent('JOD 2,772.500');
  expect(screen.getByTestId('tile-collect')).toHaveAttribute('href', '/money/invoices');
  expect(replace).not.toHaveBeenCalled();
});

it('sends someone who does not read the books to their first tab, without fetching the Overview', async () => {
  permissions = ['invoices:read'];
  await renderAsync(<MoneyPage />);
  expect(replace).toHaveBeenCalledWith('/money/invoices');
  expect(GET).not.toHaveBeenCalled();
});

it('shows profit and loss by section, with net profit and the change on the period before', async () => {
  GET.mockResolvedValue(ok(PL));
  await renderAsync(<ReportsPage />);

  const table = await screen.findByTestId('pl');
  expect(table).toHaveTextContent('4100');
  expect(table).toHaveTextContent('Sales');
  expect(table).toHaveTextContent('+202%');
  expect(screen.getByTestId('pl-net')).toHaveTextContent('Net profit');
  expect(screen.getByTestId('pl-net')).toHaveTextContent('JOD 2,772.500');
  await waitFor(() =>
    expect(GET).toHaveBeenCalledWith('/api/v1/accounting/reports/profit-and-loss', expect.objectContaining({ params: { query: expect.objectContaining({ compare: 'previous_period' }) } }))
  );
  await userEvent.click(screen.getByTestId('report-save'));
  expect(await screen.findByTestId('export-entries')).toBeInTheDocument();
});

it('refuses the reports to someone who does not read the books', () => {
  permissions = ['invoices:read'];
  render(<ReportsPage />);
  expect(screen.getByText(/You don’t have access to the money reports/)).toBeInTheDocument();
  expect(GET).not.toHaveBeenCalled();
});

// ── WHIT-1461: branches, PDF and Excel ─────────────────────────────────────

const byPath = (branches: { id: number; name: string; in_books: boolean }[]) => (path: string) =>
  Promise.resolve(path === '/api/v1/accounting/branches' ? ok(branches) : ok(PL));

it('offers a branch picker only when the workspace has more than one branch', async () => {
  GET.mockImplementation(byPath([{ id: 501, name: 'Amman', in_books: true }]));
  await renderAsync(<ReportsPage />);
  await screen.findByTestId('pl');
  expect(screen.queryByTestId('report-branch')).not.toBeInTheDocument();
});

it('shows the branch picker for two branches and saves the report as Excel for the same dates', async () => {
  GET.mockImplementation((path: string, init?: { parseAs?: string }) => {
    if (init?.parseAs === 'blob') return Promise.resolve({ data: new Blob(['x']), error: undefined, response: new Response(null, { status: 200 }) });
    return byPath([
      { id: 501, name: 'Amman', in_books: true },
      { id: 502, name: 'Irbid', in_books: false },
    ])(path);
  });
  const created = jest.fn(() => 'blob:report');
  Object.assign(URL, { createObjectURL: created, revokeObjectURL: jest.fn() });
  await renderAsync(<ReportsPage />);
  await screen.findByTestId('pl');
  expect(await screen.findByTestId('report-branch')).toBeInTheDocument();
  await userEvent.click(screen.getByTestId('report-save'));
  expect(screen.queryByTestId('save-pdf-profit_and_loss')).not.toBeInTheDocument();
  await userEvent.click(await screen.findByTestId('save-xlsx-profit_and_loss'));
  expect(GET).toHaveBeenCalledWith(
    '/api/v1/reports/{source}/spreadsheet',
    expect.objectContaining({ params: expect.objectContaining({ path: { source: 'money_profit_and_loss' } }), parseAs: 'blob' })
  );
  expect(created).toHaveBeenCalled();
});

it('shows PDF to someone who may render documents', async () => {
  permissions = ['accounting:read', 'documents:render'];
  GET.mockImplementation(byPath([]));
  await renderAsync(<ReportsPage />);
  await screen.findByTestId('pl');
  await userEvent.click(screen.getByTestId('report-save'));
  expect(await screen.findByTestId('save-pdf-profit_and_loss')).toBeInTheDocument();
});

// ── WHIT-1822: one row of controls ─────────────────────────────────────────

it('has one row of tabs, and changes the report from its name, in the address', async () => {
  GET.mockImplementation(byPath([]));
  await renderAsync(<ReportsPage />);
  await screen.findByTestId('pl');
  expect(screen.getAllByRole('tablist')).toHaveLength(1);

  await userEvent.click(screen.getByRole('button', { name: 'Report: Profit and loss' }));
  expect(await screen.findByRole('menuitem', { name: 'Trial balance' })).toHaveAttribute('href', '/money/trial-balance');
  await userEvent.click(screen.getByRole('menuitemradio', { name: 'Balance sheet' }));
  expect(replace).toHaveBeenCalledWith('/money/reports?report=bs', { scroll: false });
});

it('opens the report the address names, and profit and loss for one it does not know', async () => {
  GET.mockImplementation(byPath([]));
  mockAddress = 'report=cash';
  const { unmount } = render(<ReportsPage />);
  expect(await screen.findByRole('button', { name: 'Report: Cash flow' })).toBeInTheDocument();
  unmount();
  mockAddress = 'report=nonsense';
  await renderAsync(<ReportsPage />);
  expect(await screen.findByRole('button', { name: 'Report: Profit and loss' })).toBeInTheDocument();
});

it('keeps the way back when a report is refused', async () => {
  permissions = ['accounting:read'];
  mockAddress = 'report=owing';
  GET.mockImplementation(byPath([]));
  await renderAsync(<ReportsPage />);
  expect(screen.getByRole('button', { name: 'Report: Whom you owe' })).toBeInTheDocument();
  expect(screen.getByText(/You don’t have access to bills/)).toBeInTheDocument();
});

it('compares with nothing when asked', async () => {
  GET.mockImplementation(byPath([]));
  await renderAsync(<ReportsPage />);
  await screen.findByTestId('pl');
  // On a phone the button has no label, so its own words say it is a comparison.
  expect(screen.getByTestId('report-compare')).toHaveTextContent('vs the period before');
  await userEvent.click(screen.getByTestId('report-compare'));
  await userEvent.click(await screen.findByRole('menuitemradio', { name: 'Nothing' }));
  await waitFor(() => {
    const last = GET.mock.calls.filter(([path]) => path === '/api/v1/accounting/reports/profit-and-loss').at(-1);
    expect(last?.[1].params.query.compare ?? null).toBeNull();
  });
});
