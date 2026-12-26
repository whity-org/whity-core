/**
 * Loyalty for staff (WHIT-1522, design section 45 §11, MK.29): the counter adds
 * stamps or what was spent, hands over a reward that is ready and undoes it; a
 * request that got no answer is sent again with the same reference, so it
 * counts once; a refusal is said in plain words and the balance is read again;
 * someone who only reads changes nothing; a programme is made live, and saved
 * from the save bar.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

const push = jest.fn();
jest.mock('next/navigation', () => ({ useRouter: () => ({ push, replace: jest.fn() }), useSearchParams: () => new URLSearchParams() }));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
jest.mock('@/lib/branding-context', () => ({ useWorkspaceCurrency: () => 'USD' }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 11 } }) }));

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

import CounterPage from '@/app/(protected)/sales/loyalty/customers/[id]/page';
import LoyaltyPage from '@/app/(protected)/sales/loyalty/page';
import ProgramsPage from '@/app/(protected)/sales/loyalty/programs/page';
import ProgramPage from '@/app/(protected)/sales/loyalty/programs/[id]/page';

const ok = (data: unknown, status = 200) => ({ data: { data }, error: undefined, response: new Response(null, { status }) });
const refusal = (code: string, status = 409) => ({ data: undefined, error: { error: 'Server words', details: { code } }, response: new Response(null, { status }) });

const program = (over: Record<string, unknown> = {}) => ({
  id: 1, kind: 'stamps', name: 'Coffee card', names: { en: 'Coffee card' }, descriptions: {}, status: 'live',
  earn: null, most_at_once: 10, expire_days: null, tiers: [], ...over,
});
const reward = (over: Record<string, unknown> = {}) => ({ id: 5, name: 'A free coffee', names: { en: 'A free coffee' }, cost: 9, ready: true, archived: false, ...over });
const contact = { id: 42, name: 'Emad Nasser', mobile: '+962790000001', archived: false };
const account = (balance: number) => ({ id: 3, code: 'EWMYJYQ9', balance, lifetime: balance, tier: null, next_tier: null, expires_next: null, contact, program: program(), last_at: null });
const entry = (over: Record<string, unknown> = {}) => ({
  id: 70, kind: 'earn', points: 9, at: new Date().toISOString(), reward_names: null, reversed: false, note: '', by: { profile_id: 11, name: 'Amro Saleh' }, ...over,
});

let cards: unknown[] = [];
let entries: unknown[] = [];
let redeemCheck = 'name';

beforeEach(() => {
  jest.clearAllMocks();
  permissions = ['loyalty:read', 'loyalty:write'];
  cards = [{ program: program(), account: account(9), rewards: [reward()] }];
  entries = [entry()];
  redeemCheck = 'name';
  GET.mockImplementation(async (path: string) => {
    if (path === '/api/v1/loyalty/contacts/{id}') return ok({ contact, redeem_check: redeemCheck, programs: cards });
    if (path === '/api/v1/loyalty/members/{id}/entries') return ok({ entries, more: false });
    if (path === '/api/v1/loyalty/programs/{id}') return ok({ ...program({ status: 'draft' }), rewards: [reward()], members: 0 });
    if (path === '/api/v1/loyalty/programs') return ok([]);
    if (path === '/api/v1/loyalty/settings') return ok({ redeem_check: redeemCheck });
    if (path === '/api/v1/loyalty/members') return { data: { data: [], meta: { total: 0, limit: 50, offset: 0 } }, response: new Response() };
    return ok([]);
  });
});

async function open(page: React.ReactElement) {
  await act(async () => {
    render(<Suspense fallback={null}>{page}</Suspense>);
  });
}
const counter = async () => {
  await open(<CounterPage params={Promise.resolve({ id: '42' })} />);
  await screen.findByTestId('loyalty-entry');
};
const click = (element: HTMLElement) => act(async () => void fireEvent.click(element));
const bodyOf = (call: number) => POST.mock.calls[call][1].body;

it('adds stamps to the customer at the counter', async () => {
  POST.mockResolvedValue(ok({ entry: entry({ points: 2 }), account: account(11) }));
  await counter();
  fireEvent.change(screen.getByLabelText('Stamps'), { target: { value: '2' } });
  await click(screen.getByRole('button', { name: 'Add 2 stamps' }));

  expect(POST).toHaveBeenCalledWith('/api/v1/loyalty/earn', { body: { program_id: 1, contact_id: 42, points: 2, external_ref: expect.stringMatching(/^web-/) } });
  expect(addToast).toHaveBeenCalledWith('Emad Nasser: added 2 stamps', 'success', expect.any(Number), expect.objectContaining({ label: 'Undo' }));
});

it('does not send more than the programme allows at once', async () => {
  await counter();
  fireEvent.change(screen.getByLabelText('Stamps'), { target: { value: '11' } });
  await click(screen.getByTestId('loyalty-add'));

  expect(screen.getByRole('alert')).toHaveTextContent('Type a number from 1 to 10.');
  expect(POST).not.toHaveBeenCalled();
});

it('sends a request that got no answer again with the same reference, and a new one after it worked', async () => {
  POST.mockRejectedValueOnce(new TypeError('network')).mockResolvedValue(ok({ entry: entry({ points: 1 }), account: account(10) }));
  await counter();
  for (let i = 0; i < 3; i++) await click(screen.getByTestId('loyalty-add'));

  expect(POST).toHaveBeenCalledTimes(3);
  expect(bodyOf(1).external_ref).toBe(bodyOf(0).external_ref);
  expect(bodyOf(2).external_ref).not.toBe(bodyOf(0).external_ref);
});

it('works the points out from what they spent where the programme counts it', async () => {
  const points = program({ kind: 'points', earn: { points: 2, per_amount_minor: 100, currency: 'USD' }, most_at_once: 1000 });
  cards = [{ program: points, account: account(9), rewards: [] }];
  POST.mockResolvedValue(ok({ entry: entry({ points: 24 }), account: account(33) }));
  await counter();
  fireEvent.change(screen.getByLabelText('What they spent'), { target: { value: '12.50' } });
  await click(screen.getByTestId('loyalty-add'));

  expect(bodyOf(0)).toMatchObject({ amount_minor: 1250, program_id: 1 });
  expect(bodyOf(0)).not.toHaveProperty('points');
});

it('asks for the name before a reward, and hands nothing over when it does not match', async () => {
  await counter();
  await click(screen.getByTestId('loyalty-hand-over'));

  const dialog = screen.getByTestId('loyalty-name-check');
  expect(within(dialog).getByRole('heading')).toHaveTextContent('Ask for their name');
  expect(within(dialog).getByText('Emad Nasser')).toBeInTheDocument();
  expect(within(dialog).getByText('001')).toBeInTheDocument();
  await click(within(dialog).getByRole('button', { name: 'It doesn’t match' }));
  expect(screen.queryByTestId('loyalty-name-check')).not.toBeInTheDocument();
  expect(POST).not.toHaveBeenCalled();
});

it('hands over at once where the workspace turned the name check off', async () => {
  redeemCheck = 'off';
  POST.mockResolvedValue(ok({ entry: entry({ id: 71, kind: 'redeem', points: -9 }), account: account(0) }));
  await counter();
  await click(screen.getByTestId('loyalty-hand-over'));

  expect(screen.queryByTestId('loyalty-name-check')).not.toBeInTheDocument();
  expect(bodyOf(0)).not.toHaveProperty('checked');
});

it('lets only someone who manages loyalty turn the name check off', async () => {
  PATCH.mockResolvedValue(ok({ redeem_check: 'off' }));
  await open(<ProgramsPage />);
  expect(await screen.findByRole('switch', { name: 'Ask for the customer’s name before a reward' })).toBeDisabled();

  permissions.push('loyalty:manage');
  await open(<ProgramsPage />);
  await click((await screen.findAllByRole('switch'))[1]);
  expect(PATCH).toHaveBeenCalledWith('/api/v1/loyalty/settings', { body: { redeem_check: 'off' } });
});

it('hands over a reward, and Undo in the toast reverses that entry', async () => {
  POST.mockResolvedValue(ok({ entry: entry({ id: 71, kind: 'redeem', points: -9 }), account: account(0) }));
  await counter();
  await click(screen.getByTestId('loyalty-hand-over'));
  await click(screen.getByRole('button', { name: 'It matches' }));

  expect(POST).toHaveBeenCalledWith('/api/v1/loyalty/redeem', { body: { reward_id: 5, contact_id: 42, checked: 'name', external_ref: expect.any(String) } });
  await act(async () => addToast.mock.calls[0][3].onClick());
  expect(POST).toHaveBeenLastCalledWith('/api/v1/loyalty/entries/{id}/reverse', { params: { path: { id: 71 } }, body: { external_ref: expect.any(String) } });
});

it('says in plain words that someone else just gave it, and reads the balance again', async () => {
  POST.mockResolvedValue(refusal('not_enough'));
  await counter();
  cards = [{ program: program(), account: account(0), rewards: [reward({ ready: false })] }];
  await click(screen.getByTestId('loyalty-hand-over'));
  await click(screen.getByTestId('loyalty-name-matches'));

  expect(await screen.findByText(/They don’t have enough for this reward/)).toBeInTheDocument();
  await waitFor(() => expect(screen.getByTestId('loyalty-balance')).toHaveTextContent('0 stamps'));
  expect(screen.queryByTestId('loyalty-hand-over')).not.toBeInTheDocument();
});

it('offers Undo for your own entries of the last day, and for any to who manages loyalty', async () => {
  entries = [entry(), entry({ id: 69, by: { profile_id: 12, name: 'Awss Haddad' } }), entry({ id: 68, at: '2026-01-01T09:00:00Z' }), entry({ id: 67, reversed: true })];
  await open(<CounterPage params={Promise.resolve({ id: '42' })} />);
  expect(await screen.findAllByTestId('loyalty-undo')).toHaveLength(1);
  expect(screen.queryByTestId('loyalty-correct')).not.toBeInTheDocument();

  permissions.push('loyalty:manage');
  await counterAgain();
  expect(screen.getAllByTestId('loyalty-undo').length).toBe(1 + 3);
  expect(screen.getByTestId('loyalty-correct')).toBeInTheDocument();
});
const counterAgain = async () => {
  await open(<CounterPage params={Promise.resolve({ id: '42' })} />);
  await waitFor(() => expect(screen.getAllByTestId('loyalty-entry').length).toBe(8));
};

it('shows someone who only reads no button that changes anything', async () => {
  permissions = ['loyalty:read'];
  await counter();
  for (const id of ['loyalty-add', 'loyalty-hand-over', 'loyalty-undo', 'loyalty-correct']) expect(screen.queryByTestId(id)).not.toBeInTheDocument();
  expect(screen.getByText('Ready')).toBeInTheDocument();
});

it('keeps someone without loyalty out', async () => {
  permissions = [];
  await open(<LoyaltyPage />);
  expect(screen.queryByTestId('loyalty-serve')).not.toBeInTheDocument();
});

it('makes a programme live, and saves a changed rule from the save bar', async () => {
  permissions.push('loyalty:manage');
  PATCH.mockResolvedValue(ok(program()));
  await open(<ProgramPage params={Promise.resolve({ id: '1' })} />);
  await click(await screen.findByTestId('loyalty-live'));
  expect(PATCH).toHaveBeenCalledWith('/api/v1/loyalty/programs/{id}', { params: { path: { id: 1 } }, body: { status: 'live' } });

  fireEvent.change(screen.getByLabelText('The most that can be added at once'), { target: { value: '3' } });
  await click(screen.getByRole('button', { name: 'Save changes' }));
  expect(PATCH.mock.calls[1][1].body).toMatchObject({ most_at_once: 3, name: { en: 'Coffee card' } });
});

it('does not add a reward without what it costs', async () => {
  permissions.push('loyalty:manage');
  await open(<ProgramPage params={Promise.resolve({ id: '1' })} />);
  await click(await screen.findByTestId('loyalty-reward-new'));
  const dialog = screen.getByTestId('loyalty-reward-dialog');
  fireEvent.change(within(dialog).getByLabelText('Name in English'), { target: { value: 'A croissant' } });
  await click(within(dialog).getByTestId('loyalty-reward-save'));

  expect(within(dialog).getByRole('alert')).toHaveTextContent('Type what it costs, such as 9.');
  expect(POST).not.toHaveBeenCalled();
});
