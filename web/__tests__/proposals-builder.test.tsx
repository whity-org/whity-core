/**
 * Building and sending a proposal on the web (WHIT-1481, design section 44
 * §5, §10): picking an option says what came with it, taking out something
 * needed asks first, changed hours need a reason, old provider prices ask
 * once before sending, a sent proposal records each phase's answer, and
 * read-only people get no button that changes anything.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { listPriceMinor, totalRows } from '@/lib/proposals/documents';

const push = jest.fn();
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push, replace: jest.fn() }),
  useSearchParams: () => new URLSearchParams(),
}));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
jest.mock('@/lib/branding-context', () => ({ useWorkspaceCurrency: () => 'JOD' }));

let permissions: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }),
}));

const GET = jest.fn();
const POST = jest.fn();
const PATCH = jest.fn();
const DELETE = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...a: unknown[]) => GET(...a),
    POST: (...a: unknown[]) => POST(...a),
    PATCH: (...a: unknown[]) => PATCH(...a),
    DELETE: (...a: unknown[]) => DELETE(...a),
  },
}));

jest.mock('@/components/lazy-heavy', () => ({ Chart: () => <div /> }));

import ProposalPage from '@/app/(protected)/sales/proposals/[id]/page';

const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });
const refused = (message: string, code: string, more: Record<string, unknown> = {}) => ({ data: undefined, error: { error: message, details: { code, ...more } }, response: new Response(null, { status: 409 }) });

const version = (id: number, name: string, over: Record<string, unknown> = {}) => ({
  id,
  option_id: id,
  version: 1,
  name,
  names: { en: name },
  summary: {},
  includes: { en: 'Sign-in' },
  excludes: {},
  limits: {},
  pricing: 'hours',
  default_minutes: 600,
  fixed_price_minor: null,
  always_included: false,
  requires: [],
  replaces: [],
  costs: [],
  ...over,
});
const foundation = version(5, 'App foundation');
const android = version(6, 'Android app', { requires: [{ option_id: 5, key: 'found' }] });
const option = (v: ReturnType<typeof version>, key: string) => ({ id: v.id, catalog_id: 2, key, group_id: 3, position: v.id, current_version_id: v.id, archived_at: null, current: v, draft: null });
const catalog = {
  id: 2,
  name: 'Apps',
  names: { en: 'Apps' },
  currency: 'JOD',
  round_to_minor: 5000,
  groups: [{ id: 3, catalog_id: 2, key: 'core', name: 'Core platform', names: { en: 'Core platform' }, description: {}, position: 0, is_phase: true, archived_at: null }],
  options: [option(foundation, 'found'), option(android, 'android')],
  templates: [],
};
const item = (v: ReturnType<typeof version>, key: string, over: Record<string, unknown> = {}) => ({
  id: v.id + 100,
  option_id: v.id,
  key,
  option_version_id: v.id,
  version: v,
  group_id: 3,
  group_names: { en: 'Core platform' },
  contract: 3,
  default_minutes: 600,
  minutes: 600,
  adjusted: false,
  adjust_reason: '',
  credit_removed_reason: null,
  added_by_rule: null,
  newer_version: false,
  list_price_minor: 200000,
  reuse_of_item_id: null,
  reuse_minor: 0,
  credit_minor: 0,
  price_minor: 200000,
  credit: null,
  ...over,
});
const tax = (category: string, code: string, name: string, rate_bp: number) => ({ category, code, name, names: { en: name }, rate_bp, state: 'current' });
const TAXES = [tax('standard', 'JO-GST-16', 'Sales tax 16%', 1600), tax('code:bread', 'BREAD', 'Bread', 500), tax('zero', 'JO-GST-0', 'Zero-rated', 0)];
const totals = { built_alone_minor: 400000, reuse_minor: 0, credit_minor: 0, build_minor: 400000, care_minor: 0, net_minor: 400000, tax_minor: 64000, total_minor: 464000 };
const proposal = (over: Record<string, unknown> = {}) => ({
  id: 41,
  number: null,
  title: 'Ordering app',
  status: 'draft',
  catalog_id: 2,
  contact_id: 8,
  contact_name: 'Emad Nasser',
  contact_email: 'emad@example.com',
  company_id: 9,
  company_name: 'Example Bakery',
  deal_id: null,
  deal_title: null,
  currency: 'JOD',
  total_minor: 464000,
  language: 'en',
  valid_until: '2027-01-02',
  ask_signature: false,
  document_id: null,
  created_by_name: 'Amro Saleh',
  sent_at: null,
  rate_minor: 20000,
  rules: { round_to_minor: 5000 },
  tax_category: 'standard',
  tax_bp: 1600,
  tax_over: false,
  tax_rates: TAXES,
  terms: {},
  payment_terms: {},
  notes: '',
  items: [item(foundation, 'found')],
  contracts: [
    {
      key: 3,
      phase_id: null as number | null,
      group_id: 3,
      names: { en: 'Core platform' },
      totals,
      quote_id: null,
      quote_number: null,
      status: 'draft',
      decided_by_name: '',
      decided_at: null,
      decided_online: false,
      decline_reason: '',
      annex_document_id: null,
      delivered_at: null,
    },
  ],
  totals,
  deposit_bp: 5000,
  cost_inputs: { growth_bp: 0, sizes: [] },
  change_of: null,
  running_costs: [],
  cost_plan: [],
  outdated: { rate: false, versions: 0 },
  problems: [],
  ready_to_send: false,
  sent_back: false,
  ...over,
});

const taskaat = { connected: true, project_id: null as string | null, working: false, problem: null as string | null, missing: 0, may_make: true };
const invoice = (id: number, over: Record<string, unknown> = {}) => ({ id, number: null, status: 'draft', total_minor: 232000, paid_minor: 0, currency: 'JOD', issue_date: '2026-12-03', on_delivery: false, ...over });
const workOf = (over: Record<string, unknown> = {}, phase: Record<string, unknown> = {}) => ({
  items: [
    { item_id: 105, option_id: 5, names: { en: 'App foundation' }, phase_id: 70, time_code_id: 9, code: 'prp-0001-found', estimated_minutes: 600, logged_minutes: 0, difference_minutes: -600, finished_at: null, taskaat_task_ref: null },
  ],
  phases: [{ phase_id: 70, delivered_at: null, delivered_by_name: null, invoices: [], ...phase }],
  taskaat,
  estimated_minutes: 600,
  logged_minutes: 0,
  finished: false,
  ...over,
});
const accepted = () => {
  const contract = { ...proposal().contracts[0], key: 70, phase_id: 70, quote_id: 15, status: 'accepted', decided_by_name: 'Emad Nasser', decided_at: '2026-12-03 09:00:00' };
  return proposal({ number: 'PRP-0001', status: 'accepted', items: [item(foundation, 'found', { contract: 70 })], contracts: [contract] });
};

let current = proposal();
let work: Record<string, unknown> = workOf();

beforeEach(() => {
  for (const mock of [GET, POST, PATCH, DELETE, addToast]) mock.mockReset();
  permissions = ['proposals:read', 'proposals:write'];
  current = proposal();
  work = workOf({ items: [], phases: [] });
  push.mockReset();
  GET.mockImplementation(async (path: string) =>
    path === '/api/v1/proposals/{id}' ? ok({ data: current }) : path === '/api/v1/proposals/catalogs/{id}' ? ok({ data: catalog }) : path === '/api/v1/proposals/{id}/hours' ? ok({ data: work }) : ok({ data: [] })
  );
});

async function open() {
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <ProposalPage params={Promise.resolve({ id: '41' })} />
      </Suspense>
    );
  });
}

const click = async (element: HTMLElement) => act(async () => void fireEvent.click(element));

it('works out an unpicked price and the totals the way the server does', () => {
  expect(listPriceMinor(600, 20000, 5000)).toBe(200000);
  expect(listPriceMinor(90, 25000, 5000)).toBe(40000); // 37.500: a tie goes up
  expect(totalRows(totals, 1600).map((r) => r.key)).toEqual(['net', 'tax', 'total']);
  expect(totalRows({ ...totals, reuse_minor: 5000 }, 0).map((r) => r.key)).toEqual(['built_alone', 'reuse', 'net', 'total']);
});

it('adds an option and says what came with it', async () => {
  current = proposal({ items: [] });
  await open();
  POST.mockResolvedValueOnce(
    ok({ data: proposal({ items: [item(foundation, 'found', { added_by_rule: 'requires' }), item(android, 'android')] }), added: ['Android app', 'App foundation'], removed: [] })
  );
  await click(screen.getByTestId('add-android'));

  expect(POST).toHaveBeenCalledWith('/api/v1/proposals/{id}/items', { params: { path: { id: 41 } }, body: { option_id: 6 } });
  expect(screen.getByRole('status')).toHaveTextContent('Also added, because it is needed: App foundation.');
  expect(within(screen.getByTestId('builder-option-found')).getByText('Added because it is needed')).toBeInTheDocument();
  expect(screen.getByTestId('remove-android')).toBeInTheDocument();
});

it('asks before taking out something another option needs', async () => {
  await open();
  DELETE.mockResolvedValueOnce(refused('Needed', 'needed', { needed_by: [{ option_id: 6, names: { en: 'Android app' } }] })).mockResolvedValueOnce(ok({ data: proposal({ items: [] }), added: [], removed: ['App foundation', 'Android app'] }));
  await click(screen.getByTestId('remove-found'));
  expect(await screen.findByText('These need it, so they come out with it: Android app.')).toBeInTheDocument();

  await click(screen.getByRole('button', { name: 'Take them out' }));
  expect(DELETE).toHaveBeenLastCalledWith('/api/v1/proposals/{id}/items/{optionId}', { params: { path: { id: 41, optionId: 5 }, query: { with_dependents: 'true' } } });
  expect(await screen.findByText('Taken out with it: Android app.')).toBeInTheDocument();
});

it('wants a reason when the hours differ', async () => {
  await open();
  await click(screen.getByTestId('hours-found'));
  fireEvent.change(screen.getByLabelText('Hours'), { target: { value: '12' } });
  await click(screen.getByTestId('hours-save'));
  expect(screen.getByText('Write why the hours differ for this customer.')).toBeInTheDocument();
  expect(PATCH).not.toHaveBeenCalled();

  PATCH.mockResolvedValueOnce(ok({ data: proposal({ items: [item(foundation, 'found', { minutes: 720, adjusted: true, adjust_reason: 'Two languages' })] }) }));
  fireEvent.change(screen.getByLabelText('Why'), { target: { value: 'Two languages' } });
  await click(screen.getByTestId('hours-save'));
  expect(PATCH.mock.calls[0][1].body).toEqual({ minutes: 720, adjust_reason: 'Two languages' });
  expect(screen.getByTestId('why-found')).toHaveTextContent('Usually 10 hours. Two languages');
});

it('asks once about old provider prices, then sends and shows the link', async () => {
  await open();
  await click(screen.getByTestId('proposal-send'));
  POST.mockResolvedValueOnce(refused('Some provider prices were checked long ago.', 'stale_prices')).mockResolvedValueOnce(
    ok({ data: proposal({ status: 'sent', number: 'PR-1' }), sent: true, link: 'https://example.test/proposal/abc', document_id: 3, emailed: true })
  );
  await click(screen.getByTestId('proposal-send-confirm'));
  expect(screen.getByTestId('proposal-stale')).toHaveTextContent('more than 90 days ago');
  expect(POST.mock.calls[0][1].body).toEqual({ email: true, confirm_stale: false });

  await click(screen.getByTestId('proposal-send-confirm'));
  expect(POST.mock.calls[1][1].body).toEqual({ email: true, confirm_stale: true });
  await waitFor(() => expect(screen.getByDisplayValue('https://example.test/proposal/abc')).toBeInTheDocument());
});

it('cannot be sent while something is missing, and says what', async () => {
  current = proposal({ problems: [{ code: 'no_rate', message: 'Approve an hourly rate first.' }] });
  await open();
  expect(screen.getByTestId('proposal-send')).toBeDisabled();
  expect(screen.getByTestId('proposal-problems')).toHaveTextContent('Set the hourly rate in the catalog, then use it here.');
});

it('doesn’t pass a total off as one with tax when its tax was archived, and takes another', async () => {
  current = proposal({
    tax_bp: 0,
    tax_over: true,
    tax_rates: TAXES.slice(1),
    totals: { ...totals, tax_minor: 0, total_minor: 400000 },
    problems: [{ code: 'tax_over', message: 'The sales tax of this proposal is archived' }],
  });
  await open();
  expect(screen.getByTestId('proposal-send')).toBeDisabled();
  expect(screen.getByTestId('proposal-problems')).toHaveTextContent('Choose another tax in Details.');
  expect(screen.getByTestId('proposal-tax-over')).toHaveTextContent('No tax is counted here.');
  expect(screen.getByTestId('total-total')).toHaveTextContent('Total without tax');
  expect(screen.getByTestId('proposal-total-bar')).toHaveTextContent('Total without tax');

  PATCH.mockResolvedValue(ok({ data: proposal() }));
  await click(screen.getByTestId('proposal-details'));
  await userEvent.click(screen.getByRole('combobox', { name: 'Sales tax' }));
  expect(screen.getAllByRole('option').map((o) => o.textContent)).toEqual(['Bread · 5%', 'No tax']);
  await userEvent.click(screen.getByRole('option', { name: 'Bread · 5%' }));
  await click(screen.getByTestId('details-save'));
  expect(PATCH.mock.calls[0][1].body).toHaveProperty('tax_category', 'code:bread');
});

it('leaves the tax alone when the details are saved without touching it', async () => {
  await open();
  PATCH.mockResolvedValue(ok({ data: proposal() }));
  await click(screen.getByTestId('proposal-details'));
  expect(screen.getByRole('combobox', { name: 'Sales tax' })).toHaveTextContent('Sales tax 16%');
  await click(screen.getByTestId('details-save'));
  expect(PATCH.mock.calls[0][1].body).not.toHaveProperty('tax_category');
});

it('records a phase signed on paper with its scan', async () => {
  const phase = { ...proposal().contracts[0], phase_id: 70, quote_id: 12, quote_number: 'Q-12', status: 'sent' };
  current = proposal({ status: 'sent', number: 'PR-1', contracts: [phase] });
  await open();
  await click(screen.getByTestId('answer-3'));
  await click(screen.getByTestId('answer-paper'));
  fireEvent.change(screen.getByLabelText('Who signed'), { target: { value: 'Emad Nasser' } });
  await click(screen.getByTestId('phase-answer-save'));
  expect(screen.getByText('Add the scan of the signed copy.')).toBeInTheDocument();

  fireEvent.change(screen.getByLabelText('The signed copy'), { target: { files: [new File(['%PDF-'], 'signed.pdf', { type: 'application/pdf' })] } });
  POST.mockResolvedValueOnce(ok({ data: proposal({ status: 'accepted', contracts: [{ ...phase, status: 'accepted', decided_by_name: 'Emad Nasser', decided_at: '2026-12-03 09:00:00' }] }) }));
  await click(screen.getByTestId('phase-answer-save'));
  const body = POST.mock.calls[0][1].body as FormData;
  expect([POST.mock.calls[0][0], body.get('name'), (body.get('file') as File).name]).toEqual(['/api/v1/proposals/{id}/phases/{phaseId}/paper', 'Emad Nasser', 'signed.pdf']);
  expect(screen.getByTestId('phase-3')).toHaveTextContent('Accepted by Emad Nasser');
});

it('gives read-only people nothing that changes it', async () => {
  permissions = ['proposals:read'];
  await open();
  expect(screen.getByTestId('builder-option-android')).toBeInTheDocument();
  for (const id of ['add-android', 'remove-found', 'hours-found', 'proposal-send', 'proposal-details', 'proposal-withdraw']) {
    expect(screen.queryByTestId(id)).not.toBeInTheDocument();
  }
});

it('makes the invoices of an accepted phase, then marks it as delivered', async () => {
  permissions = ['proposals:read', 'proposals:write', 'quotes:write', 'invoices:write', 'invoices:read'];
  current = accepted();
  work = workOf();
  await open();
  const phase = screen.getByTestId('phase-work-70');
  expect(phase).toHaveTextContent('50% is paid when it is accepted, and the rest when it is delivered.');

  // A refusal is shown in the server's own words.
  POST.mockResolvedValueOnce(refused("This quote is in JOD, but the workspace's books are in USD", 'currency'));
  await click(screen.getByTestId('make-invoices-70'));
  expect(phase).toHaveTextContent('books are in USD');
  work = workOf({}, { invoices: [invoice(81, { number: 'INV-0001', status: 'issued', paid_minor: 232000 }), invoice(82, { on_delivery: true })] });
  POST.mockResolvedValueOnce(ok({ data: {} }));
  await click(screen.getByTestId('make-invoices-70'));
  expect(POST).toHaveBeenCalledWith('/api/v1/sales/quotes/{id}/convert', { params: { path: { id: 15 } }, body: { target: 'invoice' } });
  expect(screen.getByTestId('phase-invoice-81')).toHaveTextContent('INV-0001On accepting');
  expect(screen.getByTestId('phase-invoice-82')).toHaveTextContent('Draft invoiceOn delivery');
  expect(screen.queryByTestId('make-invoices-70')).not.toBeInTheDocument();

  POST.mockResolvedValueOnce(ok({ data: workOf({}, { delivered_at: '2026-12-03 10:00:00', delivered_by_name: 'Amro Saleh' }) }));
  await click(screen.getByTestId('deliver-70'));
  expect(POST).toHaveBeenLastCalledWith('/api/v1/proposals/{id}/phases/{phaseId}/delivered', { params: { path: { id: 41, phaseId: 70 } }, body: { delivered: true } });
  expect(phase).toHaveTextContent('marked by Amro Saleh');

  POST.mockResolvedValueOnce(refused('The invoice for the delivery is no longer a draft. Credit it instead.', 'invoiced'));
  await click(screen.getByTestId('deliver-70'));
  expect(phase).toHaveTextContent('no longer a draft');
});

it('says why the tasks are missing and tries again, then links to the board', async () => {
  current = accepted();
  work = workOf({ taskaat: { ...taskaat, missing: 1, problem: 'Taskaat did not answer.' } });
  await open();
  expect(screen.getByTestId('taskaat-problem')).toHaveTextContent('Taskaat did not answer.');
  POST.mockResolvedValueOnce(ok({ data: workOf({ taskaat: { ...taskaat, project_id: 'p-1' } }) }));
  await click(screen.getByTestId('make-tasks'));
  expect(POST).toHaveBeenCalledWith('/api/v1/proposals/{id}/tasks', { params: { path: { id: 41 } }, body: {} });
  expect(screen.getByTestId('taskaat-board')).toHaveAttribute('href', '/boards/p-1');
  expect(screen.queryByTestId('make-tasks')).not.toBeInTheDocument();
});

it('without Taskaat it says what connecting gives', async () => {
  current = accepted();
  work = workOf({ taskaat: { ...taskaat, connected: false, missing: 1 } });
  await open();
  expect(screen.getByTestId('taskaat-state')).toHaveTextContent('Connect Taskaat and each accepted option gets its own task.');
  expect(screen.queryByTestId('make-tasks')).not.toBeInTheDocument();
});

it('starts a change from an accepted proposal', async () => {
  current = accepted();
  work = workOf();
  await open();
  await click(screen.getByTestId('proposal-change'));
  expect(screen.getByTestId('change-start')).toBeDisabled();
  fireEvent.change(screen.getByLabelText('What it is for'), { target: { value: 'Loyalty points' } });
  POST.mockResolvedValueOnce(ok({ data: proposal({ id: 42 }) }));
  await click(screen.getByTestId('change-start'));
  expect(POST).toHaveBeenCalledWith('/api/v1/proposals', { body: expect.objectContaining({ from_proposal_id: 41, change_request: true, title: 'Loyalty points' }) });
  expect(push).toHaveBeenCalledWith('/sales/proposals/42');
});

it('works out the running costs from what is expected', async () => {
  const cost = {
    price_entry_id: 4, provider: 'Example Mail', items: { en: 'Mail, 500 users' }, unit: 'month', quantity: 1, quantity_notes: [], price_minor: 900, currency: 'USD', free_quantity: null, free_unit: '', intro_months: null,
    renewal_price_minor: null, source_url: '', checked_on: '2026-12-01', stale: false, missing_price: false, provider_quoted: false, options: [], tier_group: 'mail', capacity: 500, capacity_unit: 'users',
    months: Array(24).fill(900), first_24_minor: 21600, yearly_after_minor: 10800, moves: [], too_small: false,
  };
  current = proposal({ running_costs: [cost], cost_plan: [{ currency: 'USD', months: Array(24).fill(900), first_24_minor: 21600, yearly_after_minor: 10800, complete: true }] });
  await open();
  expect(screen.getByTestId('plan-first-USD')).toHaveTextContent('216.00');
  fireEvent.change(screen.getByLabelText('Growth each month, %'), { target: { value: '40' } });
  await click(screen.getByTestId('cost-inputs-save'));
  expect(screen.getByTestId('cost-inputs')).toHaveTextContent('from 0 to 30');
  expect(PATCH).not.toHaveBeenCalled();
  fireEvent.change(screen.getByLabelText('Growth each month, %'), { target: { value: '5' } });
  fireEvent.change(screen.getByLabelText('Expected at the start: users'), { target: { value: '٨٠٠' } });
  PATCH.mockResolvedValueOnce(ok({ data: current }));
  await click(screen.getByTestId('cost-inputs-save'));
  expect(PATCH).toHaveBeenCalledWith('/api/v1/proposals/{id}', { params: { path: { id: 41 } }, body: { cost_inputs: { growth_bp: 500, sizes: [{ unit: 'users', amount: 800 }] } } });
});
