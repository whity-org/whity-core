import { expect, type Page } from '@playwright/test';
import { whole } from './support/phone';
import { phonePages } from './support/phone-pages';

/** WHIT-1853: the settings and report tables on a phone. Each row is a block, and the front desk shows one person at a time. */

const at = '2026-12-20 08:00:00';
const main = (page: Page) => page.locator('main').first();

const rates = { early_cancels: 0, no_show_rate: 0.2, late_cancel_rate: 0.1, missed_rate: 0.3, unmarked_share: 0 };
const totals = { came: 1286, no_show: 24, late_cancels: 12, unmarked: 2, due: 1324, ...rates };
const appointments = {
  from: '2026-11-30T21:00:00Z', to: '2026-12-31T21:00:00Z', previous_from: '2026-10-31T21:00:00Z', by: 'staff', totals, previous: { ...totals, came: 1100, no_show_rate: 0.1 }, truncated: false, own: false, time_zone: 'Asia/Amman',
  rows: [{ key: '11', label: 'Sara Haddad', ...totals }, { key: '12', label: 'Ibrahim Mansour with a rather long family name', ...totals, came: 4, no_show: 1, due: 5 }],
};

const people = [[11, 'Sara Haddad'], [12, 'Emad Nasser'], [13, 'Ibrahim Mansour']] as const;
const staff = people.map(([profile_id, display_name], i) => ({ profile_id, display_name, bookable: true, sort_order: i, feed_enabled: false, unit_id: null, time_zone: null }));
const service = { id: 1, name: { en: 'Cake tasting', ar: 'تذوّق الكعك' }, duration_minutes: 45, buffer_before_minutes: 0, buffer_after_minutes: 0, price_minor: null, currency: 'JOD', bookable_online: true, active: true, sort_order: 0, staff_profile_ids: [11, 12, 13] };
const settings = { time_zone: 'Asia/Amman', booking_page_enabled: true, min_notice_minutes: 60, max_advance_days: 60, slot_step_minutes: 15, reminder_hours_before: 24, payment_hold_minutes: 15, week_start: 'sunday', weekend_days: ['friday'], currency: 'JOD', walkins_enabled: false };
const booking = (id: number, profile_id: number, name: string, hour: string, desk_status: string) => ({
  id, service_id: 1, profile_id, customer_profile_id: null, customer: { name }, starts_at: `2026-12-24T${hour}:00:00Z`, ends_at: `2026-12-24T${hour}:45:00Z`, status: 'confirmed', source: 'staff', price_minor: null, created_at: at, room_id: null, desk_status,
});
const desk = {
  date: '2026-12-24', time_zone: 'Asia/Amman', now: '2026-12-24T08:30:00Z', full: true, waitlist_count: 0,
  bookings: [booking(1, 11, 'Learnco', '07', 'done'), booking(2, 11, 'Northwind', '08', 'with_staff'), booking(3, 12, 'Maha Khalil', '08', 'expected'), booking(4, 13, 'Example Bakery', '09', 'expected')],
};

const field = (id: number, key: string, en: string, ar: string, kind: string, over = {}) => ({
  id, record_type: 'contact', key, label: { en, ar }, kind, options: [], show_in_list: true, required: false, edit_permission: null, sort_order: id, archived: false, merge_field: `contact.${key}`, used_by: 12, created_at: at, ...over,
});
const formKey = (id: number, label: string, allowed_origins: string[], revoked_at: string | null) => ({ id, plugin: 'shop', form: 'order-request', kind: null, label, key_hint: 'pk_example', allowed_origins, created_at: at, revoked_at });
const affiliate = (id: number, code: string, name: string, amount_minor: number) => ({
  id, code, name, email: `${code}@example.com`, commission_bp: 2000, window_months: 12, promotion_id: null, is_active: true, referral_count: 14, converted_count: 5, balances: [{ currency: 'JOD', amount_minor }],
});
const payout = (id: number, status: string, reference: string | null) => ({ id, total_minor: 123456789, withholding_bp: 500, withholding_minor: 6172839, net_minor: 117283950, currency: 'JOD', status, reference, paid_at: reference === null ? null : at, commission_count: 9 });
const tier = (id: number, name: string) => ({ id, plan_key: `plan-${id}`, name, description: null, is_active: true, is_addon: false, is_system: false, provider: null, sort_order: id });
const entitlements = { 'members.max': 25, 'documents.max': -1 };
const money = (value_minor: number) => [{ currency: 'JOD', count: 3, value_minor, weighted_minor: Math.round(value_minor / 4) }];

phonePages('Settings and report tables', [
  { name: 'appointments-report', path: '/calendar/reports', permissions: ['calendar:read', 'calendar:reports'], answers: { 'calendar/attendance/report': appointments, 'calendar/settings': settings, 'calendar/staff': staff, 'calendar/services': [service], 'calendar/rooms': [] }, shows: 'Sara Haddad' },
  {
    name: 'front-desk', path: '/calendar/desk', permissions: ['calendar:read', 'calendar:front_desk'], within: '[data-testid="desk-columns"]', shows: 'Learnco',
    answers: { 'calendar/desk': desk, 'calendar/settings': settings, 'calendar/staff': staff, 'calendar/services': [service], 'calendar/rooms': [] },
    before: async (page) => {
      await main(page).getByRole('button', { name: /^(Columns|أعمدة)$/ }).click();
      await expect(main(page).getByTestId('desk-column-picker')).toBeVisible();
    },
  },
  {
    name: 'sales-report', path: '/sales/reports', permissions: ['deals:read', 'deals:reports', 'leads:read'], shows: '1,286',
    answers: {
      'crm/pipelines': [], 'crm/people': [],
      'crm/reports/by_stage': {
        key: 'by_stage', from: '2026-11-30 21:00:00', to: '2026-12-31 21:00:00', previous_from: '2026-10-31 21:00:00', own: false, previous: null, totals: { count: 6, money: money(128600000) },
        rows: [['New', 'جديدة', 1286000], ['Waiting for the final price', 'بانتظار السعر النهائي', 127314000]].map(([en, ar, value], i) => ({ key: String(i), label: { en, ar }, count: 3, probability: 25, money: money(Number(value)) })),
      },
    },
  },
  {
    name: 'fields', path: '/admin/settings/fields', permissions: ['fields:manage', 'contacts:read'], shows: 'delivery_instructions',
    answers: {
      'custom-fields/record-types': [{ key: 'contact', label: 'Contacts', label_ar: 'جهات الاتصال', count: 2 }],
      'custom-fields': [field(1, 'delivery_instructions_for_the_driver', 'Delivery instructions for the driver', 'تعليمات التوصيل للسائق', 'textarea'), field(2, 'flour', 'Flour', 'الطحين', 'select', { archived: true, used_by: 0 })],
    },
  },
  {
    name: 'public-forms', path: '/admin/settings/public-forms', permissions: ['public_form_keys:manage'], shows: 'Website orders',
    answers: { 'public-form-keys': whole({ data: [formKey(1, 'Website orders', ['https://shop.example.com', 'https://a-rather-long-address.northwind.example.com'], null), formKey(2, 'Old site', [], at)], meta: { forms: [{ plugin: 'shop', form: 'order-request', kind: null }], bot_check_ready: true } }) },
  },
  {
    name: 'ai-models', path: '/admin/settings/ai-models', permissions: ['settings:manage'], shows: 'claude',
    answers: { 'workspace/ai': { providers: [], local_runner: false, default_provider: null, usage: [{ provider: 'anthropic', model: 'claude-haiku-5-5', calls: 1286, input_tokens: 123456789, output_tokens: 9876543 }] } },
  },
  { name: 'translations', path: '/admin/translations', permissions: ['translations:manage'], answers: {}, within: 'tbody tr:nth-child(3)', shows: '' },
  {
    name: 'affiliates-and-plans', path: '/admin/billing', permissions: ['plans:manage'], shows: 'RAINBOW',
    answers: {
      plans: [tier(1, 'Plus'), tier(2, 'Professional')], 'plans/1': { ...tier(1, 'Plus'), entitlements }, 'plans/2': { ...tier(2, 'Professional'), entitlements }, 'plans/1/prices': [], 'plans/2/prices': [],
      affiliates: [affiliate(7, 'RAINBOW', 'Northwind Bakeries of Greater Amman', 123456789), affiliate(8, 'LEARNCO', 'Learnco', 0)], 'affiliates/7/payouts': [payout(1, 'draft', null), payout(2, 'paid', 'TRF-2026-000142')],
    },
    before: async (page) => {
      const row = main(page).getByRole('row').filter({ hasText: 'RAINBOW' });
      await row.locator('[aria-expanded]').click();
      await expect(main(page).getByText('TRF-2026-000142')).toBeVisible();
    },
  },
]);
