/**
 * WHIT-1983: /register?plan=team, where a plan's button on the website leads,
 * ends on Billing with that plan marked. It never chooses or pays for one.
 */
import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const mockPush = jest.fn();
let mockSearch = '';
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push: mockPush }),
  useSearchParams: () => new URLSearchParams(mockSearch),
}));

const mockGet = jest.fn();
const mockPost = jest.fn();
const mockApiFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...a: unknown[]) => mockGet(...a), POST: (...a: unknown[]) => mockPost(...a) },
  apiFetch: (...a: unknown[]) => mockApiFetch(...a),
}));

let mockSignedIn = false;
const mockIsAuthenticated = () => mockSignedIn;
const mockRefreshAuth = jest.fn(async () => undefined);
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ isAuthenticated: mockIsAuthenticated, isLoading: false, refreshAuth: mockRefreshAuth }),
}));
const mockToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: mockToast }) }));
jest.mock('@/lib/branding-context', () => ({
  useBranding: () => ({ siteName: 'Whity', logoWideUrl: null, logoSquareUrl: null, faviconUrl: null }),
  useHomePath: () => '/dashboard',
}));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => true }) }));
const mockLeave = jest.fn();
const mockWriteTo = jest.fn();
jest.mock('@/lib/external-navigate', () => ({ navigateExternal: (url: string) => mockLeave(url), writeTo: (address: string) => mockWriteTo(address) }));

import RegisterPage from '@/app/register/page';
import { AvailablePlans } from '@/app/(protected)/billing/available-plans';
import { arriveWithSignupPlan, pendingSignupPlan, planFrom, planToChoose, SIGNUP_PLAN_DAYS, signupPlanEntry, signupPlanIsFor } from '@/lib/signup-plan';

const row = (plan_key: string, unit_amount: number, more: object = {}) => ({
  plan_key, name: plan_key, description: null, is_addon: false, is_current: false, unit_amount,
  currency: 'USD', billing_period: 'month', is_per_seat: false, is_per_device: false, entitlements: {}, ...more,
});
const ON_SALE = [
  row('free', 0, { name: 'Free', is_current: true }),
  row('team', 6900, { name: 'Team' }),
  row('business', 19900, { name: 'Business' }),
  row('plugin.salons.monthly', 2100, { is_addon: true }),
];

const NOTHING = { path: null, notHere: null };
/** Signed in to this workspace, which can buy these plans. */
const signedInTo = (workspace: number, plans: object[] = ON_SALE, status = 200, help = '') =>
  mockGet.mockImplementation(async (path: string) => {
    if (path === '/api/v1/me') return { data: { user: { tenant_id: workspace } }, response: new Response(null) };
    if (path === '/api/v1/billing/plans') return { data: { data: plans }, response: new Response(null, { status }) };
    if (path === '/api/v1/settings' && help !== '') return { data: { data: { effective: { support_email: help } } }, response: new Response(null) };

    return { data: undefined, response: new Response(null, { status: 404 }) };
  });

beforeEach(() => {
  window.localStorage.clear();
  window.history.replaceState(null, '', '/');
  jest.clearAllMocks();
  mockGet.mockReset();
  mockPost.mockReset();
  mockApiFetch.mockReset();
  mockSignedIn = false;
  mockSearch = '';
});

describe('the plan in a sign-up link', () => {
  it('reads only a well-formed key', () => {
    expect(planFrom('?plan=team&plugin=salons')).toBe('team');
    expect(planFrom('?plan=../admin')).toBeNull();
    expect(planFrom('?plan=https://example.com')).toBeNull();
    expect(planFrom(`?plan=${'a'.repeat(65)}`)).toBeNull();
    expect(planFrom('?plan=')).toBeNull();
    expect(planFrom('')).toBeNull();
  });

  it('is used only when it is a paid plan on sale that the workspace is not on', () => {
    expect(planToChoose('team', ON_SALE)).toBe('team');
    expect(planToChoose('free', ON_SALE)).toBeNull();
    expect(planToChoose('plugin.salons.monthly', ON_SALE)).toBeNull();
    expect(planToChoose('gold', ON_SALE)).toBeNull();
    expect(planToChoose('team', [row('team', 6900, { is_current: true })])).toBeNull();
    expect(planToChoose(null, ON_SALE)).toBeNull();
  });

  it('opens Billing once, at the first sign-in to the workspace the sign-up created', async () => {
    arriveWithSignupPlan('?plan=team');
    signupPlanIsFor(9);

    signedInTo(4);
    await expect(signupPlanEntry()).resolves.toEqual(NOTHING);
    signedInTo(9);
    await expect(signupPlanEntry()).resolves.toEqual({ path: '/billing?plan=team', notHere: null });
    await expect(signupPlanEntry()).resolves.toEqual(NOTHING);
    expect(mockPost).not.toHaveBeenCalled();
  });

  it('is dropped in silence when it is unknown, the list is refused, or the server does not answer', async () => {
    for (const [plan, prepare] of [
      ['gold', () => signedInTo(9)],
      ['free', () => signedInTo(9)],
      ['team', () => signedInTo(9, [row('team', 6900, { is_current: true })])],
      ['team', () => signedInTo(9, ON_SALE, 403)],
      ['team', () => mockGet.mockRejectedValue(new Error('offline'))],
    ] as const) {
      arriveWithSignupPlan(`?plan=${plan}`);
      prepare();
      await expect(signupPlanEntry({ here: true })).resolves.toEqual(NOTHING);
    }
  });

  it('asks the server nothing without one, and forgets one after a week', async () => {
    await expect(signupPlanEntry({ here: true })).resolves.toEqual(NOTHING);
    arriveWithSignupPlan('?plan=team', Date.now() - (SIGNUP_PLAN_DAYS * 86_400_000 + 1000));
    await expect(signupPlanEntry({ here: true })).resolves.toEqual(NOTHING);
    expect(mockGet).not.toHaveBeenCalled();
  });

  it('is replaced by a newer link, and kept by an address without one', () => {
    arriveWithSignupPlan('?plan=team');
    arriveWithSignupPlan('');
    expect(pendingSignupPlan()?.plan).toBe('team');
    arriveWithSignupPlan('?plan=business');
    expect(pendingSignupPlan()?.plan).toBe('business');
    arriveWithSignupPlan('?plan=../x');
    expect(pendingSignupPlan()).toBeNull();
  });
});

describe('signing up from a plan link', () => {
  const signUp = async (answer: object) => {
    window.history.replaceState(null, '', '/register?plan=team');
    mockApiFetch.mockResolvedValue(new Response(JSON.stringify({ data: { tenant_id: 9, ...answer } }), { status: 201 }));
    mockPost.mockResolvedValue({ response: new Response(null) });
    render(<RegisterPage />);
    await waitFor(() => expect(pendingSignupPlan()?.plan).toBe('team'));
    fireEvent.change(screen.getByPlaceholderText('Acme Inc'), { target: { value: 'Example Bakery' } });
    fireEvent.change(screen.getByPlaceholderText('you@example.com'), { target: { value: 'owner@example.test' } });
    fireEvent.change(screen.getByPlaceholderText(/At least .* characters/i), { target: { value: 'a-strong-password' } });
    fireEvent.click(screen.getByRole('button', { name: /create workspace/i }));
  };

  it('goes to Billing with the plan marked, and starts no checkout', async () => {
    signedInTo(9);
    await signUp({});
    await waitFor(() => expect(mockPush).toHaveBeenCalledWith('/billing?plan=team'));
    expect(mockPush).toHaveBeenCalledTimes(1);
    expect(mockPost.mock.calls.map(([path]) => path)).toEqual(['/api/v1/login']);
    // The server is not told a plan: the workspace starts on the default one.
    expect(JSON.parse(mockApiFetch.mock.calls[0][1].body)).not.toHaveProperty('plan');
  });

  it('keeps the plan for that workspace while the address is being confirmed', async () => {
    signedInTo(9);
    await signUp({ verification_required: true });
    await waitFor(() => expect(pendingSignupPlan()?.workspace).toBe(9));
    expect(mockPush).not.toHaveBeenCalled();
    await expect(signupPlanEntry()).resolves.toEqual({ path: '/billing?plan=team', notHere: null });
  });

  it('opens Billing for somebody already signed in', async () => {
    mockSignedIn = true;
    signedInTo(4);
    window.history.replaceState(null, '', '/register?plan=business');
    render(<RegisterPage />);
    await waitFor(() => expect(mockPush).toHaveBeenCalledWith('/billing?plan=business'));
    expect(mockPush).toHaveBeenCalledTimes(1);
  });
});

describe('a picked plan that can’t be bought here', () => {
  const FREE_ONLY = [row('free', 0, { name: 'Free', is_current: true })];

  const arrive = async (link: string) => {
    mockSignedIn = true;
    window.history.replaceState(null, '', link);
    render(<RegisterPage />);
    await waitFor(() => expect(mockPush).toHaveBeenCalledWith('/dashboard'));
  };

  it('is said once, stays a good while, and offers the address for help', async () => {
    signedInTo(9, FREE_ONLY, 200, 'help@example.test');
    await arrive('/register?plan=business');
    expect(mockToast).toHaveBeenCalledTimes(1);
    const [said, kind, stays, action] = mockToast.mock.calls[0];
    expect([said, kind, stays]).toEqual(['You picked Business. It can’t be bought here yet. You are on Free.', 'info', 20_000]);
    expect(action.label).toBe('Contact us');
    action.onClick();
    expect(mockWriteTo).toHaveBeenCalledWith('help@example.test');
    await expect(signupPlanEntry({ here: true })).resolves.toEqual(NOTHING);
  });

  it('offers no contact without an address, and names no plan the server did not', async () => {
    signedInTo(9, []);
    await arrive('/register?plan=team');
    expect(mockToast.mock.calls).toEqual([['You picked Team. It can’t be bought here yet.', 'info', 20_000, undefined]]);
  });

  it.each(['gold', 'free', '%3Cb%3Eteam', 'plugin.salons.monthly'])('says nothing for "%s"', async (plan) => {
    signedInTo(9, FREE_ONLY);
    await arrive(`/register?plan=${plan}`);
    expect(mockToast).not.toHaveBeenCalled();
  });
});

describe('Billing with a picked plan', () => {
  it('marks it, charges nothing by itself, and offers to stay on Free', async () => {
    mockSearch = 'plan=team';
    signedInTo(9);
    render(<AvailablePlans kind="tier" />);

    expect(await screen.findByTestId('chosen-plan')).toHaveTextContent('You picked Team. Nothing is charged until you choose it here and pay.');
    expect(screen.getByTestId('plan-card-team')).toHaveTextContent('Your pick');
    expect(screen.getByTestId('plan-card-business')).not.toHaveTextContent('Your pick');
    expect(mockPost).not.toHaveBeenCalled();

    fireEvent.click(screen.getByRole('button', { name: 'Stay on Free' }));
    await waitFor(() => expect(mockPush).toHaveBeenCalledWith('/dashboard'));
    expect(mockPost).not.toHaveBeenCalled();
  });

  it('starts the checkout only when they press the plan', async () => {
    mockSearch = 'plan=team';
    signedInTo(9);
    mockPost.mockResolvedValue({ data: { data: { url: 'https://pay.example.test/1' } }, response: new Response(null) });
    render(<AvailablePlans kind="tier" />);
    fireEvent.click(await screen.findByTestId('subscribe-team'));
    await waitFor(() => expect(mockLeave).toHaveBeenCalledWith('https://pay.example.test/1'));
    expect(mockPost).toHaveBeenCalledWith('/api/v1/billing/checkout', { body: { plan_key: 'team', billing_period: 'month' } });
  });

  it.each(['plan=gold', 'plan=free', 'plan=plugin.salons.monthly', ''])('looks as it always did for "%s"', async (search) => {
    mockSearch = search;
    signedInTo(9);
    render(<AvailablePlans kind="tier" />);
    expect(await screen.findByTestId('subscribe-team')).toBeInTheDocument();
    expect(screen.queryByTestId('chosen-plan')).toBeNull();
    expect(screen.queryByText('Your pick')).toBeNull();
  });
});
