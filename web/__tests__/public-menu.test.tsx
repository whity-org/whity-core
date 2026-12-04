/**
 * The public menu page (WHIT-1520, SU.1): what is on sale with its prices and
 * choices, whether the shop is open, and plain words when there is no menu.
 */

import React from 'react';
import { fireEvent, render, screen } from '@testing-library/react';

jest.mock('@/components/auth/public-shell', () => ({
  PublicShell: ({ children }: { children: React.ReactNode }) => <main>{children}</main>,
}));

import { DateDisplayProvider } from '@whity/features/datetime';
import { PublicMenuScreen } from '@/components/catalogue/public-menu';
import { isoWeekdayIn } from '@/lib/catalogue/public-menu';

const listing = (over: Record<string, unknown>) => ({
  id: 1,
  name: { en: 'Flat white' },
  description: null,
  price_minor: 375,
  currency: 'USD',
  unit: { code: 'pc', name: { en: 'piece' }, decimals: 0 },
  sell_by: 'unit',
  step: null,
  min_quantity: null,
  max_quantity: null,
  sold_out: false,
  priced_by_rule: false,
  variants: [],
  addon_groups: [],
  media: [],
  hours: null,
  ...over,
});
const menu = {
  workspace: { name: 'Example Bakery', slug: 'example-bakery' },
  brand: {},
  hours: {
    is_set: true,
    from: 'workspace',
    time_zone: 'Asia/Amman',
    open_now: true,
    opens_at: null,
    closes_at: '2026-12-04T18:00:00Z',
    weekly: [{ weekday: 1, opens: '09:00', closes: '21:00' }],
    dates: [{ date: '2026-12-25', times: [], note: { en: 'Christmas' } }],
  },
  sections: [
    {
      id: 5,
      name: { en: 'Drinks' },
      listings: [
        listing({
          max_quantity: '10.000',
          addon_groups: [{ id: 3, name: { en: 'Milk' }, required: true, max: 1, choices: [{ id: 31, name: { en: 'Oat milk' }, price_minor: 50, available: false }] }],
        }),
      ],
    },
    {
      id: null,
      name: null,
      listings: [
        listing({ id: 2, name: { en: 'Date biscuits' }, price_minor: 1200, sell_by: 'weight', unit: { code: 'kg', name: { en: 'kg' }, decimals: 3 }, min_quantity: '0.250', sold_out: true }),
      ],
    },
  ],
};

const fetchMock = jest.fn();
const respond = (status: number, body: unknown = {}) => fetchMock.mockResolvedValueOnce({ ok: status < 300, status, json: async () => body });

beforeEach(() => {
  fetchMock.mockReset();
  global.fetch = fetchMock as unknown as typeof fetch;
});

it('shows what is on sale, its choices and its limits', async () => {
  respond(200, { data: menu });
  render(<PublicMenuScreen workspace="example-bakery" />);
  const coffee = await screen.findByTestId('menu-item-1');
  expect(coffee).toHaveTextContent('$3.75');
  expect(coffee).toHaveTextContent('At most 10');
  expect(coffee).not.toHaveTextContent('piece');
  expect(coffee).toHaveTextContent('Oat milk · Sold out');
  expect(coffee).toHaveTextContent('+ $0.50');

  const biscuits = screen.getByTestId('menu-item-2');
  expect(biscuits).toHaveTextContent('$12.00 / kg');
  expect(biscuits).toHaveTextContent('At least 0.25 kg');
  expect(biscuits).toHaveTextContent('Sold out');
  // A limit alone is no choice to open.
  expect(biscuits.querySelector('details')).toBeNull();

  expect(screen.getByTestId('menu-open-now')).toHaveTextContent('Open now');
  expect(screen.getByText('· Christmas')).toBeInTheDocument();
  expect(fetchMock.mock.calls[0][0]).toBe('/api/v1/public/menu/example-bakery');
});

it('says what to do when the shop shows no menu, without naming the shop', async () => {
  respond(404);
  render(<PublicMenuScreen workspace="nobody" />);
  expect(await screen.findByTestId('menu-closed')).toHaveTextContent('This menu isn’t available');
  expect(screen.queryByRole('button')).toBeNull();
});

it('tries again when it did not load', async () => {
  fetchMock.mockRejectedValueOnce(new TypeError('offline'));
  respond(200, { data: menu });
  render(<PublicMenuScreen workspace="example-bakery" />);
  await screen.findByTestId('menu-failed');
  fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
  expect(await screen.findByTestId('public-menu')).toBeInTheDocument();
});

it('knows which day it is where the shop is', () => {
  // Friday 22:30 in London is already Saturday in Amman.
  const now = new Date('2026-12-04T22:30:00Z');
  expect(isoWeekdayIn('Europe/London', now)).toBe(5);
  expect(isoWeekdayIn('Asia/Amman', now)).toBe(6);
});

it('leaves no half sentence when the workspace hides dates and times', async () => {
  respond(200, { data: { ...menu, hours: { ...menu.hours, open_now: false, opens_at: '2026-12-05T07:00:00Z' } } });
  render(
    <DateDisplayProvider hidden>
      <PublicMenuScreen workspace="example-bakery" />
    </DateDisplayProvider>
  );
  expect((await screen.findByTestId('menu-open-now')).textContent).toBe('Closed now');
  expect(screen.queryByText(/Christmas/)).toBeNull();
});
