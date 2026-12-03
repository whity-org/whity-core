/**
 * The customer's proposal page (WHIT-1482, design section 44 §10): with no
 * sign-in they read each phase and accept or decline it on its own, with a
 * name, a tick and, when asked, a drawn signature; it starts in the proposal's
 * language; a link that opens nothing says what to do, never "error"; and the
 * QR's page shows the scope with no prices and no customer.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, within } from '@testing-library/react';

// The shell (logo, language switcher) is the booking page's, tested there.
jest.mock('@/components/auth/public-shell', () => ({ PublicShell: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
let user: { id: number } | null = null;
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user, isLoading: false }) }));
const setLanguage = jest.fn(async () => undefined);
jest.mock('@whity/features/i18n', () => ({
  ...jest.requireActual('@whity/features/i18n'),
  useCurrentLanguage: () => ({ currentLanguage: 'en', availableLanguages: [], isLoading: false, error: null, setLanguage }),
}));

const GET = jest.fn();
const POST = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { GET: (...a: unknown[]) => GET(...a), POST: (...a: unknown[]) => POST(...a) } }));

jest.mock('@/components/lazy-heavy', () => ({ Chart: (p: { 'aria-label': string }) => <div role="img" aria-label={p['aria-label']} /> }));

import PublicProposalPage from '@/app/proposal/[token]/page';
import PublicProposalScopePage from '@/app/proposal-scope/[token]/page';

const TOKEN = 'ab'.repeat(32);
const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });
const total = (minor: number) => [{ key: 'total', en: 'Total with tax', ar: 'الإجمالي مع الضريبة', minor }];
const option = (name: string, over: Record<string, unknown> = {}) => ({
  names: { en: name },
  summary: {},
  includes: { en: 'Sign-in' },
  excludes: { en: 'Writing your content' },
  limits: {},
  minutes: 600,
  list_price_minor: 200000,
  reuse_minor: 0,
  credit_minor: 0,
  price_minor: 200000,
  ...over,
});
const phase = (id: number, name: string, over: Record<string, unknown> = {}) => ({
  id,
  names: { en: name },
  status: 'sent',
  totals: total(232000),
  options: [option(`${name} option`)],
  decided_by_name: '',
  decided_at: null,
  ...over,
});
const proposal = (over: Record<string, unknown> = {}) => ({
  number: 'PRP-0001',
  title: 'Ordering app',
  status: 'sent',
  language: 'en',
  sent_at: '2026-12-03 08:00:00',
  customer: 'Example Bakery',
  contact_name: 'Emad Nasser',
  currency: 'JOD',
  valid_until: '2026-12-12',
  ask_signature: false,
  phases: [phase(70, 'Core platform'), phase(71, 'Ordering')],
  totals: total(464000),
  running_costs: [{ provider: 'Hostinger', items: { en: 'Server' }, price: { en: '$12.99 a month', ar: '' }, source_url: 'https://example.com', checked_on: '2026-12-01', moves: [{ month: 7, items: { en: 'Larger server' } }] }],
  cost_plan: [{ currency: 'USD', months: Array.from({ length: 24 }, (_, i) => (i < 6 ? 1299 : 2599)), first_24_minor: 54576, yearly_after_minor: 31188, complete: false }],
  terms: [{ en: 'Each phase is its own contract.', ar: '' }],
  has_pdf: true,
  workspace: { name: 'Example Studio', brand: null },
  ...over,
});

async function open(Page: typeof PublicProposalPage, token = TOKEN) {
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <Page params={Promise.resolve({ token })} />
      </Suspense>
    );
  });
}
const click = async (element: HTMLElement) => act(async () => void fireEvent.click(element));

beforeEach(() => {
  GET.mockReset();
  POST.mockReset();
  setLanguage.mockClear();
  user = null;
  window.localStorage.clear();
});

it('accepts one phase with a name and a tick, and leaves the next one open', async () => {
  GET.mockResolvedValue(ok({ data: proposal() }));
  const answered = proposal({ phases: [phase(70, 'Core platform', { status: 'accepted', decided_by_name: 'Emad Nasser', decided_at: '2026-12-03 09:00:00' }), phase(71, 'Ordering')] });
  POST.mockResolvedValue(ok({ data: { ...answered, workspace: undefined } }));
  await open(PublicProposalPage);
  expect(screen.getByText('PRP-0001')).toBeInTheDocument();
  expect(screen.getByTestId('proposal-pdf')).toHaveAttribute('href', `/api/v1/public/proposals/${TOKEN}/pdf`);

  await click(screen.getByTestId('accept-70'));
  await click(screen.getByTestId('answer-send-70'));
  expect(screen.getByText('Type your name to accept.')).toBeInTheDocument();
  fireEvent.change(screen.getByLabelText('Your name'), { target: { value: 'Emad Nasser' } });
  await click(screen.getByTestId('answer-send-70'));
  expect(screen.getByText('Tick the box to accept.')).toBeInTheDocument();
  expect(POST).not.toHaveBeenCalled();

  expect(screen.getByText('I accept "Core platform", its scope in Annex A and its terms.')).toBeInTheDocument();
  await click(screen.getByTestId('agree-70'));
  await click(screen.getByTestId('answer-send-70'));
  expect(POST).toHaveBeenCalledWith('/api/v1/public/proposals/{token}/phases/{phaseId}/accept', {
    params: { path: { token: TOKEN, phaseId: 70 } },
    body: { name: 'Emad Nasser', agreed: true, language: 'en' },
  });
  expect(within(screen.getByTestId('phase-70')).getByRole('status')).toHaveTextContent('Accepted by Emad Nasser');
  expect(screen.getByTestId('accept-71')).toBeInTheDocument();
});

it('asks for a drawn signature when the workspace wants one', async () => {
  GET.mockResolvedValue(ok({ data: proposal({ ask_signature: true, phases: [phase(70, '')] }) }));
  await open(PublicProposalPage);
  await click(screen.getByRole('button', { name: 'Accept the proposal' }));
  expect(screen.getByTestId('signature-pad')).toBeInTheDocument();
  fireEvent.change(screen.getByLabelText('Your name'), { target: { value: 'Emad Nasser' } });
  await click(screen.getByTestId('agree-70'));
  await click(screen.getByTestId('answer-send-70'));
  expect(screen.getByText('Draw your signature in the box.')).toBeInTheDocument();
  expect(POST).not.toHaveBeenCalled();
});

it('declines with an optional reason, and says when a phase was answered meanwhile', async () => {
  GET.mockResolvedValue(ok({ data: proposal() }));
  POST.mockResolvedValue({ data: undefined, error: { error: 'Already answered' }, response: new Response(null, { status: 409 }) });
  await open(PublicProposalPage);
  await click(screen.getByTestId('decline-71'));
  fireEvent.change(screen.getByLabelText(/Why, if you/), { target: { value: 'Later this year' } });
  await click(screen.getByTestId('answer-send-71'));
  expect(POST).toHaveBeenCalledWith('/api/v1/public/proposals/{token}/phases/{phaseId}/decline', {
    params: { path: { token: TOKEN, phaseId: 71 } },
    body: { name: '', reason: 'Later this year' },
  });
  expect(screen.getByText(/can’t be answered any more/)).toBeInTheDocument();
});

it('starts in the proposal’s language, only for a visitor who never chose one', async () => {
  GET.mockResolvedValue(ok({ data: proposal({ language: 'ar' }) }));
  await open(PublicProposalPage);
  expect(setLanguage).toHaveBeenCalledWith('ar');
});

it.each([
  ['chose a language', () => window.localStorage.setItem('i18n_language', 'en')],
  ['is signed in', () => void (user = { id: 1 })],
])('keeps the language of someone who %s', async (_who, arrange) => {
  arrange();
  GET.mockResolvedValue(ok({ data: proposal({ language: 'ar' }) }));
  await open(PublicProposalPage);
  expect(setLanguage).not.toHaveBeenCalled();
});

it.each([
  [404, 'This link doesn’t open a proposal'],
  [429, 'Too many tries from here'],
  [500, 'The proposal didn’t open'],
])('says what to do when the link answers %i', async (status, title) => {
  GET.mockResolvedValue({ data: undefined, error: {}, response: new Response(null, { status }) });
  await open(PublicProposalPage);
  expect(screen.getByRole('heading', { name: title })).toBeInTheDocument();
  expect(screen.queryByText(/error/i)).not.toBeInTheDocument();
});

it('shows the whole scope, with no prices and nothing to answer', async () => {
  const { number, title, status, language, sent_at, workspace } = proposal();
  GET.mockResolvedValue(ok({ data: { number, title, status, language, sent_at, workspace, phases: [{ id: 70, names: { en: 'Core platform' }, options: [option('App foundation')] }] } }));
  await open(PublicProposalScopePage);
  expect(GET).toHaveBeenCalledWith('/api/v1/public/proposal-scopes/{token}', { params: { path: { token: TOKEN } } });
  expect(screen.getByTestId('scope-70')).toHaveTextContent('App foundation');
  expect(screen.getByText('Writing your content')).toBeInTheDocument();
  expect(screen.queryByText(/JOD/)).not.toBeInTheDocument();
  expect(screen.queryByRole('button')).not.toBeInTheDocument();
});

it('shows what the providers charge over two years, and which prices are not in it', async () => {
  GET.mockResolvedValue(ok({ data: proposal() }));
  await open(PublicProposalPage);
  expect(screen.getByTestId('plan-first-USD')).toHaveTextContent('545.76');
  expect(screen.getByRole('img', { name: /each month, USD/ })).toBeInTheDocument();
  expect(screen.getByTestId('cost-moves')).toHaveTextContent('Month 7: moves to a larger size, Larger server · Hostinger');
  expect(screen.getByTestId('cost-plan')).toHaveTextContent('Without the prices that are not known yet');
  await click(screen.getByRole('button', { name: 'Month by month' }));
  expect(within(screen.getByTestId('plan-months-USD')).getAllByRole('listitem')).toHaveLength(24);
});
