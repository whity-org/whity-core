/**
 * Platforms on the web (WHIT-1519, design section 45 §4, MK.2-MK.6): an owner
 * approves the application it read and refuses with a reason, a vendor accepts
 * exactly what it read, pays and asks again on coming back, applies with the
 * platform's form and plugins' questions as one form, and the public page says
 * how to start.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

const push = jest.fn();
const replace = jest.fn();
let search = '';
const router = { push, replace };
jest.mock('next/navigation', () => ({ useRouter: () => router, useSearchParams: () => new URLSearchParams(search), usePathname: () => '/' }));
jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));
const addToast = jest.fn();
const toast = { addToast };
jest.mock('@/lib/toast-context', () => ({ useToast: () => toast }));
jest.mock('@/lib/navigation-context', () => ({ useNavigation: () => ({ refresh: jest.fn() }) }));
jest.mock('@/lib/plugin-features-context', () => ({ usePluginFeatures: () => ({ features: [] }) }));
jest.mock('@/components/settings/scope', () => ({ useCurrentWorkspace: () => ({ id: 7, name: 'Example Bakery' }) }));

let user: object | null = { id: 1 };
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user, isLoading: false, memberships: [], switchTenant: jest.fn() }) }));

let permissions: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ has: (p: string) => permissions.includes(p), loading: false }) }));

jest.mock('@/components/auth/public-shell', () => ({ PublicShell: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));

const GET = jest.fn();
const POST = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { GET: (...a: unknown[]) => GET(...a), POST: (...a: unknown[]) => POST(...a) } }));

import MembershipPage from '@/app/(protected)/admin/settings/platform/page';
import ApplyPage from '@/app/(protected)/admin/settings/platform/apply/[handle]/page';
import VendorPage from '@/app/(protected)/platform/vendors/[id]/page';
import SellPage from '@/app/sell/[handle]/page';
import { PlatformFrame } from '@/components/platform/platform-frame';
import { applicationBody } from '@/components/platform/application-form';
import { keyFrom, parsePercent, parseWhole, percentText, platformInboxHref } from '@/lib/platform/api';

const ok = (data: unknown, status = 200) => ({ data: { data }, error: undefined, response: new Response(null, { status }) });
const refused = (status: number, code: string, field?: string) => ({ data: undefined, error: { error: 'No.', details: { code, field } }, response: new Response(null, { status }) });

const names = { en: 'Example Market', ar: 'سوق المثال' };
const plan = { id: 3, key: 'starter', name: { en: 'Starter' }, price_minor: 2900, currency: 'USD', interval: 'month', limits: { 'listings.max': 50 } };
const place = (over: object = {}) => ({
  id: 41,
  platform: { id: 1, name: names, handle: 'example-market' },
  status: 'approved',
  plan,
  commission_bp: 1250,
  reason: '',
  decided_at: null,
  terms: 'abc123',
  ...over,
});
const membership = (over: object = {}) => ({ current: null, invitations: [], last: null, payment: null, still_charged: [], ...over });
const vendor = (over: object = {}) => ({
  id: 9,
  handle: 'example-bakery',
  name: 'Example Bakery',
  status: 'applied',
  plan: null,
  commission_bp: 1000,
  commission_set: null,
  category_ids: [],
  payment: null,
  reason: '',
  decided_at: null,
  decided_by: null,
  questions: [],
  applications: [{ id: 77, applicant: { id: 5, name: 'Emad Nasser' }, applied_at: '2026-12-04 09:00:00', outcome: null, reason: '', answers: {}, form_submission_id: 12 }],
  ...over,
});
const platform = { id: 1, handle: 'example-market', name: names, status: 'live', join_mode: 'approval', currency: 'USD', about: {}, signup_form_id: null, vendors: { applied: 1 }, screens: [] };

/** What GET answers by path; a function for what changes. */
let answers: Record<string, unknown> = {};

beforeEach(() => {
  jest.clearAllMocks();
  search = '';
  user = { id: 1 };
  permissions = ['platform:read', 'platform:vendors', 'platform:membership'];
  answers = { '/api/v1/platform': platform, '/api/v1/platform/plans': [plan], '/api/v1/platform/vendors/{id}': vendor() };
  GET.mockImplementation((path: string) => Promise.resolve(path === '/api/v1/platform/categories' ? { data: { data: [], fields: [] }, response: new Response(null) } : ok(answers[path] ?? null)));
});

const open = async (page: React.ReactElement) => {
  await act(async () => {
    render(<Suspense fallback={null}>{page}</Suspense>);
  });
};
const of = <T extends object>(params: T) => Promise.resolve(params);

describe('a vendor, for the platform’s owner', () => {
  const show = () =>
    open(
      <PlatformFrame>
        <VendorPage params={of({ id: '9' })} />
      </PlatformFrame>
    );

  it('approves the application that was read', async () => {
    POST.mockResolvedValue(ok(vendor({ status: 'approved' })));
    await show();
    expect(await screen.findByText('Emad Nasser')).toBeInTheDocument();
    fireEvent.click(screen.getByTestId('vendor-approve'));
    await act(async () => {
      fireEvent.click(screen.getByTestId('vendor-terms-save'));
    });
    expect(POST).toHaveBeenCalledWith('/api/v1/platform/vendors/{id}/approve', expect.objectContaining({ body: expect.objectContaining({ application_id: 77 }) }));
  });

  it('keeps the dialog open and says what happened when the application changed meanwhile', async () => {
    POST.mockResolvedValue(refused(409, 'wrong_status'));
    await show();
    fireEvent.click(await screen.findByTestId('vendor-approve'));
    await act(async () => {
      fireEvent.click(screen.getByTestId('vendor-terms-save'));
    });
    expect(within(screen.getByTestId('vendor-terms-dialog')).getByText(/has just changed/)).toBeInTheDocument();
  });

  it('refuses only with a reason', async () => {
    POST.mockResolvedValue(ok(vendor({ status: 'refused' })));
    await show();
    fireEvent.click(await screen.findByTestId('vendor-refuse'));
    fireEvent.click(screen.getByTestId('vendor-reason-send'));
    expect(POST).not.toHaveBeenCalled();
    fireEvent.change(screen.getByTestId('vendor-reason'), { target: { value: 'No trade licence' } });
    await act(async () => {
      fireEvent.click(screen.getByTestId('vendor-reason-send'));
    });
    expect(POST).toHaveBeenCalledWith('/api/v1/platform/vendors/{id}/refuse', expect.objectContaining({ body: { application_id: 77, reason: 'No trade licence' } }));
  });

  it('shows no decision to someone who may only read', async () => {
    permissions = ['platform:read'];
    await show();
    await screen.findByText('Emad Nasser');
    expect(screen.queryByTestId('vendor-approve')).toBeNull();
    expect(screen.queryByTestId('vendor-refuse')).toBeNull();
  });
});

describe('a workspace’s own place', () => {
  it('accepts exactly what it read', async () => {
    answers['/api/v1/platform/membership'] = membership({ invitations: [place({ status: 'invited' })] });
    POST.mockResolvedValue(ok(membership({ current: place() })));
    await open(<MembershipPage />);
    const card = await screen.findByTestId('invitation-41');
    expect(card).toHaveTextContent('12.5%');
    expect(card).toHaveTextContent('$29.00');
    await act(async () => {
      fireEvent.click(screen.getByTestId('invitation-accept-41'));
    });
    expect(POST).toHaveBeenCalledWith('/api/v1/platform/membership/{id}/accept', expect.objectContaining({ body: { terms: 'abc123' } }));
    expect(await screen.findByTestId('membership-current')).toBeInTheDocument();
  });

  it('shows the new offer when it changed while being read', async () => {
    answers['/api/v1/platform/membership'] = membership({ invitations: [place({ status: 'invited' })] });
    POST.mockResolvedValue(refused(409, 'terms_changed'));
    await open(<MembershipPage />);
    await screen.findByTestId('invitation-41');
    answers['/api/v1/platform/membership'] = membership({ invitations: [place({ status: 'invited', commission_bp: 2000 })] });
    await act(async () => {
      fireEvent.click(screen.getByTestId('invitation-accept-41'));
    });
    expect(screen.getByText(/has changed what it offers/)).toBeInTheDocument();
    await waitFor(() => expect(screen.getByTestId('invitation-41')).toHaveTextContent('20%'));
  });

  it('can’t accept a second platform', async () => {
    answers['/api/v1/platform/membership'] = membership({ current: place({ id: 40 }), invitations: [place({ status: 'invited' })] });
    await open(<MembershipPage />);
    expect(await screen.findByTestId('invitation-accept-41')).toBeDisabled();
  });

  it('asks the provider again on coming back from paying, once', async () => {
    search = 'checkout=ref1';
    const due = { status: 'due', paid_until: null, renews: false, can_pay: true };
    answers['/api/v1/platform/membership'] = membership({ current: place(), payment: due });
    POST.mockResolvedValue(ok(membership({ current: place(), payment: { status: 'paid', paid_until: '2027-01-04 00:00:00', renews: true, can_pay: false } })));
    await open(<MembershipPage />);
    await waitFor(() => expect(POST).toHaveBeenCalledTimes(1));
    expect(POST).toHaveBeenCalledWith('/api/v1/platform/membership/payment/refresh', expect.anything());
    expect(replace).toHaveBeenCalledWith('/admin/settings/platform');
    await waitFor(() => expect(screen.queryByTestId('membership-pay')).toBeNull());
  });

  it('names a plan that could not be ended', async () => {
    answers['/api/v1/platform/membership'] = membership({ still_charged: [{ platform: names, plan: { en: 'Starter' } }] });
    await open(<MembershipPage />);
    expect(await screen.findByTestId('still-charged')).toHaveTextContent('Starter (Example Market)');
  });
});

describe('applying', () => {
  const question = (over: object) => ({ key: 'lead', label: { en: 'Days to make one' }, help: null, type: 'number', required: false, choices: [], ...over });
  const signup = { can_apply: true, why_not: null, form: null, questions: [question({})] };

  it('sends what plugins ask with the platform’s form', () => {
    const questions = [question({}), question({ key: 'halal', type: 'yes_no' }), question({ key: 'note', type: 'text' })];
    expect(applicationBody({ licence: 'L-1', 'question:lead': '3', 'question:halal': 'false', 'question:note': '' }, questions as never)).toEqual({
      data: { licence: 'L-1' },
      answers: { lead: 3, halal: false },
    });
  });

  it('applies for the workspace it names, and goes to its place', async () => {
    answers['/api/v1/public/platforms/{handle}'] = { name: names, handle: 'example-market' };
    answers['/api/v1/platform/signup/{handle}'] = signup;
    POST.mockResolvedValue(ok(membership({ current: place({ status: 'applied' }) })));
    await open(<ApplyPage params={of({ handle: 'example-market' })} />);
    expect(await screen.findByText('Example Bakery')).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText(/Days to make one/), { target: { value: '3' } });
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Send the application' }));
    });
    expect(POST).toHaveBeenCalledWith('/api/v1/platform/signup/{handle}', expect.objectContaining({ body: { data: {}, answers: { lead: 3 } } }));
    expect(push).toHaveBeenCalledWith('/admin/settings/platform');
  });

  it('says why it can’t, and where to go', async () => {
    answers['/api/v1/public/platforms/{handle}'] = { name: names, handle: 'example-market' };
    answers['/api/v1/platform/signup/{handle}'] = { ...signup, can_apply: false, why_not: { code: 'already_vendor', message: 'x' } };
    await open(<ApplyPage params={of({ handle: 'example-market' })} />);
    expect(await screen.findByTestId('cannot-apply')).toHaveTextContent('one at a time');
  });
});

describe('the platform’s public page', () => {
  const page = (over: object = {}) => ({ name: names, about: { en: 'Handmade food.' }, handle: 'example-market', categories: [], takes_applications: true, joins_at_once: false, brand: null, ...over });

  it('signs in first, and comes back', async () => {
    user = null;
    answers['/api/v1/public/platforms/{handle}'] = page();
    await open(<SellPage params={of({ handle: 'example-market' })} />);
    expect(await screen.findByRole('heading', { name: 'Sell on Example Market' })).toBeInTheDocument();
    fireEvent.click(screen.getByTestId('sell-start'));
    expect(push).toHaveBeenCalledWith('/login?next=%2F%40example-market%2Fsell');
  });

  it('goes straight to applying for someone signed in', async () => {
    answers['/api/v1/public/platforms/{handle}'] = page();
    await open(<SellPage params={of({ handle: 'example-market' })} />);
    fireEvent.click(await screen.findByTestId('sell-start'));
    expect(push).toHaveBeenCalledWith('/admin/settings/platform/apply/example-market');
  });

  it('says it is by invitation, with nothing to press', async () => {
    answers['/api/v1/public/platforms/{handle}'] = page({ takes_applications: false });
    await open(<SellPage params={of({ handle: 'example-market' })} />);
    expect(await screen.findByTestId('sell-closed')).toBeInTheDocument();
    expect(screen.queryByTestId('sell-start')).toBeNull();
  });

  it('says plainly when there is nothing here', async () => {
    GET.mockResolvedValue({ data: undefined, error: {}, response: new Response(null, { status: 404 }) });
    await open(<SellPage params={of({ handle: 'nobody' })} />);
    expect(await screen.findByTestId('sell-gone')).toBeInTheDocument();
  });
});

describe('what people type', () => {
  it('reads percentages and whole numbers, in either digits', () => {
    expect(parsePercent('12.5')).toBe(1250);
    expect(parsePercent('١٢٫٥٪')).toBe(1250);
    expect(parsePercent('101')).toBeNull();
    expect(parsePercent('-1')).toBeNull();
    expect(percentText(1250)).toBe('12.5');
    expect(parseWhole('٥٠')).toBe(50);
    expect(parseWhole('5.5')).toBeNull();
  });

  it('makes a key nobody has', () => {
    expect(keyFrom('Fresh Bread', [], 'category')).toBe('fresh-bread');
    expect(keyFrom('خبز', ['category'], 'category')).toBe('category-2');
  });

  it('opens inbox items where they are decided', () => {
    expect(platformInboxHref({ resource_type: 'platform_vendor', resource_id: '9' })).toBe('/platform/vendors/9');
    expect(platformInboxHref({ resource_type: 'platform_invitation', resource_id: '41' })).toBe('/admin/settings/platform');
    expect(platformInboxHref({ resource_type: 'quote', resource_id: '1' })).toBeNull();
  });
});
