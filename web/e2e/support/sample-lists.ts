import type { Page } from '@playwright/test';

/**
 * Made-up records for the lists a browser test looks at, so its checks and
 * pictures don't depend on what other specs left in the database. The rest of
 * the page (sign-in, menu, settings) is the real app.
 */

type Row = Record<string, unknown>;
const DAY = '2026-12-20 09:00:00';

const users: Row[] = ['Amro Saleh', 'Awss Haddad', 'Ahmad Khalil', 'Ibrahim Mansour', 'Emad Nasser', 'Northwind Desk', 'Learnco Support', 'Bakery Till'].map((name, i) => ({
  id: i + 1, profile_id: i + 1, name, display_name: name, email: `${name.toLowerCase().replace(' ', '.')}@example.com`,
  role: 'member', role_name: 'Member', roles: [{ id: 2, name: 'Member' }], status: 'active', is_active: true, created_at: DAY, last_login_at: DAY,
}));
const roles: Row[] = ['Baker', 'Cashier', 'Driver'].map((name, i) => ({ id: i + 1, name, description: 'Example Bakery', permissionCount: 4, created_at: DAY }));
const unit = { id: 1, code: 'kg', name: 'kg', names: { en: 'kg', ar: 'كغ' }, dimension: 'mass', decimals: 2, to_base_num: 1, to_base_den: 1 };
const items: Row[] = ['Flour', 'Butter', 'Rye flour'].map((name, i) => ({
  id: i + 1, name, names: { en: name }, description: '', kind: 'stocked', category_id: null, base_unit: unit, tracking: 'none', expires: false,
  sale_price_minor: 200, purchase_price_minor: 100, currency: 'USD', units: [], on_hand: '12', archived: false, created_at: DAY, updated_at: DAY,
  variants: [{ id: i + 1, item_id: i + 1, sku: `SKU-${i + 1}`, options: {}, barcodes: [], sale_price_minor: 200, purchase_price_minor: 100, on_hand: '12', archived: false }],
}));
const deals: Row[] = ['Cake for Northwind', 'Bread for Learnco'].map((title, i) => ({
  id: i + 1, number: `D-${i + 1}`, title, pipeline_id: 1, stage_id: 1, stage_name: 'New', stage_names: { en: 'New', ar: 'جديد' }, status: 'open',
  value_minor: 31200, currency: 'USD', probability: 40, weighted_minor: 12480, owner_name: null, company_name: null, contact_name: null, source: 'manual',
}));
const leads: Row[] = ['Northwind', 'Learnco'].map((name, i) => ({
  id: i + 1, name, company_name: '', email: 'customer@example.com', mobile: '', phone: '', interest: 'Cakes', estimated_value_minor: 9600, currency: 'USD',
  source: 'manual', source_ref: null, status: 'new', owner_profile_id: null, owner_name: null, disqualify_reason: '', contact_id: null, deal_id: null,
  converted_at: null, created_at: DAY, updated_at: DAY,
}));
const pipelines: Row[] = [{ id: 1, name: 'Sales', names: { en: 'Sales', ar: 'المبيعات' }, archived: false, is_default: true, stages: [{ id: 1, name: 'New', names: { en: 'New', ar: 'جديد' }, archived: false }] }];
const everywhere = [
  { type: 'contact', label: { en: 'Customer', ar: 'عميل' }, results: [{ type: 'contact', id: '1', title: 'Northwind', subtitle: 'Amman', url: '/contacts/1' }] },
  { type: 'invoice', label: { en: 'Invoice', ar: 'فاتورة' }, results: [{ type: 'invoice', id: '142', title: 'INV-2026-0142 · Northwind', subtitle: '$312.00', url: '/money/invoices/142' }] },
];

const LISTS: Record<string, Row[]> = {
  '/users': users,
  '/roles': roles,
  '/invitations': [],
  '/inventory/units': [unit],
  '/inventory/items': items,
  '/inventory/locations': [],
  '/inventory/categories': [],
  '/inventory/stock': [],
  '/inventory/reorder-rules': [],
  '/inventory/lots/expiring': [],
  '/crm/pipelines': pipelines,
  '/crm/deals': deals,
  '/crm/leads': leads,
};
const ALLOWED = ['users:read', 'roles:read', 'inventory:read', 'inventory:write', 'deals:read', 'deals:write', 'leads:read', 'leads:write', 'documents:read'];

export async function showSampleLists(page: Page): Promise<void> {
  await page.route(
    (url) => url.pathname.startsWith('/api/v1/') && url.pathname.slice(7) in LISTS,
    async (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      const url = new URL(route.request().url());
      const words = (url.searchParams.get('q') ?? '').toLowerCase();
      const data = LISTS[url.pathname.slice(7)].filter((row) => String(row.title ?? row.name).toLowerCase().includes(words));
      const total = data.length;
      return route.fulfill({ json: { data, total, pagination: { page: 1, perPage: 50, total, totalPages: 1 } } });
    },
  );
  await page.route((url) => url.pathname === '/api/v1/search', (route) => route.fulfill({ json: { data: everywhere } }));
  await page.route((url) => url.pathname === '/api/v1/document-templates', (route) => route.fulfill({ status: 403, json: { error: 'Forbidden' } }));
  await page.route((url) => url.pathname === '/api/v1/me/capabilities', async (route) => {
    const response = await route.fetch();
    const body = await response.json();
    const had: string[] = Array.isArray(body?.data?.permissions) ? body.data.permissions : [];
    await route.fulfill({ response, json: { ...body, data: { ...body.data, permissions: [...new Set([...had, ...ALLOWED])] } } });
  });
}
