import { whole } from './support/phone';
import { phonePages } from './support/phone-pages';

/** WHIT-1852: the administration lists on a phone. The state by the name, and no line that says nothing. */

const at = '2026-12-20 08:00:00';
const LONG = 'Northwind Bakeries and Kitchens of Greater Amman';
const pages = (records: unknown[], over: Record<string, unknown> = {}) => whole({ data: records, pagination: { page: 1, perPage: 25, total: records.length, totalPages: 1 }, ...over });

const users = ([
  ['Sara Haddad', 'member', 'Shop on Rainbow Street', true, 'active', at], ['Emad Nasser', 'admin', null, false, 'active', null], ['Ibrahim Mansour with a rather long family name', 'member', null, false, 'inactive', at],
] as const).map(([name, role, ouName, enabled, accountStatus, lastActiveAt], i) => ({
  id: 501 + i, name, displayName: name, email: `${name.split(' ')[0].toLowerCase()}.${name.split(' ')[1].toLowerCase()}@northwind.example.com`, role, roleId: 2, tenantId: 1, ou_id: null, ouName,
  createdAt: at, lastActiveAt, twoStep: { enabled, required: !enabled, requiredDirectly: false }, status: 'active', kind: 'member', accountStatus, authMethod: 'local',
}));
const groups = [['Night bakers', 'Everyone on the night shift in the shop on Rainbow Street'], ['Drivers', null]].map(([name, description], i) => ({ id: i + 1, tenant_id: 1, name, description, rule_kind: 'role', rule_config: {}, created_by: 1, created_at: at, updated_at: at }));
const agent = (id: number, name: string, nameAr: string, over = {}) => ({
  id, slug: `clerk-${id}`, preset: null, name, nameAr, role: 'Reads orders and writes the replies', roleAr: 'يقرأ الطلبات ويكتب الردود', instructions: null, instructionsAr: null, tone: 'plain', language: 'auto', toolsets: [], grant: {},
  status: 'active', createdAt: at, updatedAt: at, paused: false, pausedAt: null, pausedBy: null, updatedBy: null, worksFor: [{ id: 1, name: 'Sara Haddad' }, { id: 2, name: 'Emad Nasser' }], actionsToday: 0, proposalsToday: 0, waiting: 0,
  lastActiveAt: at, onItsOwn: { allowed: 12, askFirst: 3, off: 40 }, mayRead: [], ...over,
});
const documents = ([['Delivery note for the wedding cake', 'DN-2026-0142', 'issued', 1], [`Supply agreement with ${LONG}`, null, 'in_review', 3]] as const).map(([title, number, state, versions], i) => ({
  id: 900 + i, template_name: 'Delivery note', title, number, state, origin_ou_id: null, created_by: 501, created_at: at, withdrawn_at: null, content_url: null, collection_ids: [], starred: i === 0,
  artifacts: Array.from({ length: versions }, (_, n) => ({ id: n + 1, kind: 'pdf', version: n + 1, created_at: at })),
}));
const library = pages(documents, { people: { 501: 'Sara Haddad' }, view: { key: 'all', ou_id: null, collection_id: null }, sort: { key: 'created_at', dir: 'desc' } });
const delegations = ([['user', 'Emad Nasser', null, 'active'], ['role', 'member', '2027-01-15 00:00:00', 'expired']] as const).map(([granteeType, granteeName, expiresAt, status], i) => ({
  id: i + 1, tenantId: 1, grantorUserId: 501, granteeType, granteeId: 502, permission: 'documents:approve', ouId: null, grantedAt: at, revokedAt: null, expiresAt, status, grantorName: 'Sara Haddad', granteeName, ouName: null, permissionDescription: null,
}));
const bills = ([['W-2026-0012', 'open', 123456789, 123456789], ['W-2026-0011', 'paid', 4900, 0]] as const).map(([number, status, total_minor, balance_minor], i) => ({
  id: 12 - i, number, status, currency: 'USD', total_minor, balance_minor, amount_paid_minor: total_minor - balance_minor, total_formatted: '', balance_formatted: '', issued_at: at, due_at: '2027-01-03', paid_at: null, seller_name: 'Whity', buyer_name: 'Example Bakery',
}));
const invitations = [['maha@learnco.example.com', 'pending'], ['a.rather.long.address@northwind-bakeries.example.com', 'expired']].map(([email, status], i) => ({ id: i + 1, email, role_id: 2, role_name: 'member', status, expires_at: at, created_at: at }));

phonePages('Administration lists', [
  { name: 'users', path: '/admin/users', permissions: [], answers: { users: pages(users) }, shows: 'Sara Haddad' },
  {
    name: 'invitations', path: '/admin/users', permissions: [], answers: { users: pages(users), invitations }, shows: 'maha@learnco.example.com',
    before: async (page) => page.locator('main').first().getByRole('tab').last().click(),
  },
  {
    name: 'my-agents', path: '/admin/my-agents', permissions: ['agents:manage'], shows: 'Order clerk',
    answers: { 'me/agents': [agent(1, 'Order clerk', '', { nameAr: null, assignment: { id: 1, principalId: 'a', createdAt: at } }), agent(2, 'Stock clerk', '', { nameAr: null, assignment: null })] },
  },
  {
    name: 'connected-apps', path: '/admin/ai-principals', permissions: ['mcp:manage'], shows: 'Bakery helper',
    answers: { 'mcp/tokens': whole({ tokens: [{ jti: 'a', name: 'Bakery helper', principal_kind: 'token', scope: [], expires_at: null, created_at: at, last_used_at: at, asks_first: true }], ask_first_required: false }) },
  },
  {
    name: 'tasks', path: '/tasks', permissions: ['tasks:read', 'tasks:write'], shows: 'Order flour for the week',
    answers: { tasks: { tasks: ['Order flour for the week', 'Print the new price list'].map((title, i) => ({ id: `t${i}`, title, column: 'todo', due_date: i === 0 ? '2026-12-01' : null, completed_at: null, project: { id: 'p', name: 'Shop' }, assignee: { kind: 'person', name: 'Sara Haddad' }, gate: 'none', labels: [] })) } },
  },
  {
    name: 'notes', path: '/admin/document-sources', permissions: ['documents:read', 'documents:write'], shows: 'How we open the shop',
    answers: {
      'document-sources': whole({
        data: ([['How we open the shop', 'wiki'], ['Ideas for the new cake', 'note']] as const).map(([title, kind], i) => ({
          id: i + 1, tenant_id: 1, kind, title, lang: 'en', default_view: 'page', full_width: false, scope: 'tenant', required_permission: null, ou_id: null, published_version: null, created_by: 501, created_at: at, updated_at: at,
        })),
        people: { 501: 'Sara Haddad' },
      }),
    },
  },
  {
    name: 'agent-activity', path: '/admin/agent-activity', permissions: ['agents:manage'], shows: 'Added Learnco to the contacts', within: '[data-slot="tabs-card"]',
    answers: {
      'me/agent-proposals': [],
      'me/agent-actions': [{ id: 1, status: 'done', tool: 'contacts_create', summary: 'Added Learnco to the contacts', agent: { name: 'Order clerk', nameAr: null }, permissions: ['contacts:write'], arguments: {}, proposalId: null, undoWindowSeconds: null, undoableUntil: null, undoneBy: null, undoneAt: null, createdAt: '2026-12-20T08:00:00Z', toolInfo: null }],
    },
  },
  {
    name: 'fields-tabs', path: '/admin/settings/fields', permissions: ['fields:manage', 'contacts:read'], shows: 'Delivery notes',
    answers: {
      'custom-fields/record-types': [{ key: 'contact', label: 'Contacts', label_ar: 'جهات الاتصال', count: 1 }, { key: 'item', label: 'Items', label_ar: 'الأصناف', count: 0 }],
      'custom-fields': [{ id: 1, record_type: 'contact', key: 'delivery', label: { en: 'Delivery notes', ar: 'Delivery notes' }, kind: 'textarea', options: [], show_in_list: true, required: false, edit_permission: null, sort_order: 1, archived: false, merge_field: 'contact.delivery', used_by: 12, created_at: at }],
    },
  },
  { name: 'user-groups', path: '/admin/user-groups', permissions: [], answers: { 'user-groups': pages(groups), 'user-groups/usage': [{ id: 1, now: 12, route_templates: [{ id: 1, name: 'Leave' }] }, { id: 2, now: 0, route_templates: [] }] }, shows: 'Night bakers' },
  { name: 'roles', path: '/admin/roles', permissions: [], answers: {}, shows: '' },
  { name: 'agents', path: '/admin/agents', permissions: [], answers: { agents: [agent(1, 'Order clerk', 'موظف الطلبات'), agent(2, 'Stock clerk for the shop on Rainbow Street', 'موظف المخزون في محل شارع الرينبو', { paused: true, lastActiveAt: null })] }, shows: '12' },
  { name: 'documents', path: '/admin/document-library', permissions: [], answers: { documents: library }, shows: 'DN-2026-0142' },
  { name: 'delegations', path: '/admin/delegations', permissions: ['delegation:manage'], answers: { delegations, 'away-periods': [] }, shows: 'Emad Nasser' },
  { name: 'billing', path: '/billing', permissions: ['billing:read'], answers: { 'billing/invoices': bills }, shows: 'W-2026-0012' },
], { computer: true });
