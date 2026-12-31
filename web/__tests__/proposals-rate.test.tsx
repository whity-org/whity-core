/**
 * The hourly rate's page, Calibration and logged hours (WHIT-1485, design
 * section 44 §7, §8): the rate shows each step and approves what was looked
 * at, ticks and the margin are kept, an estimate stands in for few hours, a
 * suggested rate waits for a person, the books are needed to see any of it,
 * and better usual hours are a person's decision.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { proposalsInboxHref } from '@/lib/proposals/api';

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
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...a: unknown[]) => GET(...a), POST: (...a: unknown[]) => POST(...a), PATCH: (...a: unknown[]) => PATCH(...a) },
}));

import HourlyRatePage from '@/app/(protected)/sales/settings/rates/[catalogId]/page';
import CalibrationPage from '@/app/(protected)/sales/proposals/calibration/page';
import { useProposalWork } from '@/components/proposals/phase-work';
import { ProjectHours } from '@/components/proposals/project-hours';

const ok = (data: unknown, status = 200) => ({ data: { data }, error: undefined, response: new Response(null, { status }) });
const refused = (message: string, code: string) => ({ data: undefined, error: { error: message, details: { code } }, response: new Response(null, { status: 409 }) });

const rate = (over: Record<string, unknown> = {}) => ({
  id: 7,
  catalog_id: 2,
  rate_minor: 30000,
  currency: 'JOD',
  status: 'approved',
  note: '',
  approved_by_name: 'Amro Saleh',
  approved_at: '2026-07-01 08:00:00',
  worked_out: false,
  estimated: false,
  period_from: null,
  period_to: null,
  ...over,
});
const working = (over: Record<string, unknown> = {}) => ({
  catalog_id: 2,
  currency: 'JOD',
  books_currency: 'JOD',
  period_from: '2026-07-01',
  period_to: '2026-12-31',
  accounts: [
    { account_id: 61, code: '6100', name: 'Salaries', names: { en: 'Salaries' }, kind: 'running_costs', amount_minor: 9000000, included: true },
    { account_id: 51, code: '5100', name: 'Cost of goods sold', names: {}, kind: 'cost_of_sales', amount_minor: 400000, included: false },
  ],
  costs_minor: 10800000,
  people: [
    { profile_id: 1, name: 'Ahmad Khalil', billable_minutes: 18000 },
    { profile_id: 2, name: 'Ibrahim Mansour', billable_minutes: 14400 },
  ],
  logged_minutes: 32400,
  few_hours: false,
  estimate: null,
  billable_minutes: 32400,
  margin_bp: 4000,
  markup_bp: 6667,
  step_minor: 500,
  cost_per_hour_minor: 20000,
  before_rounding_minor: 33334,
  rate_minor: 33500,
  problems: [],
  ...over,
});

let work = working();
let rates: Record<string, unknown> = {};
let calibration: unknown[] = [];

beforeEach(() => {
  for (const mock of [GET, POST, PATCH, addToast]) mock.mockReset();
  permissions = ['proposals:read', 'proposals:write', 'proposals:rates', 'accounting:read'];
  work = working();
  rates = { current: rate(), proposed: null, history: [rate()] };
  calibration = [];
  GET.mockImplementation(async (path: string) => {
    if (path === '/api/v1/proposals/catalogs/{id}') return ok({ id: 2, name: 'Apps', names: { en: 'Apps' }, currency: 'JOD', groups: [], options: [], templates: [] });
    if (path === '/api/v1/proposals/catalogs/{id}/rate') return ok(rates);
    if (path === '/api/v1/proposals/catalogs/{id}/rate/working') return ok(work);
    if (path === '/api/v1/proposals/calibration') return ok(calibration);
    return ok([]);
  });
  PATCH.mockResolvedValue(ok({}));
});

async function open() {
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <HourlyRatePage params={Promise.resolve({ catalogId: '2' })} />
      </Suspense>
    );
  });
}
const click = async (element: HTMLElement) => act(async () => void fireEvent.click(element));
const worked = () => GET.mock.calls.filter(([path]) => path === '/api/v1/proposals/catalogs/{id}/rate/working');

it('shows every step and approves the rate that was looked at', async () => {
  await open();
  const steps = within(screen.getByTestId('rate-steps'));
  for (const figure of [/10,800\.000/, /20\.000/, /33\.334/, /33\.500/]) expect(steps.getByText(figure)).toBeInTheDocument();
  expect(steps.getByText('540')).toBeInTheDocument();
  expect(steps.getByText('With a 40% margin')).toBeInTheDocument();
  expect(screen.getByText('The share of the price that is profit. 40% of the price is 66.7% on top of the cost.')).toBeInTheDocument();
  expect(within(screen.getByTestId('rate-people')).getByText('Ahmad Khalil')).toBeInTheDocument();

  POST.mockResolvedValueOnce(ok(rate({ id: 8, rate_minor: 33500 }), 201));
  await click(screen.getByTestId('rate-approve'));
  expect(POST).toHaveBeenCalledWith('/api/v1/proposals/catalogs/{id}/rate/working', { params: { path: { id: 2 } }, body: { rate_minor: 33500, from: '2026-07', to: '2026-12', note: '' } });
  expect(addToast).toHaveBeenCalledWith('Approved. New proposals use it.', 'success');
});

it('says so when the figures moved, and works them out again', async () => {
  await open();
  const before = worked().length;
  POST.mockResolvedValueOnce(refused('The costs or the hours changed since you looked. Look at the rate again.', 'changed'));
  await click(screen.getByTestId('rate-approve'));
  expect(screen.getByText('The numbers changed since you looked. Load the page again and look at them.')).toBeInTheDocument();
  expect(worked()).toHaveLength(before + 1);
});

it('keeps ticks and the margin, and won’t approve a margin that isn’t in the figures yet', async () => {
  await open();
  await click(screen.getByRole('checkbox', { name: /Salaries/ }));
  expect(PATCH).toHaveBeenCalledWith('/api/v1/proposals/catalogs/{id}/rate/setup', { params: { path: { id: 2 } }, body: { accounts: { '61': false } } });

  const margin = screen.getByLabelText('Margin, %');
  fireEvent.change(margin, { target: { value: '45' } });
  expect(screen.getByTestId('rate-approve')).toBeDisabled();
  work = working({ margin_bp: 4500 });
  await act(async () => void fireEvent.blur(margin));
  expect(PATCH).toHaveBeenLastCalledWith('/api/v1/proposals/catalogs/{id}/rate/setup', { params: { path: { id: 2 } }, body: { margin_bp: 4500 } });
  await waitFor(() => expect(screen.getByTestId('rate-approve')).toBeEnabled());

  fireEvent.change(margin, { target: { value: '99' } });
  await act(async () => void fireEvent.blur(margin));
  expect(screen.getByText('Type a margin from 0 to 95.')).toBeInTheDocument();
  expect(PATCH).toHaveBeenCalledTimes(2);
});

it('takes a typed estimate when few hours were logged', async () => {
  work = working({ logged_minutes: 1200, billable_minutes: 1200, few_hours: true });
  await open();
  expect(screen.getByTestId('rate-few-hours')).toHaveTextContent('Only 20 billable hours were logged, under 100.');
  await click(screen.getByTestId('rate-estimate'));
  await click(screen.getByTestId('estimate-use'));
  expect(screen.getByText(/Fill in all four with whole numbers/)).toBeInTheDocument();

  fireEvent.change(screen.getByLabelText('People who work for customers'), { target: { value: '2' } });
  fireEvent.change(screen.getByLabelText('Hours each works in a week'), { target: { value: '٤٠' } });
  fireEvent.change(screen.getByLabelText('Time customers pay for, %'), { target: { value: '60' } });
  const estimate = { people: 2, hours_a_week: 40, weeks: 26, billable_share_bp: 6000 };
  work = working({ estimate: { ...estimate, minutes: 74880 }, billable_minutes: 74880 });
  await click(screen.getByTestId('estimate-use'));
  expect(worked().at(-1)?.[1]).toEqual({ params: { path: { id: 2 }, query: { from: '2026-07', to: '2026-12', ...estimate } } });
  expect(await screen.findByText('People: 2. Hours a week: 40. Weeks: 26. Paid for by customers: 60%.')).toBeInTheDocument();

  POST.mockResolvedValueOnce(ok(rate(), 201));
  await click(screen.getByTestId('rate-approve'));
  expect(POST.mock.calls[0][1].body.estimate).toEqual(estimate);
});

it('says what is missing and offers nothing to approve', async () => {
  work = working({ rate_minor: null, books_currency: 'USD', margin_bp: null, markup_bp: null, cost_per_hour_minor: null, before_rounding_minor: null, problems: ['other_currency', 'no_margin'] });
  await open();
  expect(screen.getByTestId('rate-missing')).toHaveTextContent('Your books are in USD and this catalog is in JOD');
  expect(screen.getByTestId('rate-missing')).toHaveTextContent('Type the margin you want.');
  expect(screen.queryByTestId('rate-approve')).not.toBeInTheDocument();
});

it('a suggested rate waits for a person', async () => {
  rates = { current: rate(), proposed: rate({ id: 9, rate_minor: 33500, status: 'proposed', approved_by_name: null, approved_at: null, worked_out: true, period_from: '2026-07-01', period_to: '2026-12-31' }), history: [rate()] };
  await open();
  const card = within(screen.getByTestId('suggested-rate'));
  expect(card.getByText(/From the costs and hours of July 2026 to December 2026\./)).toBeInTheDocument();
  POST.mockResolvedValueOnce(ok({ dismissed: true }));
  rates = { current: rate(), proposed: null, history: [rate()] };
  await click(card.getByTestId('suggested-rate-dismiss'));
  expect(POST).toHaveBeenCalledWith('/api/v1/proposals/rates/{id}/dismiss', { params: { path: { id: 9 } }, body: {} });
  await waitFor(() => expect(screen.queryByTestId('suggested-rate')).not.toBeInTheDocument());
});

it('without the books nothing about the working is asked for', async () => {
  permissions = ['proposals:read', 'proposals:rates'];
  await open();
  expect(GET).not.toHaveBeenCalled();
  expect(screen.queryByTestId('rate-steps')).not.toBeInTheDocument();
});

const option = (over: Record<string, unknown> = {}) => ({
  option_id: 6,
  catalog_id: 2,
  key: 'android',
  version_id: 12,
  names: { en: 'Android app' },
  default_minutes: 1800,
  finished_count: 3,
  median_minutes: 2700,
  lowest_minutes: 2400,
  highest_minutes: 3000,
  overrun_bp: 5000,
  suggested_minutes: 2700,
  items: [{ item_id: 1, proposal_id: 41, number: 'PRP-0001', title: 'Ordering app', contact_name: 'Emad Nasser', estimated_minutes: 1800, logged_minutes: 2700, finished_at: '2026-11-20 10:00:00' }],
  ...over,
});

it('suggests better usual hours, and a person decides', async () => {
  calibration = [option()];
  await act(async () => void render(<CalibrationPage />));
  expect(screen.getByText('It usually takes 50% more than estimated.')).toBeInTheDocument();
  expect(screen.getByTestId('calibration-suggested-6')).toHaveTextContent('Suggested: 45 hours for new proposals.');

  POST.mockResolvedValueOnce(refused('This option has a draft with other changes. Publish or discard it first.', 'has_draft'));
  await click(screen.getByTestId('calibration-accept-6'));
  expect(POST).toHaveBeenLastCalledWith('/api/v1/proposals/calibration/{id}/accept', { params: { path: { id: 6 } }, body: { minutes: 2700 } });
  expect(screen.getByText('This option has a draft with other changes. Publish or discard it first.')).toBeInTheDocument();

  POST.mockResolvedValueOnce(ok({ dismissed: true }));
  calibration = [option({ suggested_minutes: null })];
  await click(screen.getByTestId('calibration-dismiss-6'));
  await waitFor(() => expect(screen.queryByTestId('calibration-suggested-6')).not.toBeInTheDocument());
});

it('only people who decide rates get the buttons', async () => {
  permissions = ['proposals:read'];
  calibration = [option()];
  await act(async () => void render(<CalibrationPage />));
  expect(screen.getByTestId('calibration-suggested-6')).toBeInTheDocument();
  expect(screen.queryByTestId('calibration-accept-6')).not.toBeInTheDocument();
});

it('compares logged with estimated hours and marks an option as finished', async () => {
  const row = (over: Record<string, unknown> = {}) => ({
    item_id: 3,
    option_id: 6,
    names: { en: 'Android app' },
    phase_id: 1,
    time_code_id: 9,
    code: 'prp-0001-android',
    estimated_minutes: 1800,
    logged_minutes: 2400,
    difference_minutes: 600,
    finished_at: null,
    ...over,
  });
  const taskaat = { connected: true, project_id: null, working: false, problem: null, missing: 0, may_make: false };
  GET.mockResolvedValue(ok({ items: [row()], phases: [], taskaat, estimated_minutes: 1800, logged_minutes: 2400, finished: false }));
  const Hours = () => <ProjectHours proposalId={41} work={useProposalWork(41, true)} canWrite />;
  await act(async () => void render(<Hours />));
  expect(screen.getByTestId('project-hours-3')).toHaveTextContent('prp-0001-android');
  expect(screen.getByTestId('project-hours-3')).not.toHaveTextContent('over');

  PATCH.mockResolvedValueOnce(ok({ items: [row({ finished_at: '2026-12-03 10:00:00' })], phases: [], taskaat, estimated_minutes: 1800, logged_minutes: 2400, finished: true }));
  await click(screen.getByTestId('finish-3'));
  expect(PATCH).toHaveBeenCalledWith('/api/v1/proposals/{id}/hours/{itemId}', { params: { path: { id: 41, itemId: 3 } }, body: { finished: true } });
  expect(screen.getByTestId('project-hours-3')).toHaveTextContent('10 over');
  expect(screen.getByTestId('finish-3')).toHaveTextContent('Open again');
});

it('Waiting for you opens the page where each is decided', () => {
  expect(proposalsInboxHref({ resource_type: 'proposal_rate', meta: { catalog_id: 2 } })).toBe('/sales/settings/rates/2');
  expect(proposalsInboxHref({ resource_type: 'proposal_option' })).toBe('/sales/proposals/calibration');
  expect(proposalsInboxHref({ resource_type: 'contact', meta: { catalog_id: 2 } })).toBeNull();
});
