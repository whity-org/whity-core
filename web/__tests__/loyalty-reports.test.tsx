/**
 * Loyalty's reports (WHIT-1524, design section 45 §12, MK.30): the table the
 * server answers, for the dates chosen; the same choices go to Excel and PDF;
 * who gave what is only for people who manage loyalty.
 */

import React from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

jest.mock('next/navigation', () => ({ useRouter: () => ({ push: jest.fn(), replace: jest.fn() }), useSearchParams: () => new URLSearchParams() }));
let permissions: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }),
}));
// A plain list, so a report is chosen without the pop-up.
jest.mock('@/components/field-select', () => ({
  FieldSelect: ({ id, value, onChange, options }: { id: string; value: string; onChange: (v: string) => void; options: { value: string; label: string }[] }) => (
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
const POST = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { GET: (...a: unknown[]) => GET(...a), POST: (...a: unknown[]) => POST(...a) }, apiFetch: jest.fn() }));
const saveFile = jest.fn();
jest.mock('@/lib/accounting/api', () => ({ ...jest.requireActual('@/lib/accounting/api'), saveFile: (...a: unknown[]) => saveFile(...a) }));

import LoyaltyReportsPage from '@/app/(protected)/sales/loyalty/reports/page';

const answer = (status: number, data?: unknown, error?: unknown) => ({ data, error, response: new Response(null, { status }) });
const table = (over: Record<string, unknown> = {}) => ({
  key: 'loyalty_programs',
  title: 'Loyalty by programme',
  columns: [
    { key: 'programme', label: 'Programme', type: 'text' },
    { key: 'given', label: 'Given', type: 'number' },
  ],
  rows: [{ programme: 'Coffee card', given: 1250 }],
  total_rows: 1,
  truncated: false,
  ...over,
});
let rows: () => unknown;

beforeEach(() => {
  jest.clearAllMocks();
  jest.useFakeTimers({ now: new Date(2026, 11, 4, 12), doNotFake: ['setTimeout', 'queueMicrotask', 'setImmediate', 'nextTick'] });
  permissions = ['loyalty:read'];
  rows = () => answer(200, { data: table() });
  GET.mockImplementation(async (path: string) => (path.endsWith('/rows') ? rows() : answer(200, new Blob(['x']))));
});
afterEach(() => jest.useRealTimers());

const open = () => act(async () => void render(<LoyaltyReportsPage />));
const choose = (report: string) => act(async () => void fireEvent.change(screen.getByLabelText('Report'), { target: { value: report } }));

it('shows this month until today, and what lies ahead for what expires', async () => {
  await open();
  expect(await screen.findByText('1,250')).toBeTruthy();
  expect(GET).toHaveBeenLastCalledWith('/api/v1/reports/{source}/rows', { params: { path: { source: 'loyalty_programs' }, query: { from: '2026-12-01', to: '2026-12-04' } } });
  expect(screen.getByTestId('loyalty-report-about').textContent).toContain('What customers spent isn’t kept here');

  await choose('loyalty_expiring');
  expect(GET.mock.lastCall?.[1].params).toEqual({ path: { source: 'loyalty_expiring' }, query: { from: '2026-12-04', to: '2027-01-03' } });
  await choose('loyalty_days');
  expect(GET.mock.lastCall?.[1].params.query).toEqual({ from: '2026-12-01', to: '2026-12-04' });
});

it('saves the same report as Excel, and offers a PDF only to someone who may make documents', async () => {
  await open();
  await choose('loyalty_days');
  expect(screen.queryByTestId('loyalty-report-pdf')).toBeNull();
  await act(async () => void fireEvent.click(screen.getByTestId('loyalty-report-xlsx')));
  expect(GET.mock.lastCall?.[1].params).toEqual({ path: { source: 'loyalty_days' }, query: { from: '2026-12-01', to: '2026-12-04' } });
  await waitFor(() => expect(saveFile).toHaveBeenCalledWith(expect.any(Blob), 'loyalty-days-2026-12-04.xlsx'));
});

it('says when the PDF is still being made, and when it failed', async () => {
  permissions = ['loyalty:read', 'documents:render'];
  await open();
  POST.mockResolvedValueOnce(answer(202, { data: { document_id: 4, content_url: null } }));
  await act(async () => void fireEvent.click(screen.getByTestId('loyalty-report-pdf')));
  expect(await screen.findByText(/You’ll find it in Documents/)).toBeTruthy();
  POST.mockResolvedValueOnce(answer(503, undefined, { error: 'Report rendering is temporarily unavailable' }));
  await act(async () => void fireEvent.click(screen.getByTestId('loyalty-report-pdf')));
  expect(await screen.findByText('The file wasn’t made. Try again.')).toBeTruthy();
  expect(saveFile).not.toHaveBeenCalled();
});

it('lists staff only for someone who manages loyalty', async () => {
  await open();
  expect(screen.queryByText('Loyalty by staff member')).toBeNull();
  permissions = ['loyalty:read', 'loyalty:manage'];
  await choose('loyalty_days');
  expect(screen.getByText('Loyalty by staff member')).toBeTruthy();
});

it('says when dates can’t be used, when nothing happened and when the report was cut', async () => {
  rows = () => answer(422, undefined, { error: 'Choose at most a year', details: { field: 'from' } });
  await open();
  expect(await screen.findByText(/Choose dates at most a year apart/)).toBeTruthy();
  rows = () => answer(422, undefined, { error: 'Choose at most a year', details: { field: 'from', code: 'dates_long' } });
  await choose('loyalty_branches');
  expect(await screen.findByText(/^Choose at most a year/)).toBeTruthy();
  rows = () => answer(200, { data: table({ rows: [], total_rows: 0 }) });
  await choose('loyalty_days');
  expect(await screen.findByText('Nothing between these dates')).toBeTruthy();
  rows = () => answer(200, { data: table({ total_rows: 6000, truncated: true }) });
  await choose('loyalty_customers');
  expect(await screen.findByText('Showing the first 1 of 6,000. Choose fewer days to see the rest.')).toBeTruthy();
});

it('asks for nothing without permission', async () => {
  permissions = [];
  await open();
  expect(GET).not.toHaveBeenCalled();
});
