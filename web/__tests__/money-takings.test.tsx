/**
 * Payments customers make (WHIT-1518, design section 45 §7).
 *
 * What would go wrong unnoticed: a refund sent twice as two refunds, a button
 * for someone whose role lacks it, "Paid" on money that is only reserved, a
 * payment that needs a decision looking like any other, and a page for the
 * customer that claims money arrived.
 */

import React, { Suspense, act } from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const push = jest.fn();
jest.mock('next/navigation', () => ({ useRouter: () => ({ push, replace: jest.fn() }), useSearchParams: () => new URLSearchParams() }));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
jest.mock('@/lib/branding-context', () => ({
  useWorkspaceCurrency: () => 'JOD',
}));
let permissions: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ has: (p: string) => permissions.includes(p), loading: false }) }));
const GET = jest.fn();
const POST = jest.fn();
const PATCH = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...a: unknown[]) => GET(...a), POST: (...a: unknown[]) => POST(...a), PATCH: (...a: unknown[]) => PATCH(...a) },
}));

jest.mock('@/components/auth/public-shell', () => ({ PublicShell: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));

import TakingsPage from '@/app/(protected)/money/takings/page';
import TakingPage from '@/app/(protected)/money/takings/[id]/page';
import PaidPage from '@/app/paid/page';
import { WaysToPay } from '@/components/money/ways-to-pay';

const ALL = ['payments:read', 'payments:write', 'payments:refund', 'payments:settings'];
const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });
const no = (status: number, code: string) => ({ data: undefined, error: { error: 'In English', details: { code } }, response: new Response(null, { status }) });

const taking = (over: Record<string, unknown> = {}) => ({
  id: 7,
  reference: 'wpi_7',
  gateway: 'fake',
  gateway_label: { en: 'Test card', ar: 'بطاقة تجريبية' },
  gateway_ref: 'pi_7',
  subject_type: 'booking',
  subject_id: 31,
  contact_id: null,
  customer: 'Lina Haddad',
  description: 'Booking deposit',
  amount_minor: 5000,
  captured_minor: 5000,
  refunded_minor: 0,
  currency: 'JOD',
  capture: 'now',
  state: 'captured',
  problem: null,
  capture_by: null,
  expires_at: null,
  created_at: '2026-12-04T09:00:00Z',
  pay_url: null,
  instructions: {},
  can: { capture: false, capture_part: false, void: false, check: false, refund_minor: 5000, refund_here: true, refund_part: true },
  refunds: [],
  events: [{ type: 'created', amount_minor: 5000, by: null, from_provider: false, at: '2026-12-04T09:00:00Z' }],
  ...over,
});
const refund = (over: Record<string, unknown> = {}) => ({
  id: 3, amount_minor: 2000, reason: '', state: 'done', outside: false, by: 'Amro Saleh', gateway_ref: 're_3', created_at: '2026-12-04T10:00:00Z', ...over,
});
const gateway = (over: Record<string, unknown> = {}) => ({
  key: 'fake',
  label: { en: 'Test card', ar: 'بطاقة تجريبية' },
  enabled: true,
  ready: true,
  deposits: null,
  webhook_url: 'https://app.example.com/api/v1/webhooks/payments/fake?key=abc',
  can: { redirect: true, push_payment: false, holds: true, hold_days: 7, partial_capture: true, refunds: true, partial_refund: true, currencies: null },
  ...over,
});
const cash = gateway({
  key: 'cash', label: { en: 'Cash', ar: 'نقدًا' }, webhook_url: null,
  can: { redirect: false, push_payment: false, holds: false, hold_days: null, partial_capture: true, refunds: true, partial_refund: true, currencies: null },
});

async function open(row: Record<string, unknown>) {
  GET.mockResolvedValue(ok({ data: row }));
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <TakingPage params={Promise.resolve({ id: String(row.id) })} />
      </Suspense>
    );
  });
  await screen.findByTestId('taking-facts');
}
const sent = (call = 0) => (POST.mock.calls[call][1] as { body: Record<string, unknown> }).body;

beforeEach(() => {
  jest.clearAllMocks();
  permissions = [...ALL];
});

it('lists who paid, what for and which ones need a person, and opens one', async () => {
  const user = userEvent.setup();
  GET.mockResolvedValue(ok({ data: [taking(), taking({ id: 8, customer: 'Omar Nasser', problem: 'late', description: 'Cake', subject_type: null })], meta: { total: 60, limit: 25, offset: 0 } }));
  render(<TakingsPage />);
  const late = await screen.findByText('Omar Nasser');
  expect(screen.getByText('Booking deposit')).toBeInTheDocument();
  expect(within(late.closest('tr') as HTMLElement).getByText('Needs you')).toBeInTheDocument();
  await user.click(screen.getByRole('button', { name: 'Next page' }));
  await waitFor(() => expect(GET).toHaveBeenLastCalledWith('/api/v1/payments/intents', { params: { query: { limit: 25, offset: 25 } } }));
  await user.click(await screen.findByText('Lina Haddad'));
  expect(push).toHaveBeenCalledWith('/money/takings/7');
});

it('asks for a payment and goes to it, where its link is', async () => {
  const user = userEvent.setup();
  GET.mockImplementation((path: string) =>
    Promise.resolve(ok(path.endsWith('/gateways') ? { data: [cash, gateway()] } : path.endsWith('/contacts') ? { data: [], meta: {} } : { data: [], meta: { total: 0 } }))
  );
  POST.mockResolvedValue(ok({ data: taking({ id: 9 }) }, 201));
  render(<TakingsPage />);
  await user.click(screen.getByTestId('taking-new'));
  const make = await screen.findByTestId('taking-make');
  await user.click(make);
  expect(await screen.findByText('Give an amount above 0.')).toBeInTheDocument();
  expect(POST).not.toHaveBeenCalled();
  await user.type(screen.getByTestId('taking-amount'), '12.5');
  await user.type(screen.getByLabelText(/What it is for/), 'Wedding cake');
  await user.click(make);
  await waitFor(() => expect(push).toHaveBeenCalledWith('/money/takings/9'));
  expect(sent()).toEqual({ gateway: 'cash', amount_minor: 12500, currency: 'JOD', capture: 'now', description: 'Wedding cake' });
});

it('shows the link while the customer can pay, and nothing to refund', async () => {
  await open(taking({ state: 'requires_action', captured_minor: 0, pay_url: 'https://pay.example.com/7', can: { capture: false, capture_part: false, void: true, check: true, refund_minor: 0, refund_here: true, refund_part: true } }));
  expect(within(screen.getByTestId('taking-link')).getByText('https://pay.example.com/7')).toBeInTheDocument();
  expect(screen.getByTestId('taking-status')).toHaveTextContent('Waiting for the customer');
  expect(screen.queryByTestId('taking-refund')).toBeNull();
});

it('says reserved money is reserved, and takes part of it', async () => {
  const user = userEvent.setup();
  await open(taking({ state: 'authorised', captured_minor: 0, capture_by: '2026-12-10T09:00:00Z', can: { capture: true, capture_part: true, void: true, check: true, refund_minor: 0, refund_here: true, refund_part: true } }));
  expect(screen.getByTestId('taking-status')).toHaveTextContent('Reserved');
  POST.mockResolvedValue(ok({ data: taking({ captured_minor: 3000 }) }));
  await user.click(screen.getByTestId('taking-capture'));
  const amount = screen.getByTestId('taking-capture-amount');
  await user.clear(amount);
  await user.type(amount, '6');
  await user.click(screen.getByTestId('taking-capture-confirm'));
  expect(POST).not.toHaveBeenCalled();
  await user.clear(amount);
  await user.type(amount, '3');
  await user.click(screen.getByTestId('taking-capture-confirm'));
  await waitFor(() => expect(screen.getByTestId('taking-status')).toHaveTextContent('Paid'));
  expect(sent()).toEqual({ amount_minor: 3000 });
});

it('sends a refund again as the same refund, and a new one once it was refused', async () => {
  const user = userEvent.setup();
  await open(taking());
  await user.click(screen.getByTestId('taking-refund'));
  const press = screen.getByTestId('taking-refund-confirm');

  POST.mockRejectedValueOnce(new TypeError('Failed to fetch'));
  await user.click(press);
  expect(await screen.findByText(/Reload the page to see where the payment is/)).toBeInTheDocument();
  POST.mockResolvedValueOnce(no(502, 'refund_failed'));
  await user.click(press);
  expect(await screen.findByText(/so nothing was refunded/)).toBeInTheDocument();
  expect(sent(1).request_key).toBe(sent(0).request_key);

  // Done at the provider instead: only recorded here, as another refund.
  await user.click(screen.getByTestId('taking-refund-outside'));
  POST.mockResolvedValueOnce(ok({ data: taking({ state: 'refunded', refunded_minor: 5000, refunds: [refund({ amount_minor: 5000, outside: true })] }) }, 201));
  await user.click(screen.getByTestId('taking-refund-confirm'));
  await waitFor(() => expect(screen.getByTestId('taking-status')).toHaveTextContent('Refunded'));
  expect(sent(2)).toEqual({ request_key: expect.any(String), amount_minor: 5000, outside: true });
  expect(sent(2).request_key).not.toBe(sent(0).request_key);
});

it('names the most that can be refunded, in its own words', async () => {
  const user = userEvent.setup();
  await open(taking());
  await user.click(screen.getByTestId('taking-refund'));
  POST.mockResolvedValueOnce({ data: undefined, error: { error: 'No more than JOD 3.000 can be given back.', details: { field: 'amount_minor', why: 'refund_range', amount: 'JOD 3.000' } }, response: { ok: false, status: 422 } });
  await user.click(screen.getByTestId('taking-refund-confirm'));
  expect(await screen.findByText('You can refund at most JOD 3.000.')).toBeInTheDocument();
});

it('asks what became of a refund nobody confirmed', async () => {
  const user = userEvent.setup();
  await open(taking({ refunds: [refund({ state: 'pending' })] }));
  await user.click(screen.getByTestId('taking-settle'));
  POST.mockResolvedValue(ok({ data: taking({ refunds: [refund({ state: 'failed' })] }) }));
  await user.click(screen.getByTestId('taking-settle-no'));
  expect(await screen.findByText('Didn’t happen')).toBeInTheDocument();
  expect(POST.mock.calls[0]).toEqual(['/api/v1/payments/intents/{id}/refunds/{refund}/settle', { params: { path: { id: 7, refund: 3 } }, body: { happened: false } }]);
});

it('says why one needs a person, until they dealt with it', async () => {
  const user = userEvent.setup();
  await open(taking({ problem: 'amount' }));
  expect(screen.getByTestId('taking-problem')).toHaveTextContent('The customer paid a different amount');
  POST.mockResolvedValue(ok({ data: taking() }));
  await user.click(screen.getByTestId('taking-dealt-with'));
  await waitFor(() => expect(screen.queryByTestId('taking-problem')).toBeNull());
});

it('changes nothing for someone who only reads, and shows nothing to someone who may not', async () => {
  permissions = ['payments:read'];
  await open(taking({ state: 'authorised', problem: 'amount', refunds: [refund({ state: 'pending' })], can: { capture: true, capture_part: true, void: true, check: true, refund_minor: 3000, refund_here: true, refund_part: true } }));
  ['taking-capture', 'taking-release', 'taking-check', 'taking-refund', 'taking-settle', 'taking-dealt-with'].forEach((id) => expect(screen.queryByTestId(id)).toBeNull());
  permissions = [];
  GET.mockClear();
  render(<TakingsPage />);
  expect(screen.getByText('You don’t have access to takings')).toBeInTheDocument();
  expect(GET).not.toHaveBeenCalled();
});

it('turns a way of paying on, and takes the booking deposits with it', async () => {
  const user = userEvent.setup();
  window.HTMLElement.prototype.scrollIntoView = jest.fn();
  window.HTMLElement.prototype.hasPointerCapture = jest.fn();
  GET.mockResolvedValue(ok({ data: [cash, gateway(), gateway({ key: 'new', label: { en: 'New one', ar: 'جديدة' }, enabled: false, ready: false, webhook_url: null })] }));
  PATCH.mockResolvedValue(ok({ data: gateway() }));
  render(<WaysToPay canChange />);
  expect(await screen.findByRole('switch', { name: 'New one' })).toBeDisabled();
  expect(within(screen.getByTestId('gateway-fake')).getByText(/webhooks\/payments\/fake/)).toBeInTheDocument();
  await user.click(screen.getByRole('switch', { name: 'Test card' }));
  await waitFor(() => expect(PATCH).toHaveBeenLastCalledWith('/api/v1/payments/gateways/{gateway}', { params: { path: { gateway: 'fake' } }, body: { enabled: false } }));
  await user.click(screen.getByTestId('deposit-gateway'));
  expect(screen.queryByRole('option', { name: /^Cash/ })).toBeNull();
  await user.click(await screen.findByRole('option', { name: 'Test card: reserved, taken at the visit' }));
  await waitFor(() => expect(PATCH).toHaveBeenLastCalledWith('/api/v1/payments/gateways/{gateway}', { params: { path: { gateway: 'fake' } }, body: { deposits: 'hold' } }));
});

it('never tells the customer the money arrived', () => {
  render(<PaidPage />);
  expect(screen.getByTestId('paid')).toHaveTextContent('The business is told as soon as your payment goes through.');
});
