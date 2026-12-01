/**
 * Deals on the web (WHIT-1452, design section 42 §7.3-§7.4, CR.19-CR.21):
 * the Deals tab lists deals with their stage, value in their own currency,
 * chance, close date and owner; a deal's stage stepper moves it; Won and Lost
 * close it, Lost only with a reason; and someone who only reads sees no
 * button that changes anything.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

const push = jest.fn();
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push, replace: jest.fn() }),
  useSearchParams: () => new URLSearchParams(),
}));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
jest.mock('@/lib/branding-context', () => ({ useWorkspaceCurrency: () => 'USD' }));

let permissions: string[] = ['deals:read', 'deals:write', 'quotes:read'];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }),
}));

const GET = jest.fn();
const POST = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...a: unknown[]) => GET(...a),
    POST: (...a: unknown[]) => POST(...a),
    PATCH: jest.fn(),
  },
}));

import DealsPage from '@/app/(protected)/sales/deals/page';
import DealPage from '@/app/(protected)/sales/deals/[id]/page';

const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });

const stages = [
  { id: 1, pipeline_id: 9, name: 'New', names: { en: 'New', ar: 'جديدة' }, position: 0, probability: 10, stale_after_days: 14 },
  { id: 2, pipeline_id: 9, name: 'Qualified', names: { en: 'Qualified', ar: 'مؤهلة' }, position: 1, probability: 25, stale_after_days: 14 },
  { id: 3, pipeline_id: 9, name: 'Proposal sent', names: { en: 'Proposal sent', ar: 'أُرسل العرض' }, position: 2, probability: 50, stale_after_days: 14 },
];
const pipeline = { id: 9, name: 'Sales', names: { en: 'Sales', ar: 'المبيعات' }, position: 0, is_default: true, currency: null, stages };

const deal = (over: Record<string, unknown> = {}) => ({
  id: 42,
  number: 'DEAL-0042',
  title: 'Wedding catering',
  pipeline_id: 9,
  pipeline_name: 'Sales',
  pipeline_names: { en: 'Sales' },
  stage_id: 2,
  stage_name: 'Qualified',
  stage_names: { en: 'Qualified', ar: 'مؤهلة' },
  status: 'open',
  value_minor: 480000,
  currency: 'USD',
  probability: 25,
  probability_set: false,
  weighted_minor: 120000,
  expected_close_on: '2026-12-20',
  is_overdue: false,
  owner_profile_id: 11,
  owner_name: 'Amro Saleh',
  contact_id: 42,
  contact_name: 'Awss Haddad',
  company_id: 41,
  company_name: 'Example Café',
  source: 'manual',
  lost_note: '',
  stage_entered_at: '2026-12-01 09:00:00',
  quiet_days: 0,
  is_stale: false,
  rank: 'U',
  created_at: '2026-12-01 09:00:00',
  updated_at: '2026-12-01 09:00:00',
  people: [],
  moves: [{ id: 1, from_status: null, to_status: 'open', to_stage_id: 1, to_stage_names: { en: 'New' }, value_minor: 480000, currency: 'USD', moved_by_name: 'Amro Saleh', moved_at: '2026-12-01 09:00:00' }],
  ...over,
});

function respond(dealOver: Record<string, unknown> = {}) {
  GET.mockImplementation(async (path: string) => {
    if (path === '/api/v1/crm/pipelines') return ok({ data: [pipeline] });
    if (path === '/api/v1/crm/lost-reasons') return ok({ data: [{ id: 5, name: 'Price', names: { en: 'Price', ar: 'السعر' }, position: 0 }] });
    if (path === '/api/v1/crm/people') return ok({ data: [{ id: 11, display_name: 'Amro Saleh' }] });
    if (path === '/api/v1/crm/deals') return ok({ data: [deal(dealOver), deal({ id: 43, number: 'DEAL-0043', title: 'Office breakfasts', status: 'won', currency: 'JOD', value_minor: 120500 })], total: 2 });
    if (path === '/api/v1/crm/deals/{id}') return ok({ data: deal(dealOver) });
    return ok({ data: [] });
  });
}

async function openDeal() {
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <DealPage params={Promise.resolve({ id: '42' })} />
      </Suspense>
    );
  });
}

beforeEach(() => {
  GET.mockReset();
  POST.mockReset();
  push.mockReset();
  addToast.mockReset();
  permissions = ['deals:read', 'deals:write', 'quotes:read'];
});

it('lists deals with their stage, value in their own currency, chance and owner', async () => {
  respond();
  render(<DealsPage />);

  expect(await screen.findByText('Wedding catering')).toBeInTheDocument();
  expect(screen.getByText('DEAL-0042')).toBeInTheDocument();
  expect(screen.getAllByText('Example Café · Awss Haddad')).toHaveLength(2);
  expect(screen.getByText('Qualified')).toBeInTheDocument();
  expect(screen.getByText('$4,800.00')).toBeInTheDocument();
  expect(screen.getByText('JOD 120.500')).toBeInTheDocument();
  expect(screen.getAllByText('25%').length).toBeGreaterThan(0);
  expect(screen.getByTestId('deal-status')).toHaveTextContent('Won');
  expect(screen.getByTestId('sales-tabs')).toHaveTextContent('Deals');
  expect(screen.getByTestId('deal-new')).toBeInTheDocument();
  expect(GET).toHaveBeenCalledWith('/api/v1/crm/deals', { params: { query: { limit: 50, status: 'open' } } });
});

it('moves a deal from the stage stepper and offers Undo', async () => {
  respond();
  POST.mockResolvedValue(ok({ data: deal({ stage_id: 3, stage_name: 'Proposal sent' }) }));
  await openDeal();

  expect(await screen.findByTestId('deal-stages')).toBeInTheDocument();
  expect(screen.getByTestId('deal-stage-2')).toHaveAttribute('aria-current', 'step');
  await act(async () => {
    fireEvent.click(screen.getByTestId('deal-stage-3'));
  });

  expect(POST).toHaveBeenCalledWith('/api/v1/crm/deals/{id}/move', { params: { path: { id: 42 } }, body: { stage_id: 3 } });
  expect(addToast).toHaveBeenCalledWith('Moved to Proposal sent.', 'success', 6000, expect.objectContaining({ label: 'Undo' }));
});

it('marks a deal lost only with a reason', async () => {
  respond();
  POST.mockResolvedValue(ok({ data: deal({ status: 'lost' }) }));
  await openDeal();

  fireEvent.click(await screen.findByTestId('deal-lose'));
  const dialog = await screen.findByTestId('deal-lose-dialog');
  await act(async () => {
    fireEvent.click(screen.getByTestId('deal-lose-confirm'));
  });
  expect(dialog).toHaveTextContent('Choose why it was lost.');
  expect(POST).not.toHaveBeenCalled();

  fireEvent.click(await screen.findByTestId('deal-lost-reason-5'));
  await act(async () => {
    fireEvent.click(screen.getByTestId('deal-lose-confirm'));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/crm/deals/{id}/lose', { params: { path: { id: 42 } }, body: { lost_reason_id: 5, note: '' } });
});

it('shows a closed deal’s status and offers Reopen', async () => {
  respond({ status: 'won' });
  await openDeal();

  expect(await screen.findByTestId('deal-reopen')).toBeInTheDocument();
  expect(screen.queryByTestId('deal-stages')).not.toBeInTheDocument();
  expect(screen.getByTestId('deal-status')).toHaveTextContent('Won');
});

it('shows the history of every move', async () => {
  respond();
  await openDeal();

  fireEvent.mouseDown(await screen.findByTestId('deal-tab-history'));
  await waitFor(() => expect(screen.getByTestId('deal-history')).toHaveTextContent('Added in New'));
});

it('offers nothing that changes a deal to someone who only reads', async () => {
  permissions = ['deals:read'];
  respond();
  await openDeal();

  expect(await screen.findByText('Wedding catering')).toBeInTheDocument();
  expect(screen.queryByTestId('deal-win')).not.toBeInTheDocument();
  expect(screen.queryByTestId('deal-edit')).not.toBeInTheDocument();
  expect(screen.getByTestId('deal-stage-3')).toBeDisabled();
});
