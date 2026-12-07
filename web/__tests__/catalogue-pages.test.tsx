/**
 * The menu's screens (WHIT-1520, design section 45 §6): the list with Sold out
 * on its row and Undo, the record page, coupons whose last day is stored as the
 * next midnight, and hours where nothing set means always open. Someone who
 * only reads sees no buttons that change anything.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

const push = jest.fn();
let query = '';
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push, replace: jest.fn() }),
  usePathname: () => '/catalogue',
  useSearchParams: () => new URLSearchParams(query),
}));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
jest.mock('@/lib/branding-context', () => ({ useWorkspaceCurrency: () => 'USD', useBranding: () => ({}) }));

const ALL = ['catalogue:read', 'catalogue:write', 'promotions:read', 'promotions:write'];
let permissions = ALL;
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }),
}));

const GET = jest.fn();
const POST = jest.fn();
const PATCH = jest.fn();
const PUT = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...a: unknown[]) => GET(...a),
    POST: (...a: unknown[]) => POST(...a),
    PATCH: (...a: unknown[]) => PATCH(...a),
    PUT: (...a: unknown[]) => PUT(...a),
    DELETE: jest.fn(),
  },
}));

import CataloguePage from '@/app/(protected)/catalogue/page';
import ListingPage from '@/app/(protected)/catalogue/items/[id]/page';
import type { Listing, MenuSettings } from '@/lib/catalogue/api';
import { draftOf, pastMidnight, requestOf } from '@/lib/catalogue/hours';

// Seven days of time pickers take a while to draw on a busy machine.
jest.setTimeout(30_000);

const answer = (status: number, body: unknown) => ({ data: status < 400 ? body : undefined, error: status < 400 ? undefined : body, response: new Response(null, { status }) });
const ok = (data: unknown) => answer(200, { data });
const pagination = { page: 1, perPage: 50, total: 1, totalPages: 1 };

const flatWhite: Listing = {
  id: 1,
  item_id: 11,
  item_name: { en: 'Flat white' },
  variant_id: null,
  name: { en: 'Flat white', ar: 'فلات وايت' },
  has_own_name: false,
  description: null,
  has_own_description: false,
  price_minor: 375,
  currency: 'USD',
  tax_code: '',
  status: 'live',
  sell_by: 'unit',
  unit: { code: 'pc', name: { en: 'piece' }, decimals: 0 },
  min_quantity: null,
  max_quantity: null,
  when_out: 'ask',
  pricing_key: null,
  category_id: 5,
  position: 0,
  variants: [],
  default_variant_id: 110,
  addon_groups: [],
  media: [],
  sellable: true,
  on_hand: '12.000',
  fields: {},
  published_at: '2026-12-04T08:00:00Z',
  created_at: '2026-12-04T08:00:00Z',
  updated_at: '2026-12-04T08:00:00Z',
  steps: [{ to: 'hidden', label: { en: 'Hide it' }, needs_reason: false }],
};
const settings: MenuSettings = {
  currency: 'USD',
  week_start: 'saturday',
  menu_page_enabled: false,
  menu_page_url: null,
  pricing_rules: [],
  states: ['draft', 'live', 'sold_out', 'hidden'].map((key) => ({ key, label: { en: key } })),
};
const hours = (over: Record<string, unknown> = {}) => ({
  subject_type: 'workspace',
  subject_id: 0,
  own: { is_set: false, time_zone: 'Asia/Amman', weekly: [], dates: [] },
  in_force: { is_set: false, from: null, time_zone: 'Asia/Amman', open_now: true, opens_at: null, closes_at: null, weekly: [], dates: [] },
  ...over,
});

let listings: unknown[] = [];
const paths = (call: jest.Mock) => call.mock.calls.map((c) => c[0] as string);

beforeEach(() => {
  query = '';
  permissions = ALL;
  listings = [flatWhite];
  [GET, POST, PATCH, PUT, push, addToast].forEach((m) => m.mockReset());
  GET.mockImplementation(async (path: string) => {
    if (path === '/api/v1/catalogue/listings') return answer(200, { data: listings, pagination: { ...pagination, total: listings.length } });
    if (path === '/api/v1/catalogue/listings/{id}') return ok(flatWhite);
    if (path === '/api/v1/catalogue/settings') return ok(settings);
    if (path === '/api/v1/catalogue/categories') return ok([{ id: 5, name: { en: 'Drinks' }, position: 0, listing_count: 1 }]);
    if (path === '/api/v1/catalogue/promotions') return answer(200, { data: [], conditions: [], pagination: { ...pagination, total: 0 } });
    if (path === '/api/v1/opening-hours/{type}/{id}') return ok(hours());
    return ok([]);
  });
});

describe('the menu', () => {
  it('marks an item sold out from its row, and Undo puts it back', async () => {
    POST.mockResolvedValue(ok({ ...flatWhite, status: 'sold_out' }));
    render(<CataloguePage />);
    expect(await screen.findByText('Flat white')).toBeInTheDocument();
    expect(screen.getByText('$3.75')).toBeInTheDocument();

    fireEvent.click(screen.getByTestId('listing-sold-out-1'));
    await waitFor(() => expect(addToast).toHaveBeenCalled());
    expect(POST.mock.calls[0][1]).toMatchObject({ params: { path: { id: 1 } }, body: { to: 'sold_out' } });

    const undo = addToast.mock.calls[0][3] as { onClick: () => void };
    await act(async () => undo.onClick());
    expect(POST.mock.calls[1][1]).toMatchObject({ body: { to: 'live' } });
  });

  it('says what the server said when a step is refused', async () => {
    POST.mockResolvedValue(answer(409, { error: 'Someone changed this first. Look again.' }));
    render(<CataloguePage />);
    fireEvent.click(await screen.findByTestId('listing-sold-out-1'));
    await waitFor(() => expect(addToast).toHaveBeenCalledWith('Someone changed this first. Look again.', 'error'));
  });

  it('shows no buttons that change anything to someone who only reads', async () => {
    permissions = ['catalogue:read'];
    render(<CataloguePage />);
    await screen.findByText('Flat white');
    expect(screen.queryByTestId('listing-sold-out-1')).toBeNull();
    expect(screen.queryByTestId('menu-add')).toBeNull();
    expect(screen.queryByTestId('menu-sections')).toBeNull();
    expect(paths(GET)).not.toContain('/api/v1/catalogue/promotions');
  });

  it('invites the first item when the menu is empty', async () => {
    listings = [];
    render(<CataloguePage />);
    expect(await screen.findByText('Your menu is empty')).toBeInTheDocument();
  });

  it('refuses someone who cannot read the menu', () => {
    permissions = [];
    render(<CataloguePage />);
    expect(screen.queryByText('Flat white')).toBeNull();
    expect(screen.queryByTestId('menu-add')).toBeNull();
  });
});

describe('an item', () => {
  const open = async () => {
    await act(async () => {
      render(
        <Suspense fallback={null}>
          <ListingPage params={Promise.resolve({ id: '1' })} />
        </Suspense>
      );
    });
    await screen.findByRole('heading', { name: 'Flat white' });
  };

  it('offers the steps its state allows and the rare one under More', async () => {
    await open();
    expect(screen.getByTestId('listing-more')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Hide it' })).toBeInTheDocument();
    expect(screen.getByTestId('listing-photos')).toBeInTheDocument();
  });

  it('is read only without the permission to change it', async () => {
    permissions = ['catalogue:read'];
    await open();
    expect(screen.queryByTestId('listing-more')).toBeNull();
    expect(screen.queryByText('Add a photo')).toBeNull();
  });
});

describe('coupons', () => {
  it('counts to the end of the last day, in the shop’s own time', async () => {
    query = 'tab=coupons';
    POST.mockResolvedValue(ok({}));
    render(<CataloguePage />);
    fireEvent.click(await screen.findByTestId('menu-add'));
    const dialog = await screen.findByTestId('promotion-dialog');
    const type = (id: string, value: string) => fireEvent.change(dialog.querySelector(`#${id}`) as HTMLInputElement, { target: { value } });

    fireEvent.submit(dialog.querySelector('form') as HTMLFormElement);
    expect(await within(dialog).findByText('Give it a name, such as Welcome.')).toBeInTheDocument();
    expect(POST).not.toHaveBeenCalled();

    type('coupon-name-en', 'Welcome');
    type('coupon-code', 'WELCOME10');
    type('coupon-percent', '10');
    // The date picker hands its choice back through a hidden date input.
    const [from, until] = dialog.querySelectorAll('input[type="date"]');
    fireEvent.change(from, { target: { value: '2026-12-10' } });
    fireEvent.change(until, { target: { value: '2026-12-12' } });
    fireEvent.submit(dialog.querySelector('form') as HTMLFormElement);
    await waitFor(() => expect(POST).toHaveBeenCalled());
    const { body } = POST.mock.calls[0][1] as { body: Record<string, string> };
    expect(body).toMatchObject({ kind: 'code', code: 'WELCOME10', percent_bp: 1000, amount_minor: null });
    expect(new Date(body.starts_at).toISOString()).toBe('2026-12-09T21:00:00.000Z');
    expect(new Date(body.ends_at).toISOString()).toBe('2026-12-12T21:00:00.000Z');
  });
});

describe('opening hours', () => {
  it('says always open with none set, and starts an ordinary week on request', async () => {
    query = 'tab=hours';
    PUT.mockResolvedValue(ok(hours()));
    render(<CataloguePage />);
    expect(await screen.findByTestId('hours-none')).toHaveTextContent('always open');
    fireEvent.click(screen.getByTestId('hours-set'));
    fireEvent.click(await screen.findByRole('button', { name: 'Save changes' }));
    await waitFor(() => expect(PUT).toHaveBeenCalled());
    const { body } = PUT.mock.calls[0][1] as { body: { weekly: unknown[]; dates: unknown[] } };
    expect(body.weekly).toHaveLength(7);
    expect(body.weekly[0]).toEqual({ weekday: 1, opens: '09:00', closes: '17:00' });
  });

  it('keeps midnight and times past it through the editor', () => {
    const own = {
      is_set: true,
      time_zone: 'Asia/Amman',
      weekly: [
        { weekday: 4, opens: '18:00', closes: '02:00' },
        { weekday: 4, opens: '09:00', closes: '00:00' },
      ],
      dates: [{ date: '2026-12-25', times: [], note: { en: 'Christmas' } }],
    } as Parameters<typeof draftOf>[0];
    const draft = draftOf(own);
    expect(draft.week[4]).toEqual([
      { start: '09:00', end: '24:00' },
      { start: '18:00', end: '02:00' },
    ]);
    expect(draft.week[4].map(pastMidnight)).toEqual([false, true]);
    expect(requestOf(draft)).toEqual({
      weekly: [own.weekly[1], own.weekly[0]],
      dates: [{ date: '2026-12-25', times: [], note: { en: 'Christmas' } }],
    });
  });
});
