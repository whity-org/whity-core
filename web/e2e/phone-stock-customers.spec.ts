import { expect, type Page } from '@playwright/test';
import { phonePages } from './support/phone-pages';
import { whole } from './support/phone';

/** WHIT-1851: the pages about stock and customers on a phone. Short cards, and no table wider than the screen. */

const LONG = 'Northwind Bakeries and Kitchens of Greater Amman';
const at = '2026-12-20 08:00:00';
const pages = (records: unknown[]) => whole({ data: records, pagination: { page: 1, perPage: 25, total: records.length, totalPages: 1 } });

const contacts = ([
  ['Learnco', 'company', '+962790000001', [{ id: 1, name: 'Wholesale' }], true, false], [LONG, 'company', '', [], true, true], ['Emad Nasser', 'person', '+962790000002', [], true, false],
] as const).map(([name, kind, mobile, tags, is_customer, is_supplier], i) => ({
  id: i + 1, name, kind, mobile, tags, is_customer, is_supplier, contact_person: '', email: '', phone: '', tax_number: '', payment_terms: '', address: '', notes: '', profile_id: null,
  company_name: kind === 'person' ? 'Learnco' : null, job_title: '', fields: {}, archived: false, created_at: at, updated_at: at,
}));

const unit = { id: 2, code: 'kg', name: 'kg', names: { en: 'kg', ar: 'كغ' }, dimension: 'mass', decimals: 3, to_base_num: 1, to_base_den: 1, seeded: true, archived: false };
const item = (id: number, en: string, ar: string, sku: string, on_hand: string, sale_price_minor: number | null, over = {}) => ({
  id, name: en, names: { en, ar }, description: '', kind: 'stocked', category_id: null, base_unit: unit, tracking: 'none', expires: false, sale_price_minor, purchase_price_minor: null, currency: 'JOD', tax_category: '',
  variants: [{ id: id * 10, item_id: id, sku, options: {}, barcodes: [], sale_price_minor: null, purchase_price_minor: null, on_hand, archived: false }],
  units: [], on_hand, fields: {}, archived: false, created_at: at, updated_at: at, ...over,
});
const items = [
  item(7, 'Flour', 'طحين', 'FLOUR-50', '1448.000', 21000), item(8, 'Wedding cake, three layers, with fresh flowers', 'كعكة زفاف من ثلاث طبقات مع ورود طبيعية', 'CAKE-WEDDING-3', '2.000', 1234567890),
  item(9, 'Decorating, per hour', 'التزيين بالساعة', 'DECOR', '0.000', 1333333, { kind: 'service' }), item(10, 'Rye bread', 'خبز الشيلم', 'RYE', '0.000', null, { archived: true }),
];
const place = (id: number, en: string, ar: string, address = '') => ({ id, parent_id: null, kind: 'warehouse', virtual_role: null, name: en, names: { en, ar }, code: `P${id}`, ou_id: null, address, is_active: true, created_at: at, updated_at: at });
const places = [place(1, 'Main store', 'المخزن الرئيسي', 'Rainbow Street, Amman'), place(3, 'Shop on Rainbow Street', 'المحل في شارع الرينبو')];
const level = (item_id: number, location_id: number, on_hand: string) => ({ item_id, variant_id: item_id * 10, sku: 'FLOUR-50', location_id, lot_id: null, on_hand, reserved: '0.000', available: on_hand, unit: 'kg', decimals: 3, updated_at: at });
const operation = (id: number, kind: string, status: string, lines: unknown[], over = {}) => ({
  id, kind, number: `${kind === 'count' ? 'CNT' : kind === 'transfer' ? 'TRF' : 'ADJ'}-00${id}`, status, location_id: 1, from_location_id: 1, to_location_id: 3, category_id: null, reason_code: 'spoiled', note: '', is_blind: false,
  value_minor: null, currency: 'JOD', route_id: null, batch_key: null, sent_batch_key: null, source_plugin: null, created_by_profile_id: 11, created_by_name: 'Sara Haddad', agent_id: null, on_behalf_of_profile_id: null,
  done_by_profile_id: null, done_by_name: null, occurred_at: null, submitted_at: null, sent_at: status === 'draft' ? null : at, done_at: status === 'done' ? at : null, cancelled_at: null, created_at: at, updated_at: at, line_count: 10, counted_count: status === 'draft' ? 3 : 10, lines, ...over,
});
const line = (id: number, from: (typeof items)[number], over = {}) => ({
  id, variant_id: from.id * 10, item_id: from.id, item_name: from.name, item_names: from.names, sku: from.variants[0].sku, unit: 'kg', decimals: 3, reason_code: 'spoiled', note: '', value_minor: null, currency: 'JOD',
  counted: null, expected: '1448.000', difference: null, change: '-2.500', counted_at: null, counted_by_profile_id: null, ...over,
});
const inventory = {
  'inventory/units': [unit], 'inventory/categories': [], 'inventory/locations': places, 'inventory/items': pages(items),
  'inventory/stock': [level(7, 1, '1400.000'), level(7, 3, '48.000'), level(8, 3, '2.000')],
  'inventory/reorder-rules': [{ id: 9, item_id: 7, item_name: 'Flour', variant_id: 70, sku: 'FLOUR-50', location_id: 3, unit: 'kg', decimals: 3, min_quantity: '50.000', order_up_to: '200.000', supplier_contact_id: null, lead_days: null, is_active: true, is_below: true, below_since: null, available: '48.000', suggested_quantity: '152.000' }],
  'inventory/settings': { approve_adjustments_above: null, approve_counts_above: null, adjustment_route_template_id: null, count_route_template_id: null, transfers_one_step: false, purchase_route_template_id: null, over_receipt_percent: 0, fefo: true, expiry_warning_days: 14 },
  'inventory/reasons': [{ id: 1, code: 'spoiled', name: 'Spoiled', names: { en: 'Spoiled', ar: 'فاسد' }, direction: 'out', is_waste: true, is_seeded: true, archived: false }],
  'inventory/lots/expiring': [
    { id: 1, variant_id: 70, item_id: 7, item_name: 'Flour', item_names: { en: 'Flour', ar: 'طحين' }, sku: 'FLOUR-50', code: 'LOT-2026-118', is_serial: false, made_on: null, expires_on: '2026-12-01', on_hand: '1448.000', unit: 'kg', places: [{ location_id: 1, on_hand: '1400.000' }, { location_id: 3, on_hand: '48.000' }], created_at: at },
  ],
};
const stock = ['inventory:read', 'inventory:write', 'stock:adjust', 'stock:count', 'stock:transfer'];
const counted = operation(40, 'count', 'done', [
  line(1, items[0], { counted: '1440.000', difference: '-8.000', value_minor: -168000 }), line(2, items[1], { counted: '1448.000', difference: '1446.000', value_minor: 1234567890 }), line(3, items[3], { expected: '0.000', counted: '0.000', difference: '0.000' }),
]);

const program = { id: 1, kind: 'points', name: 'Fresh points', names: { en: 'Fresh points', ar: 'نقاط الخبز الطازج' }, descriptions: null, status: 'live', earn: null, most_at_once: 1, tiers: [], expire_days: null, created_at: at, members: 240, rewards: [] };
const tier = { name: 'Gold', names: { en: 'Gold', ar: 'ذهبي' }, from: 1000 };
const members = ([['Emad Nasser', 1250, tier], [LONG, 1234567, null]] as const).map(([name, balance, level], i) => ({
  id: i + 1, program_id: 1, kind: 'points', contact: { id: i + 1, name, mobile: '+962790000001', archived: false }, code: `FRESH-00${i + 1}`, balance, lifetime: balance, tier: level, next_tier: null, expires_next: null, last_entry_at: i === 0 ? at : null, joined_at: at,
}));

const account = (id: number, code: string, en: string, ar: string, depth: number, balance_minor: number) => ({ id, parent_id: null, code, name: en, names: { en, ar }, type: 'asset', subtype: '', is_group: depth < 2, role: null, allows_manual: true, archived_at: null, balance_minor, depth });
const accounts = [
  account(1, '1000', 'What we own', 'الأصول', 0, 1234567890), account(2, '1100', 'Cash and bank', 'النقد والبنك', 1, 1234567890), account(3, '1110', 'Cash drawer in the shop on Rainbow Street', 'صندوق النقد في المحل في شارع الرينبو', 2, 34567890),
];
const bill = (id: number, total_minor: number, status: string) => ({ id, number: `INV-2026-0${id}`, kind: 'invoice', type: 'invoice', status, overdue: false, contact_id: 1, contact_name: 'Learnco', currency: 'JOD', total_minor, due_minor: 0, issue_date: '2026-12-20', due_date: '2027-01-03' });
const customer = {
  'contacts/1': contacts[0], 'custom-fields': [], 'accounting/invoices': [bill(142, 1234567890, 'paid'), bill(141, 96000000, 'issued')],
  'accounting/reports/aged-receivables': { as_of: '2026-12-24', basis: 'due_date', currency: 'JOD', rows: [{ contact_id: 1, contact_name: 'Learnco', not_due: 0, days_1_30: 96000000, balance_minor: 1234567890 }], totals: { balance_minor: 1234567890 } },
  'accounting/customers/1/statement': {
    contact: { id: 1, name: 'Learnco' }, from: '2026-10-01', to: '2026-12-24', currency: 'JOD', opening_minor: 1234567890, closing_minor: 1234567890,
    lines: [
      { line_id: 1, entry_id: 1, number: 'INV-2026-0142', date: '2026-12-20', memo: 'Bread for the new branch', debit_minor: 1234567890, credit_minor: 0, balance_minor: 2469135780 },
      { line_id: 2, entry_id: 2, number: 'RCP-2026-0071', date: '2026-12-21', memo: '', debit_minor: 0, credit_minor: 1234567890, balance_minor: 1234567890 },
    ],
  },
};
const sees = ['contacts:read', 'contacts:write', 'invoices:read', 'accounting:read', 'loyalty:read'];

/** The statement is the last tab, or in More when it doesn't fit. */
async function openStatement(page: Page): Promise<void> {
  const part = page.getByTestId('contact-money');
  await expect(part.getByRole('tab').first()).toBeVisible();
  const items = page.getByRole('menuitem');
  // The tabs are measured again when the person's permissions arrive, so the last
  // one can turn into More between looking and clicking: go on until it shows.
  await expect(async () => {
    if ((await items.count()) === 0) await part.getByRole('tab').last().click({ timeout: 2_000 });
    if ((await items.count()) > 0) await items.last().click({ timeout: 2_000 });
    await expect(part.getByText('RCP-2026-0071').first()).toBeVisible({ timeout: 2_000 });
  }).toPass();
}

phonePages('Stock and customers', [
  { name: 'contacts', path: '/contacts', permissions: sees, answers: { contacts: pages(contacts), 'contacts/tags': [], 'custom-fields': [] }, shows: 'Learnco' },
  { name: 'contact-money', path: '/contacts/1', permissions: sees, answers: customer, shows: 'INV-2026-0142' },
  { name: 'contact-statement', path: '/contacts/1', permissions: sees, answers: customer, shows: 'RCP-2026-0071', before: openStatement },
  { name: 'stock', path: '/inventory', permissions: stock, answers: inventory, shows: 'FLOUR-50' },
  { name: 'items', path: '/inventory?tab=items', permissions: stock, answers: inventory, shows: 'CAKE-WEDDING-3' },
  { name: 'places', path: '/inventory?tab=places', permissions: stock, answers: inventory, shows: 'P1' },
  { name: 'batches', path: '/inventory?tab=batches', permissions: stock, answers: inventory, shows: 'LOT-2026-118' },
  { name: 'counts', path: '/inventory?tab=counts', permissions: stock, answers: { ...inventory, 'inventory/operations': [operation(41, 'count', 'draft', []), counted] }, shows: 'CNT-0041' },
  { name: 'transfers', path: '/inventory?tab=transfers', permissions: stock, answers: { ...inventory, 'inventory/operations': [operation(51, 'transfer', 'in_transit', []), operation(50, 'transfer', 'done', [])] }, shows: 'TRF-0051' },
  { name: 'counting', path: '/inventory/counts/41', permissions: stock, answers: { ...inventory, 'inventory/operations/41': operation(41, 'count', 'draft', [line(1, items[0]), line(2, items[1])]) }, shows: 'FLOUR-50' },
  { name: 'counted', path: '/inventory/counts/40', permissions: stock, answers: { ...inventory, 'inventory/operations/40': counted }, shows: 'CAKE-WEDDING-3' },
  { name: 'waste', path: '/inventory/adjustments', permissions: stock, answers: { ...inventory, 'inventory/operations': [operation(61, 'adjustment', 'done', [line(1, items[1], { value_minor: -1234567890, note: 'Fell in the van' }), line(2, items[0])])] }, shows: '-2.5' },
  { name: 'loyalty', path: '/sales/loyalty', permissions: sees, answers: { 'loyalty/programs': [program], 'loyalty/members': whole({ data: members, meta: { total: 2, limit: 50, offset: 0 } }) }, shows: 'FRESH-001' },
  { name: 'loyalty-programs', path: '/sales/loyalty/programs', permissions: sees, answers: { 'loyalty/programs': [program] }, shows: '240' },
  { name: 'accounts', path: '/money/accounts', permissions: sees, answers: { 'accounting/accounts': accounts, 'accounting/books': { base_currency: 'JOD' } }, shows: '1110' },
], { computer: true });
