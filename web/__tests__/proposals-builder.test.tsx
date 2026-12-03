/**
 * Building and sending a proposal on the web (WHIT-1481, design section 44
 * §5, §10): picking an option says what came with it, taking out something
 * needed asks first, changed hours need a reason, old provider prices ask
 * once before sending, a sent proposal records each phase's answer, and
 * read-only people get no button that changes anything.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { listPriceMinor, totalRows } from '@/lib/proposals/documents';

jest.mock('next/navigation', () => ({
  useRouter: () => ({ push: jest.fn(), replace: jest.fn() }),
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
  tax_bp: 1600,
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
    },
  ],
  totals,
  running_costs: [],
  outdated: { rate: false, versions: 0 },
  problems: [],
  ready_to_send: false,
  sent_back: false,
  ...over,
});

let current = proposal();

beforeEach(() => {
  for (const mock of [GET, POST, PATCH, DELETE, addToast]) mock.mockReset();
  permissions = ['proposals:read', 'proposals:write'];
  current = proposal();
  GET.mockImplementation(async (path: string) =>
    path === '/api/v1/proposals/{id}' ? ok({ data: current }) : path === '/api/v1/proposals/catalogs/{id}' ? ok({ data: catalog }) : path === '/api/v1/proposals/{id}/hours' ? ok({ data: { items: [], estimated_minutes: 0, logged_minutes: 0, finished: false } }) : ok({ data: [] })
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
