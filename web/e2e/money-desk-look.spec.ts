import { expect, test, type Page } from '@playwright/test';
import { PICTURES, picture } from './support/pictures';
import { PHONE, allow, answer, expectAmountsWhole, expectNothingSideways, speak, still, type Language } from './support/phone';

/**
 * WHIT-2146: the Money overview and the front desk, with made-up records. On a
 * phone, in both languages, every amount is whole and nothing scrolls
 * sideways; by hand (@pictures) they are photographed in light and dark.
 */

const main = (page: Page) => page.locator('main').first();

const month = (m: string, to: string, in_minor: number, out_minor: number) => ({ month: m, from: `${m}-01`, to, in_minor, out_minor, net_minor: in_minor - out_minor });
const due = (id: number, number: string, contact_name: string, due_in_days: number, owed_minor: number) => ({
  id, number, contact_id: id, contact_name, due_date: '2026-12-24', due_in_days, owed_minor, currency: 'USD',
});
const totals = (income: number, costs: number) => ({ income_minor: income, cost_of_sales_minor: 0, gross_profit_minor: income, running_costs_minor: costs, net_profit_minor: income - costs });
const OVERVIEW = {
  as_of: '2026-12-24', currency: 'USD',
  money: { cash_minor: 58464, bank_minor: 807824, cheques_to_collect_minor: 0, at_providers_minor: 0 },
  to_collect: { total_minor: 485576, late_minor: 233856, late_count: 2, not_due_minor: 251720, credit_minor: 0 },
  to_pay: { total_minor: 48720, late_minor: 20880, late_count: 1, not_due_minor: 27840, credit_minor: 0 },
  sales_tax: { due_minor: 179744 },
  this_month: { from: '2026-12-01', to: '2026-12-24', ...totals(485400, 42000) },
  last_month: { from: '2026-11-01', to: '2026-11-30', ...totals(632200, 250000) },
  cash_flow: [
    month('2026-07', '2026-07-31', 310000, 240000), month('2026-08', '2026-08-31', 360000, 220000), month('2026-09', '2026-09-30', 290000, 260000),
    month('2026-10', '2026-10-31', 420000, 280000), month('2026-11', '2026-11-30', 460000, 250000), month('2026-12', '2026-12-24', 490000, 130000),
  ],
  ask_first: [due(131, 'INV-2026-0131', 'Fernlight Clinic', -18, 142000), due(139, 'INV-2026-0139', 'Example Cafe', -6, 91856), due(146, 'INV-2026-0146', 'Comet Juniors', 4, 164000)],
  pay_next: [due(208, '2208', 'Northwind Flour', -3, 20880), due(71, '771', 'Orbit Packaging', 9, 27840)],
};

const NOW = '2026-12-24T08:20:00Z';
const people = [[11, 'Omar'], [12, 'Sara'], [13, 'Yousef']] as const;
const staff = people.map(([profile_id, display_name], i) => ({ profile_id, display_name, bookable: true, sort_order: i, feed_enabled: false, unit_id: null, time_zone: null }));
const service = (id: number, en: string, ar: string, duration_minutes: number) => ({
  id, name: { en, ar }, duration_minutes, buffer_before_minutes: 0, buffer_after_minutes: 0, price_minor: null, currency: 'JOD', bookable_online: true, active: true, sort_order: id, staff_profile_ids: [11, 12, 13],
});
const services = [service(1, 'Check-up', 'فحص', 45), service(2, 'Consultation', 'استشارة', 60), service(3, 'Fitting', 'قياس', 75)];
const booking = (id: number, profile_id: number, name: string, from: string, minutes: number, desk_status: string, over = {}) => {
  const starts = new Date(`2026-12-24T${from}:00+03:00`);
  const kind = services[id % 3];
  return {
    id, service_id: kind.id, service_name: kind.name, profile_id, staff_name: people.find(([p]) => p === profile_id)?.[1], customer_profile_id: null, customer: { name },
    starts_at: starts.toISOString(), ends_at: new Date(starts.getTime() + minutes * 60_000).toISOString(),
    status: ['requested', 'pending_payment'].includes(desk_status) ? desk_status : 'confirmed',
    source: 'staff', price_minor: null, created_at: '2026-12-20 08:00:00', room_id: null, desk_status, ...over,
  };
};
const DESK = {
  date: '2026-12-24', time_zone: 'Asia/Amman', now: NOW, full: true, waitlist_count: 0,
  bookings: [
    booking(1, 11, 'Huda', '08:30', 45, 'done'), booking(2, 11, 'Salma', '09:30', 45, 'done'), booking(3, 11, 'Fernlight Clinic', '11:00', 60, 'with_staff'), booking(4, 11, 'Example Cafe', '14:00', 45, 'expected', { late_minutes: 15 }),
    booking(5, 12, 'Ziad', '08:30', 45, 'no_show'), booking(6, 12, 'Karim', '10:00', 45, 'done'), booking(7, 12, 'Jad', '11:30', 45, 'arrived', { checked_in_at: '2026-12-24T08:08:00Z' }), booking(8, 12, 'Nour', '14:30', 30, 'requested'),
    booking(9, 13, 'Example Bakery', '09:00', 60, 'done'), booking(10, 13, 'Lara', '10:30', 75, 'with_staff'), booking(11, 13, 'Reem', '12:00', 45, 'arrived', { checked_in_at: '2026-12-24T08:16:00Z' }), booking(12, 13, 'Comet Juniors', '13:30', 60, 'pending_payment'),
  ],
};
const ANSWERS = {
  'accounting/overview': OVERVIEW,
  'calendar/desk': DESK,
  'calendar/settings': { time_zone: 'Asia/Amman', booking_page_enabled: true, min_notice_minutes: 60, max_advance_days: 60, slot_step_minutes: 15, reminder_hours_before: 24, payment_hold_minutes: 15, week_start: 'sunday', weekend_days: ['friday'], currency: 'JOD', walkins_enabled: true },
  'calendar/staff': staff, 'calendar/services': services, 'calendar/rooms': [], 'calendar/walkins': [], 'calendar/attendance/unmarked': [],
};
const RIGHTS = ['accounting:read', 'invoices:read', 'invoices:write', 'bills:read', 'payments:write', 'calendar:read', 'calendar:write', 'calendar:front_desk'];

async function open(page: Page, language: Language, path: string, shows: string) {
  await page.clock.setFixedTime(new Date(NOW));
  await allow(page, RIGHTS);
  await answer(page, ANSWERS);
  await speak(page, language);
  await page.goto(path);
  await expect(page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
  await expect(main(page).getByTestId(shows)).toBeVisible();
  await still(page);
}

test.describe('Money overview and front desk on a phone', () => {
  test.use(PHONE);
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  for (const language of ['en', 'ar'] as const) {
    test(`the overview shows every amount whole, ${language}`, async ({ page }) => {
      await open(page, language, '/money', 'money-overview');
      await expect(main(page).getByTestId('cash-amounts').getByRole('listitem')).toHaveCount(6);
      await expectNothingSideways(page);
      await expectAmountsWhole(page);
      await page.setViewportSize({ width: 320, height: 640 });
      await expectNothingSideways(page);
      await expectAmountsWhole(page);
    });

    test(`the front desk counts each state and starts who is waiting, ${language}`, async ({ page }) => {
      await open(page, language, '/calendar/desk', 'desk-list');
      await expect(main(page).getByTestId('desk-count-done')).toContainText('4');
      await expect(main(page).getByTestId('desk-count-arrived')).toContainText('2');
      const start = main(page).getByTestId('desk-waiting-start-7');
      await expect(start).toBeVisible();
      expect((await start.boundingBox())!.height).toBeGreaterThanOrEqual(44);
      await expectNothingSideways(page);
      await page.setViewportSize({ width: 320, height: 640 });
      await expectNothingSideways(page);
    });
  }
});

test.describe('Pictures of the Money overview and the front desk', { tag: '@pictures' }, () => {
  test.skip(!PICTURES, 'taken only when the workflow is started with pictures on');
  test.afterEach(async ({ page }) => {
    await speak(page, 'en');
  });

  const wide = { viewport: { width: 1440, height: 1300 } };
  const phone = { ...PHONE, viewport: { width: 390, height: 2400 }, deviceScaleFactor: 2 };
  for (const [size, use] of [['wide', wide], ['phone', phone]] as const) for (const colorScheme of ['light', 'dark'] as const) test.describe(`${size} ${colorScheme}`, () => {
    test.use({ ...use, colorScheme });
    for (const language of ['en', 'ar'] as const) test(language, async ({ page }, testInfo) => {
      test.setTimeout(120_000);
      await open(page, language, '/money', 'money-overview');
      await picture(page, testInfo, `look-money-${size}-${language}-${colorScheme}`);

      await open(page, language, '/calendar/desk', size === 'phone' ? 'desk-list' : 'desk-columns');
      await picture(page, testInfo, `look-desk-${size}-${language}-${colorScheme}`);
      if (size === 'wide') {
        await main(page).getByTestId('desk-card-3').click();
        await still(page);
        await picture(page, testInfo, `look-desk-selected-${language}-${colorScheme}`);
        await main(page).getByRole('button', { name: /^(List|قائمة)$/ }).click();
        await expect(main(page).getByTestId('desk-list')).toBeVisible();
        await still(page);
        await picture(page, testInfo, `look-desk-list-${language}-${colorScheme}`);
      }
    });
  });
});
