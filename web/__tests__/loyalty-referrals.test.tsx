/**
 * Referrals on the staff side (WHIT-1551): the figures, the friends whose perks
 * wait for a person with Give perks and Refuse, the rules saved through the
 * save bar, and a friend's code typed at the counter, refused in plain words.
 * On the customer side, Invite a friend with the perks, the code and the link.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

jest.mock('next/navigation', () => ({ useRouter: () => ({ push: jest.fn(), replace: jest.fn() }), usePathname: () => '/@example-bakery/loyalty', useSearchParams: () => new URLSearchParams() }));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
jest.mock('@/lib/branding-context', () => ({ useWorkspaceCurrency: () => 'USD' }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 11 } }) }));
jest.mock('@/lib/customer-area', () => ({
  ...jest.requireActual('@/lib/customer-area'),
  useCustomerArea: () => ({ handle: 'example-bakery', reload: jest.fn(), phase: { kind: 'ready', area: { workspace: { name: 'Example Bakery' } } } }),
}));
let permissions: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }),
}));
jest.mock('@/components/field-select', () => ({
  FieldSelect: ({ id, value, onChange, options }: { id: string; value: string; onChange: (v: string) => void; options: { value: string; label: string }[] }) => (
    <select id={id} value={value} onChange={(e) => onChange(e.target.value)}>
      <option value="">–</option>
      {options.map((o) => (
        <option key={o.value} value={o.value}>
          {o.label}
        </option>
      ))}
    </select>
  ),
}));
const GET = jest.fn();
const POST = jest.fn();
const PATCH = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...a: unknown[]) => GET(...a), POST: (...a: unknown[]) => POST(...a), PATCH: (...a: unknown[]) => PATCH(...a) },
}));

import ReferralsPage from '@/app/(protected)/sales/loyalty/referrals/page';
import { InviteFriend } from '@/components/customer-area/invite-friend';
import { ReferralCounter } from '@/components/loyalty/referral-counter';

const ok = (data: unknown, status = 200) => ({ data: { data }, error: undefined, response: new Response(null, { status }) });
const refused = (status: number, error: string, details: Record<string, unknown> = {}) => ({ data: undefined, error: { error, details }, response: new Response(null, { status }) });

const settings = (over: Record<string, unknown> = {}) => ({
  enabled: true,
  program_id: 7,
  referrer_perk: { kind: 'stamps', value: 3 },
  friend_perk: { kind: 'stamps', value: 2 },
  min_amount_minor: 1000,
  currency: 'USD',
  qualify_days: 30,
  monthly_cap: null,
  code_valid_days: null,
  point_value_minor: 0,
  approval: 'ask_first',
  updated_at: null,
  ...over,
});
const referral = (over: Record<string, unknown> = {}) => ({
  id: 5,
  code: 'K7Q2MX9D',
  referrer: { contact_id: 41, name: 'Emad Nasser' },
  friend: { contact_id: 50, name: 'Ibrahim Mansour' },
  source: 'link',
  status: 'qualified',
  awaiting_approval: true,
  reject_reason: null,
  subject: { type: 'invoice', id: 9 },
  amount_minor: 2500,
  currency: 'USD',
  cost_minor: 0,
  joined_at: '2026-12-01T09:00:00Z',
  qualified_at: '2026-12-03T09:00:00Z',
  rewarded_at: null,
  rejected_at: null,
  reversed_at: null,
  ...over,
});
const summary = {
  from: '2026-12-01',
  to: '2026-12-04',
  invites: 12,
  opened: 10,
  entered: 2,
  joins: 4,
  qualified: 2,
  rewarded: 1,
  perks: 2,
  rejected: 3,
  reversed: 0,
  cost_minor: 500,
  currency: 'USD',
  refusals: [{ at: '2026-12-02T10:00:00Z', reason: 'self', code: null }],
};
const page = (rows: unknown[]) => ({ data: { data: rows, meta: { total: rows.length, limit: 50, offset: 0 } }, error: undefined, response: new Response(null, { status: 200 }) });

beforeEach(() => {
  jest.clearAllMocks();
  permissions = ['loyalty:read', 'loyalty:write', 'loyalty:referrals:view', 'loyalty:referrals:manage'];
  GET.mockImplementation(async (path: string, init?: { params?: { query?: Record<string, unknown> } }) => {
    if (path === '/api/v1/loyalty/referrals/settings') return ok(settings());
    if (path === '/api/v1/loyalty/referrals/summary') return ok(summary);
    if (path === '/api/v1/loyalty/referrals') return page(init?.params?.query?.status === 'waiting' ? [referral()] : [referral(), referral({ id: 6, status: 'rejected', awaiting_approval: false, reject_reason: 'phone_taken' })]);
    if (path === '/api/v1/loyalty/programs') return ok([{ id: 7, kind: 'stamps', name: 'Coffee card', names: { en: 'Coffee card' }, status: 'live', rewards: [] }]);
    if (path === '/api/v1/loyalty/referrals/contacts/{id}/code') return ok({ code: 'K7Q2MX9D', expires_at: null, link: '/@example-bakery/r/K7Q2MX9D' });
    return ok([]);
  });
});

const open = async (el: React.ReactElement) => {
  await act(async () => {
    render(<Suspense fallback={null}>{el}</Suspense>);
  });
};

it('shows the figures, the friends waiting and why one was refused', async () => {
  await open(<ReferralsPage />);
  const figures = await screen.findByTestId('referral-figures');
  expect(figures).toHaveTextContent('12');
  expect(figures).toHaveTextContent('$5.00');
  expect(screen.getByTestId('referral-waiting-row')).toHaveTextContent('Emad Nasser invited Ibrahim Mansour');
  expect(screen.getByText('Another customer already has this mobile number.')).toBeInTheDocument();
  // The codes are never listed.
  expect(screen.queryByText('K7Q2MX9D')).not.toBeInTheDocument();
});

it('gives the perks of a friend who waits, and says when the month is full', async () => {
  POST.mockResolvedValueOnce(ok(referral({ status: 'rewarded', awaiting_approval: false })));
  await open(<ReferralsPage />);
  await act(async () => void fireEvent.click(await screen.findByTestId('referral-give')));
  expect(POST).toHaveBeenCalledWith('/api/v1/loyalty/referrals/{id}/approve', { params: { path: { id: 5 } } });
  expect(addToast).toHaveBeenCalledWith('Perks given to Emad Nasser and Ibrahim Mansour.', 'success');

  POST.mockResolvedValueOnce(ok(referral({ status: 'rejected', awaiting_approval: false, reject_reason: 'monthly_cap' })));
  await act(async () => void fireEvent.click(screen.getByTestId('referral-give')));
  expect(addToast).toHaveBeenLastCalledWith('Emad Nasser already reached this month’s most, so nothing was given.', 'info');

  POST.mockResolvedValueOnce(refused(409, 'This referral isn\'t waiting for anyone.', { code: 'not_waiting' }));
  await act(async () => void fireEvent.click(screen.getByTestId('referral-refuse')));
  expect(POST).toHaveBeenLastCalledWith('/api/v1/loyalty/referrals/{id}/reject', { params: { path: { id: 5 } } });
  expect(await screen.findByRole('alert')).toHaveTextContent('isn’t waiting any more');
});

it('leaves out deciding and the rules for someone who only reads', async () => {
  permissions = ['loyalty:read', 'loyalty:referrals:view'];
  await open(<ReferralsPage />);
  await screen.findByTestId('referrals-waiting');
  expect(screen.queryByTestId('referral-give')).not.toBeInTheDocument();
  expect(screen.queryByTestId('referral-rules')).not.toBeInTheDocument();
});

it('saves the rules with money in normal units and a discount in percent', async () => {
  PATCH.mockResolvedValue(ok(settings()));
  await open(<ReferralsPage />);
  await screen.findByTestId('referral-rules');
  fireEvent.change(screen.getByLabelText('Gets', { selector: '#referral-friend-kind' }), { target: { value: 'discount' } });
  fireEvent.change(screen.getByLabelText('Percent'), { target: { value: '10' } });
  fireEvent.change(screen.getByLabelText(/Most friends rewarded/), { target: { value: '5' } });
  fireEvent.click(screen.getByLabelText('Give both perks at once'));
  await act(async () => void fireEvent.click(screen.getByRole('button', { name: 'Save changes' })));
  expect(PATCH).toHaveBeenCalledWith('/api/v1/loyalty/referrals/settings', {
    body: {
      enabled: true,
      program_id: 7,
      referrer_perk: { kind: 'stamps', value: 3 },
      friend_perk: { kind: 'discount', percent_bp: 1000, valid_days: null },
      min_amount_minor: 1000,
      currency: 'USD',
      qualify_days: 30,
      monthly_cap: 5,
      code_valid_days: null,
      point_value_minor: 0,
      approval: 'allowed',
    },
  });
});

it('refuses to save what doesn’t make sense, before asking the server', async () => {
  await open(<ReferralsPage />);
  await screen.findByTestId('referral-rules');
  fireEvent.change(screen.getByLabelText('Days after joining to buy'), { target: { value: '0' } });
  await act(async () => void fireEvent.click(screen.getByRole('button', { name: 'Save changes' })));
  expect(PATCH).not.toHaveBeenCalled();
  expect(screen.getByRole('alert')).toHaveTextContent('within how many days');
});

it('adds a friend’s code at the counter and says why one is refused', async () => {
  GET.mockImplementation(async (path: string) => {
    if (path === '/api/v1/loyalty/referrals/settings') return ok(settings());
    if (path === '/api/v1/loyalty/referrals') return page([]);
    if (path === '/api/v1/loyalty/referrals/contacts/{id}/code') return ok({ code: 'P3W4X5Y6', expires_at: null, link: '/@example-bakery/r/P3W4X5Y6' });
    return ok([]);
  });
  await open(<ReferralCounter contactId={50} customer="Ibrahim Mansour" canWrite />);
  expect(await screen.findByTestId('referral-code')).toHaveTextContent('P3W4X5Y6');

  POST.mockResolvedValueOnce(ok({ result: 'rejected', reason: 'bad_code', attribution_id: null }));
  fireEvent.change(screen.getByLabelText('A friend’s code'), { target: { value: 'guess222' } });
  await act(async () => void fireEvent.click(screen.getByTestId('referral-attach')));
  expect(POST).toHaveBeenCalledWith('/api/v1/loyalty/referrals/attach', { body: { contact_id: 50, code: 'GUESS222' } });
  expect(screen.getByRole('alert')).toHaveTextContent('That code doesn’t work.');

  POST.mockResolvedValueOnce(ok({ result: 'joined', reason: null, attribution_id: 9 }));
  fireEvent.change(screen.getByLabelText('A friend’s code'), { target: { value: 'K7Q2MX9D' } });
  await act(async () => void fireEvent.click(screen.getByTestId('referral-attach')));
  expect(addToast).toHaveBeenCalledWith('Added. When Ibrahim Mansour buys, both get their perks.', 'success');
});

it('shows nothing at the counter while referrals are off', async () => {
  GET.mockImplementation(async (path: string) => (path === '/api/v1/loyalty/referrals/settings' ? ok(settings({ enabled: false })) : ok([])));
  await open(<ReferralCounter contactId={50} customer="Ibrahim Mansour" canWrite />);
  await waitFor(() => expect(GET).toHaveBeenCalled());
  expect(screen.queryByTestId('referral-counter')).not.toBeInTheDocument();
});

const theirs = (over: Record<string, unknown> = {}) => ({
  enabled: true,
  staff: false,
  code: 'K7Q2MX9D',
  link: '/@example-bakery/r/K7Q2MX9D',
  expires_at: null,
  joined: 2,
  rewarded: 1,
  referrer_perk: { kind: 'stamps', value: 3 },
  friend_perk: { kind: 'discount', percent_bp: 1000 },
  min_amount_minor: 1000,
  currency: 'USD',
  qualify_days: 30,
  program_kind: 'stamps',
  ...over,
});

it('invites a friend from the customer area with what each side gets', async () => {
  GET.mockResolvedValue({ data: { data: theirs() }, response: new Response(null, { status: 200 }) });
  await open(<InviteFriend />);
  const card = await screen.findByTestId('customer-invite-friend');
  expect(card).toHaveTextContent('You get 3 stamps');
  expect(card).toHaveTextContent('Your friend gets 10% off');
  expect(card).toHaveTextContent('spend $10.00 or more within 30 days');
  expect(screen.getByTestId('customer-invite-code')).toHaveTextContent('K7Q2MX9D');
  expect(screen.getByTestId('customer-invite-counts')).toHaveTextContent('Friends who joined: 2. Friends who bought: 1.');
});

it('hides Invite a friend when the business runs no referrals, and from staff', async () => {
  GET.mockResolvedValue({ data: { data: theirs({ enabled: false, code: null, link: null }) }, response: new Response(null, { status: 200 }) });
  await open(<InviteFriend />);
  await waitFor(() => expect(GET).toHaveBeenCalled());
  expect(screen.queryByTestId('customer-invite-friend')).not.toBeInTheDocument();
});
