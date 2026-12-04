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

import CustomerLoyalty from '@/app/w/[handle]/loyalty/page';

const ok = (data: unknown) => ({ data: { data }, error: undefined, response: new Response() });
const account = { code: 'EWMYJYQ9', balance: 7, lifetime: 7, tier: null, next_tier: null, expires_next: null, entries: [{ id: 1, kind: 'earn', points: 7, at: '2026-12-04T09:00:00Z', reward_names: null, reversed: false }] };
const program = (over: Record<string, unknown> = {}) => ({
  id: 1, kind: 'stamps', status: 'live', names: { en: 'Coffee card' }, descriptions: null, earn: null, account,
  rewards: [{ id: 4, names: { en: 'A biscuit' }, cost: 3, ready: true }, { id: 5, names: { en: 'A free coffee' }, cost: 9, ready: false }], ...over,
});
const open = async (programs: unknown[]) => {
  GET.mockResolvedValue(ok({ programs }));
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
