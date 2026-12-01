/**
 * Leads on the web (WHIT-1458, design section 42 §5, CR.3-CR.5): the Leads
 * tab lists open leads with what they asked about and where they came from;
 * New lead needs only a name; a lead names a possible duplicate; a logged
 * call goes to the lead; Convert makes the contact and the deal and opens
 * the deal; Not a fit needs a reason; a converted lead links to what it
 * became; someone who only reads sees no button that changes anything.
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

let permissions: string[] = ['leads:read', 'leads:write', 'deals:read', 'deals:write'];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }),
}));

const GET = jest.fn();
const POST = jest.fn();
const PATCH = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...a: unknown[]) => GET(...a),
    POST: (...a: unknown[]) => POST(...a),
    PATCH: (...a: unknown[]) => PATCH(...a),
  },
}));

import LeadsPage from '@/app/(protected)/sales/leads/page';
import LeadPage from '@/app/(protected)/sales/leads/[id]/page';

const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });

const pipeline = { id: 9, name: 'Sales', names: { en: 'Sales' }, position: 0, is_default: true, currency: null, stages: [{ id: 1, pipeline_id: 9, name: 'New', names: { en: 'New' }, position: 0, probability: 10 }] };

const lead = (over: Record<string, unknown> = {}) => ({
  id: 7,
  name: 'Emad Nasser',
  company_name: 'Example Roastery',
  email: 'emad@example.com',
  mobile: '+962790000001',
  phone: '',
  interest: 'Weekly pastries for the café',
  estimated_value_minor: 50000,
  currency: 'USD',
  source: 'form',
  source_ref: null,
  status: 'new',
  owner_profile_id: 11,
  owner_name: 'Amro Saleh',
  disqualify_reason: '',
  contact_id: null,
  deal_id: null,
  converted_at: null,
  created_at: '2026-12-01 09:00:00',
  updated_at: '2026-12-01 09:00:00',
  duplicates: [{ type: 'contact', id: 42, name: 'Emad N.', match: 'email' }],
  ...over,
});

const timeline = {
  next: [],
  items: [
    { type: 'call', at: '2026-12-02 09:00:00', id: 'activity:3', activity: { id: 3, kind: 'call', subject: 'Called back', body: '', outcome: 'reached', direction: 'out', planned: false, author_name: 'Amro Saleh', lead_id: 7, mentions: [], created_at: '' } },
  ],
};

function respond(over: Record<string, unknown> = {}) {
  GET.mockImplementation(async (path: string) => {
    if (path === '/api/v1/crm/leads') return ok({ data: [lead(over), lead({ id: 8, name: 'Ibrahim Mansour', company_name: '', status: 'contacted', estimated_value_minor: 0, source: 'manual' })], total: 2 });
    if (path === '/api/v1/crm/leads/{id}') return ok({ data: lead(over) });
    if (path === '/api/v1/crm/leads/{id}/timeline') return ok({ data: timeline });
    if (path === '/api/v1/crm/pipelines') return ok({ data: [pipeline] });
    if (path === '/api/v1/crm/people') return ok({ data: [{ id: 11, display_name: 'Amro Saleh' }] });
    return ok({ data: [] });
  });
}

async function openLead() {
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <LeadPage params={Promise.resolve({ id: '7' })} />
      </Suspense>
    );
  });
}

beforeEach(() => {
  GET.mockReset();
  POST.mockReset();
  PATCH.mockReset();
  push.mockReset();
  addToast.mockReset();
  permissions = ['leads:read', 'leads:write', 'deals:read', 'deals:write'];
});

it('lists open leads with what they asked about, the value and where they came from', async () => {
  respond();
  render(<LeadsPage />);

  expect(await screen.findByText('Emad Nasser')).toBeInTheDocument();
  expect(screen.getAllByText('Example Roastery')).toHaveLength(1);
  expect(screen.getAllByText('Weekly pastries for the café')).toHaveLength(2);
  expect(screen.getByText('$500.00')).toBeInTheDocument();
  expect(screen.getByText('From a form')).toBeInTheDocument();
  expect(screen.getAllByTestId('lead-status').map((b) => b.textContent)).toEqual(['New', 'Contacted']);
  expect(screen.getByTestId('sales-tabs')).toHaveTextContent('Leads');
  expect(GET).toHaveBeenCalledWith('/api/v1/crm/leads', { params: { query: { limit: 50 } } });
});

it('adds a lead with only a name and opens it', async () => {
  respond();
  POST.mockResolvedValue(ok({ data: lead({ id: 12 }) }, 201));
  render(<LeadsPage />);

  fireEvent.click(await screen.findByTestId('lead-new'));
  const dialog = await screen.findByTestId('lead-form-dialog');
  await act(async () => {
    fireEvent.click(screen.getByTestId('lead-save'));
  });
  expect(dialog).toHaveTextContent('Give the lead a name.');
  expect(POST).not.toHaveBeenCalled();

  fireEvent.change(screen.getByTestId('lead-name'), { target: { value: 'Ahmad Khalil' } });
  await act(async () => {
    fireEvent.click(screen.getByTestId('lead-save'));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/crm/leads', {
    body: expect.objectContaining({ name: 'Ahmad Khalil', currency: 'USD', estimated_value_minor: 0 }),
  });
  expect(push).toHaveBeenCalledWith('/sales/leads/12');
});

it('names a possible duplicate and shows the lead’s calls', async () => {
  respond();
  await openLead();

  expect(await screen.findByTestId('lead-duplicates')).toHaveTextContent('Emad N.');
  expect(screen.getByTestId('lead-duplicates')).toHaveTextContent('a contact, same email');
  await waitFor(() => expect(screen.getByTestId('timeline')).toHaveTextContent('Called back'));
  // Convert is the one filled button: the composer's Save is outline.
  expect(screen.getByTestId('lead-convert')).toBeInTheDocument();
});

it('logs a call on the lead itself', async () => {
  respond();
  POST.mockResolvedValue(ok({ data: { id: 9 } }, 201));
  await openLead();

  fireEvent.click(await screen.findByRole('radio', { name: 'Call' }));
  fireEvent.change(screen.getByTestId('activity-subject'), { target: { value: 'Called Emad' } });
  await act(async () => {
    fireEvent.click(screen.getByTestId('activity-save'));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/crm/leads/{id}/activities', {
    params: { path: { id: 7 } },
    body: expect.objectContaining({ kind: 'call', subject: 'Called Emad' }),
  });
});

it('converts into the chosen contact and a deal, then opens the deal', async () => {
  respond();
  POST.mockResolvedValue(ok({ data: { lead: lead({ status: 'converted' }), contact_id: 42, company_id: 41, deal_id: 99 } }));
  await openLead();

  fireEvent.click(await screen.findByTestId('lead-convert'));
  await screen.findByTestId('lead-convert-dialog');
  fireEvent.click(screen.getByTestId('lead-convert-contact-42'));
  await act(async () => {
    fireEvent.click(screen.getByTestId('lead-convert-confirm'));
  });

  expect(POST).toHaveBeenCalledWith('/api/v1/crm/leads/{id}/convert', {
    params: { path: { id: 7 } },
    body: { contact_id: 42, create_deal: true, deal: { title: 'Weekly pastries for the café', value_minor: 50000, currency: 'USD', pipeline_id: 9 } },
  });
  expect(push).toHaveBeenCalledWith('/sales/deals/99');
});

it('converts without a deal for someone who can’t add deals', async () => {
  permissions = ['leads:read', 'leads:write'];
  respond();
  POST.mockResolvedValue(ok({ data: { lead: lead({ status: 'converted' }), contact_id: 50, company_id: null, deal_id: null } }));
  await openLead();

  fireEvent.click(await screen.findByTestId('lead-convert'));
  await screen.findByTestId('lead-convert-dialog');
  expect(screen.queryByTestId('lead-convert-deal')).not.toBeInTheDocument();
  await act(async () => {
    fireEvent.click(screen.getByTestId('lead-convert-confirm'));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/crm/leads/{id}/convert', { params: { path: { id: 7 } }, body: { create_deal: false } });
  expect(push).toHaveBeenCalledWith('/contacts/50');
});

it('marks a lead not a fit only with a reason', async () => {
  respond();
  POST.mockResolvedValue(ok({ data: lead({ status: 'disqualified', disqualify_reason: 'Too far away' }) }));
  await openLead();

  fireEvent.click(await screen.findByTestId('lead-notfit'));
  const dialog = await screen.findByTestId('lead-notfit-dialog');
  await act(async () => {
    fireEvent.click(screen.getByTestId('lead-notfit-confirm'));
  });
  expect(dialog).toHaveTextContent('Say in a few words why it is not a fit.');
  fireEvent.change(screen.getByTestId('lead-notfit-reason'), { target: { value: 'Too far away' } });
  await act(async () => {
    fireEvent.click(screen.getByTestId('lead-notfit-confirm'));
  });
  expect(POST).toHaveBeenCalledWith('/api/v1/crm/leads/{id}/disqualify', { params: { path: { id: 7 } }, body: { reason: 'Too far away' } });
});

it('links a converted lead to its contact and deal, with no buttons that change it', async () => {
  respond({ status: 'converted', contact_id: 42, deal_id: 99, converted_at: '2026-12-02 10:00:00', duplicates: [] });
  await openLead();

  const note = await screen.findByTestId('lead-converted');
  expect(note.querySelector('a[href="/contacts/42"]')).not.toBeNull();
  expect(note.querySelector('a[href="/sales/deals/99"]')).not.toBeNull();
  expect(screen.queryByTestId('lead-convert')).not.toBeInTheDocument();
  expect(screen.queryByTestId('activity-composer')).not.toBeInTheDocument();
});

it('shows no buttons that change anything to someone who only reads', async () => {
  permissions = ['leads:read'];
  respond();
  render(<LeadsPage />);
  expect(await screen.findByText('Emad Nasser')).toBeInTheDocument();
  expect(screen.queryByTestId('lead-new')).not.toBeInTheDocument();
});
