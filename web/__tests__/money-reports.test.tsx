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
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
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
import { shortAmount } from '@/components/money/cash-columns';
import ReportsPage from '@/app/(protected)/money/reports/page';

const ok = (data: unknown) => ({ data: { data }, error: undefined, response: new Response(null, { status: 200 }) });
const month = (m: string, inMinor: number, outMinor: number) => ({ month: m, from: `${m}-01`, to: `${m}-28`, in_minor: inMinor, out_minor: outMinor, net_minor: inMinor - outMinor });

const OVERVIEW = {
  as_of: '2026-11-30',
  currency: 'JOD',
  money: { cash_minor: 400000, bank_minor: 800000, cheques_to_collect_minor: 500000, at_providers_minor: 0 },
  to_collect: { total_minor: 2740320, late_minor: 660000, late_count: 1, not_due_minor: 2180320, credit_minor: 100000 },
  to_pay: { total_minor: 132000, late_minor: 0, late_count: 0, not_due_minor: 132000, credit_minor: 0 },
  sales_tax: { due_minor: 120420 },
  this_month: { from: '2026-11-01', to: '2026-11-30', income_minor: 3020000, cost_of_sales_minor: 0, gross_profit_minor: 3020000, running_costs_minor: 247500, net_profit_minor: 2772500 },
  last_month: { from: '2026-10-01', to: '2026-10-31', income_minor: 2000000, cost_of_sales_minor: 0, gross_profit_minor: 2000000, running_costs_minor: 0, net_profit_minor: 2000000 },
  cash_flow: [month('2026-10', 0, 0), month('2026-11', 1300000, 247500)],
  ask_first: [
    { id: 131, number: 'INV-2026-0131', contact_id: 1, contact_name: 'Fernlight Clinic', due_date: '2026-11-12', due_in_days: -18, owed_minor: 660000, currency: 'JOD' },
    { id: 146, number: 'INV-2026-0146', contact_id: 2, contact_name: 'Comet Juniors', due_date: '2026-12-01', due_in_days: 1, owed_minor: 1640000, currency: 'JOD' },
  ],
  pay_next: [],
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

it('splits what is owed into late and not due yet, and says what was paid ahead', async () => {
  GET.mockResolvedValue(ok(OVERVIEW));
  await renderAsync(<MoneyPage />);

  expect(await screen.findByTestId('tile-collect')).toHaveTextContent('Not due yet JOD 2,180.320');
  expect(screen.getByTestId('tile-collect').textContent?.replace(/[\u2066-\u2069]/g, '')).toContain('Less JOD 100.000 paid ahead');
  expect(screen.getByTestId('tile-pay')).not.toHaveTextContent('paid ahead');
});

it('sets the profit beside the whole month before, and says when this month is not over', async () => {
  const text = () => screen.getByTestId('this-month').textContent?.replace(/[\u2066-\u2069]/g, '');
  // The 30th is November's last day: two whole months.
  GET.mockResolvedValue(ok(OVERVIEW));
  await renderAsync(<MoneyPage />);
  await screen.findByTestId('month-compared');
  expect(text()).toContain('JOD 772.500 more profit than all of October');
  expect(text()).not.toContain('not over yet');
  cleanup();

  GET.mockResolvedValue(ok({ ...OVERVIEW, this_month: { ...OVERVIEW.this_month, to: '2026-11-12', net_profit_minor: 500000 } }));
  await renderAsync(<MoneyPage />);
  await screen.findByTestId('month-compared');
  expect(text()).toContain('JOD 1,500.000 less profit than all of October');
  expect(text()).toContain('October is a whole month. This one is not over yet.');
  cleanup();

  GET.mockResolvedValue(ok({ ...OVERVIEW, last_month: null }));
  await renderAsync(<MoneyPage />);
  await screen.findByTestId('this-month');
  expect(screen.queryByTestId('month-compared')).toBeNull();
});

it('names who to ask first with a way to each invoice, and says so when nothing is to pay', async () => {
  GET.mockResolvedValue(ok(OVERVIEW));
  await renderAsync(<MoneyPage />);

  const ask = await screen.findByTestId('ask-first');
  expect(within(ask).getByRole('link', { name: /Fernlight Clinic/ })).toHaveAttribute('href', '/money/invoices/131');
  expect(ask).toHaveTextContent('18 days late');
  expect(ask).toHaveTextContent('Due in 1 day');
  expect(screen.getByTestId('pay-next')).toHaveTextContent('You have no bills to pay.');
});

it('leaves out the lists the server did not send', async () => {
  GET.mockResolvedValue(ok({ ...OVERVIEW, ask_first: null, pay_next: null }));
  await renderAsync(<MoneyPage />);
  await screen.findByTestId('this-month');
  expect(screen.queryByTestId('ask-first')).toBeNull();
  expect(screen.queryByTestId('pay-next')).toBeNull();
});

it('writes every month in and out in full, with the columns hidden from a screen reader', async () => {
  GET.mockResolvedValue(ok(OVERVIEW));
  await renderAsync(<MoneyPage />);
  const rows = within(await screen.findByTestId('cash-amounts')).getAllByRole('listitem');
  expect(rows).toHaveLength(2);
  expect(rows[1]).toHaveTextContent('November');
  expect(rows[1]).toHaveTextContent('JOD 1,300.000');
  expect(screen.getByTestId('cash-columns')).toHaveAttribute('aria-hidden', 'true');
  expect([0, 950000, 4934000, 12400000, 1250000000].map((minor) => shortAmount(minor, 'JOD'))).toEqual(['0', '950', '4.9K', '12.4K', '1.3M']);
});

it('offers a new invoice and a payment only to who may make them', async () => {
  GET.mockResolvedValue(ok(OVERVIEW));
  await renderAsync(<MoneyPage />);
  await screen.findByTestId('this-month');
  expect(screen.queryByTestId('overview-new-invoice')).toBeNull();
  expect(screen.queryByTestId('overview-record-payment')).toBeNull();
  cleanup();

  permissions = [...permissions, 'invoices:write', 'payments:write'];
  await renderAsync(<MoneyPage />);
  expect(await screen.findByTestId('overview-new-invoice')).toHaveAttribute('href', '/money/invoices/new');
  expect(screen.getByTestId('overview-record-payment')).toBeInTheDocument();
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

const COVERS = [{ id: 73, name: 'Kiosk' }, { id: 71, name: 'North shop' }];
const plain = (el: HTMLElement) => el.textContent?.replace(/[\u2066-\u2069]/g, '');

it('says which branches a report covers for someone who works with some of them', async () => {
  GET.mockImplementation(async (path: string) =>
    path.endsWith('/branches')
      ? { ...ok(COVERS.map((b) => ({ ...b, in_books: true }))), data: { data: COVERS.map((b) => ({ ...b, in_books: true })), limited: true } }
      : ok({ ...PL, covers: COVERS })
  );
  await renderAsync(<ReportsPage />);

  expect(plain(await screen.findByTestId('covers-note'))).toBe('Only Kiosk, North shop, not the whole company. Records without a branch aren’t included.');
  expect(await screen.findByTestId('report-branch')).toHaveTextContent('Your branches');
});

it('adds no note for someone who sees the whole company', async () => {
  GET.mockImplementation(async (path: string) => ok(path.endsWith('/branches') ? COVERS.map((b) => ({ ...b, in_books: true })) : PL));
  await renderAsync(<ReportsPage />);

  expect(await screen.findByTestId('report-branch')).toHaveTextContent('All branches');
  expect(screen.queryByTestId('covers-note')).toBeNull();
});

it('points someone who works with some branches from the Overview to the reports', async () => {
  GET.mockResolvedValue({ data: undefined, error: { error: 'x', code: 'whole_company' }, response: new Response(null, { status: 403 }) });
  await renderAsync(<MoneyPage />);

  expect(await screen.findByText('The Overview is about the whole company')).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Open the reports' })).toBeInTheDocument();
});

it('says why a report could not be made when the server gives the reason', async () => {
  mockAddress = 'report=profit_and_loss';
  GET.mockImplementation(async (url: string) =>
    url.endsWith('/profit-and-loss')
      ? { data: undefined, error: { error: 'A report covers at most 24 months', details: { field: 'to', why: 'report_months', limit: 24 } }, response: new Response(null, { status: 422 }) }
      : ok([])
  );
  await renderAsync(<ReportsPage />);
  expect(await screen.findByText(/A report covers at most 24/)).toBeInTheDocument();
  expect(screen.queryByText('The report could not be loaded.')).not.toBeInTheDocument();
});
