/**
 * A proposal in the customer area (WHIT-1487, design section 44 §10.3): its
 * phases are listed under Bills by the proposal's name, open the proposal, and
 * are answered there with the customer's name already filled in. A link to one
 * phase's quote leads to the proposal.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen } from '@testing-library/react';

const replace = jest.fn();
const reload = jest.fn();
jest.mock('next/navigation', () => ({
  usePathname: () => '/@example-bakery/bills',
  useRouter: () => ({ replace, push: jest.fn() }),
}));
jest.mock('@/components/lazy-heavy', () => ({ Chart: () => <div /> }));
jest.mock('@/lib/customer-area', () => ({
  ...jest.requireActual('@/lib/customer-area'),
  useCustomerArea: () => ({
    handle: 'example-bakery',
    reload,
    phase: { kind: 'ready', area: { workspace: { name: 'Example Bakery', handle: 'example-bakery' }, me: { name: 'Ahmad Khalil' } } },
  }),
}));

const GET = jest.fn();
const POST = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...a: unknown[]) => GET(...a), POST: (...a: unknown[]) => POST(...a) },
}));

import { BillLine } from '@/components/customer-area/area-rows';
import AreaProposal from '@/app/w/[handle]/bills/proposals/[id]/page';
import AreaQuote from '@/app/w/[handle]/bills/quotes/[id]/page';

const ok = (data: unknown) => ({ data, error: undefined, response: new Response(null, { status: 200 }) });

const total = [{ key: 'total', en: 'Total with tax', ar: 'الإجمالي مع الضريبة', minor: 900000 }];
const proposal = (status = 'sent') => ({
  number: 'PRP-0001',
  title: 'Ordering app',
  status,
  language: 'en',
  sent_at: '2026-12-03 08:00:00',
  customer: 'Example Bakery',
  contact_name: 'Emad Nasser',
  currency: 'JOD',
  valid_until: '2099-01-15',
  ask_signature: false,
  phases: [{ id: 70, names: { en: 'Ordering' }, status, totals: total, options: [], decided_by_name: '', decided_at: null }],
  totals: total,
  running_costs: [],
  cost_plan: [],
  terms: [],
  has_pdf: false,
  workspace: { name: 'Example Bakery', brand: null },
});

const open = async (Page: React.ComponentType<{ params: Promise<{ id: string }> }>, id: string) => {
  const params = Promise.resolve({ id });
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <Page params={params} />
      </Suspense>,
    );
  });
};

beforeEach(() => {
  GET.mockReset();
  POST.mockReset();
  replace.mockReset();
});

it('lists a phase by its proposal and opens the proposal', () => {
  const bill = {
    kind: 'quote', id: 15, number: 'QUO-0015', issued_on: '2026-12-03', due_on: null, valid_until: '2099-01-15', status: 'sent', currency: 'JOD', total_minor: 900000, balance_minor: null, waiting: true,
    proposal: { id: 41, number: 'PRP-0001', title: 'Ordering app', phase: { en: 'Ordering', ar: 'الطلب' } },
  };
  render(<BillLine bill={bill as unknown as React.ComponentProps<typeof BillLine>['bill']} handle="example-bakery" />);
  expect(screen.getByText('PRP-0001')).toBeInTheDocument();
  expect(screen.getByRole('link')).toHaveTextContent('Ordering app · Ordering');
  expect(screen.queryByText('QUO-0015')).not.toBeInTheDocument();
  expect(screen.getByRole('link')).toHaveAttribute('href', '/@example-bakery/bills/proposals/41');
});

it('is accepted there, with the customer\'s name filled in', async () => {
  GET.mockResolvedValue(ok({ data: proposal() }));
  await open(AreaProposal, '41');
  expect(GET).toHaveBeenCalledWith('/api/v1/customer-area/{handle}/bills/proposals/{id}', { params: { path: { handle: 'example-bakery', id: 41 } } });
  fireEvent.click(screen.getByTestId('accept-70'));
  expect(screen.getByLabelText('Your name')).toHaveValue('Ahmad Khalil');
  fireEvent.click(screen.getByRole('checkbox'));
  POST.mockResolvedValueOnce(ok({ data: proposal('accepted') }));
  await act(async () => void fireEvent.click(screen.getByTestId('answer-send-70')));
  expect(POST).toHaveBeenCalledWith('/api/v1/customer-area/{handle}/bills/proposals/{id}/phases/{phaseId}/accept', {
    params: { path: { handle: 'example-bakery', id: 41, phaseId: 70 } },
    body: expect.objectContaining({ name: 'Ahmad Khalil', agreed: true }),
  });
  expect(reload).toHaveBeenCalled();
  expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
});

it('leads from a phase\'s quote to the proposal', async () => {
  GET.mockResolvedValue(ok({ data: { id: 15, number: 'QUO-0015', proposal_id: 41 } }));
  await open(AreaQuote, '15');
  expect(replace).toHaveBeenCalledWith('/@example-bakery/bills/proposals/41');
  expect(screen.queryByText('QUO-0015')).not.toBeInTheDocument();
});
