/**
 * The customer's Rewards page (WHIT-1522, design 45 §11, MK.29): what they have,
 * the code for the counter, what is next and what is ready; Join for a programme
 * they aren't in; plain words when there is nothing or joining is closed.
 */

import React from 'react';
import { act, fireEvent, render, screen } from '@testing-library/react';

const GET = jest.fn();
const POST = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { GET: (...a: unknown[]) => GET(...a), POST: (...a: unknown[]) => POST(...a) } }));
const reload = jest.fn();
jest.mock('@/lib/customer-area', () => ({ ...jest.requireActual('@/lib/customer-area'), useCustomerArea: () => ({ handle: 'example-bakery', reload }) }));

const go = jest.fn();
jest.mock('@/lib/external-navigate', () => ({ navigateExternal: (url: string) => go(url) }));

import CustomerLoyalty from '@/app/w/[handle]/loyalty/page';

const ok = (data: unknown) => ({ data: { data }, error: undefined, response: new Response() });
const account = { code: 'EWMYJYQ9', balance: 7, lifetime: 7, tier: null, next_tier: null, expires_next: null, entries: [{ id: 1, kind: 'earn', points: 7, at: '2026-12-04T09:00:00Z', reward_names: null, reversed: false }] };
const program = (over: Record<string, unknown> = {}) => ({
  id: 1, kind: 'stamps', status: 'live', names: { en: 'Coffee card' }, descriptions: null, earn: null, account,
  rewards: [{ id: 4, names: { en: 'A biscuit' }, cost: 3, ready: true }, { id: 5, names: { en: 'A free coffee' }, cost: 9, ready: false }], ...over,
});
const open = async (programs: unknown[], wallets: string[] = []) => {
  GET.mockResolvedValue(ok({ programs, wallets }));
  await act(async () => void render(<CustomerLoyalty />));
};

beforeEach(() => jest.clearAllMocks());

it('shows what they have, the code, what is next and what is ready', async () => {
  await open([program()]);
  expect(screen.getByTestId('customer-loyalty-balance')).toHaveTextContent('7 stamps');
  expect(screen.getByTestId('customer-loyalty-code')).toHaveTextContent('EWMYJYQ9');
  expect(screen.getByText('2 stamps to go for A free coffee')).toBeInTheDocument();
  const [biscuit, coffee] = screen.getAllByTestId('customer-loyalty-reward');
  expect(biscuit).toHaveTextContent('Ready');
  expect(coffee).toHaveTextContent('9 stamps');
  expect(screen.queryByTestId('customer-loyalty-join')).not.toBeInTheDocument();
});

it('joins a programme in one tap and then shows its code', async () => {
  await open([program({ account: null })]);
  POST.mockResolvedValue(ok({ programs: [program()] }));
  await act(async () => void fireEvent.click(screen.getByTestId('customer-loyalty-join')));
  expect(POST).toHaveBeenCalledWith('/api/v1/customer-area/{handle}/loyalty/{id}/join', expect.objectContaining({ params: { path: { handle: 'example-bakery', id: 1 } } }));
  expect(screen.getByTestId('customer-loyalty-code')).toHaveTextContent('EWMYJYQ9');
  expect(reload).toHaveBeenCalled();
});

it('says when nobody can join any more', async () => {
  await open([program({ account: null })]);
  POST.mockResolvedValue({ data: undefined, error: { error: 'x' }, response: new Response(null, { status: 409 }) });
  await act(async () => void fireEvent.click(screen.getByTestId('customer-loyalty-join')));
  expect(screen.getByRole('alert')).toHaveTextContent('Nobody can join this now.');
});

it('says so when there is nothing to collect', async () => {
  await open([]);
  expect(screen.getByText('Nothing to collect yet')).toBeInTheDocument();
});

describe('the phone’s wallet (WHIT-1525)', () => {
  const on = (ua: string) => jest.spyOn(navigator, 'userAgent', 'get').mockReturnValue(ua);
  const buttons = () => ['apple', 'google'].filter((w) => screen.queryByTestId(`customer-loyalty-wallet-${w}`) !== null);
  afterEach(() => jest.restoreAllMocks());

  it.each([
    ['iPhone', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)', ['apple']],
    ['Android', 'Mozilla/5.0 (Linux; Android 15) Mobile', ['google']],
    ['Mac', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', ['apple', 'google']],
    ['Windows', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)', ['google']],
  ])('offers on %s only what opens there', async (_, ua, expected) => {
    on(ua);
    await open([program()], ['apple', 'google']);
    expect(buttons()).toEqual(expected);
  });

  it('opens the address it gets, and says so when there is none', async () => {
    on('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)');
    await open([program()], ['apple']);
    POST.mockResolvedValueOnce({ data: undefined, error: { error: 'x' }, response: new Response(null, { status: 503 }) });
    await act(async () => void fireEvent.click(screen.getByTestId('customer-loyalty-wallet-apple')));
    expect(screen.getByRole('alert')).toHaveTextContent('The card wasn’t made.');
    expect(go).not.toHaveBeenCalled();
    POST.mockResolvedValueOnce(ok({ url: 'https://wallet.example/1' }));
    await act(async () => void fireEvent.click(screen.getByTestId('customer-loyalty-wallet-apple')));
    expect(POST).toHaveBeenLastCalledWith('/api/v1/customer-area/{handle}/loyalty/wallet', { params: { path: { handle: 'example-bakery' } }, body: { code: 'EWMYJYQ9', wallet: 'apple' } });
    expect(go).toHaveBeenCalledWith('https://wallet.example/1');
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it('says to use a phone on a computer that can’t add it, and nothing when no wallet is set up', async () => {
    on('Mozilla/5.0 (Windows NT 10.0; Win64; x64)');
    await open([program()], ['apple']);
    expect(screen.getByTestId('customer-loyalty-wallet')).toHaveTextContent('Open this page on your phone');
  });

  it('shows nothing when no wallet is set up, or to someone who hasn’t joined', async () => {
    await open([program()]);
    expect(screen.queryByTestId('customer-loyalty-wallet')).not.toBeInTheDocument();
    await open([program({ id: 2, account: null })], ['google']);
    expect(buttons()).toEqual([]);
  });
});

describe('coupons given to them (WHIT-1552)', () => {
  const coupon = (over: Record<string, unknown> = {}) => ({
    code: 'FRIEND-7KQ2MX9D', names: { en: 'Thanks for the friend' }, percent_bp: 1000, amount_minor: null, currency: 'USD',
    min_subtotal_minor: null, expires_at: '2027-02-01T00:00:00Z', single_use: true, state: 'live', ...over,
  });
  const withCoupons = async (coupons: unknown[], programs: unknown[] = []) => {
    GET.mockImplementation((path: string) => Promise.resolve(path.endsWith('/coupons') ? ok({ coupons }) : ok({ programs, wallets: [] })));
    await act(async () => void render(<CustomerLoyalty />));
  };

  it('shows the code to type, what it takes off, and the used ones greyed', async () => {
    await withCoupons([coupon(), coupon({ code: 'SORRY-2', names: { en: 'Sorry for the wait' }, percent_bp: null, amount_minor: 500, state: 'used' })]);
    expect(GET).toHaveBeenCalledWith('/api/v1/customer-area/{handle}/coupons', { params: { path: { handle: 'example-bakery' } } });
    const [live, used] = screen.getAllByTestId('customer-coupon');
    expect(live).toHaveTextContent('Thanks for the friend');
    expect(live).toHaveTextContent('10% off');
    expect(screen.getAllByTestId('customer-coupon-code').map((c) => c.textContent)).toEqual(['FRIEND-7KQ2MX9D']);
    expect(used).toHaveTextContent('Used');
    expect(screen.queryByText('Nothing to collect yet')).not.toBeInTheDocument();
  });

  it('shows no coupons card when they have none', async () => {
    await withCoupons([], [program()]);
    expect(screen.queryByTestId('customer-coupons')).not.toBeInTheDocument();
  });
});
