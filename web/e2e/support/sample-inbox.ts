import type { Page } from '@playwright/test';

/**
 * A made-up inbox for the browser: items of mixed kinds, two agents' requests
 * and a few notices, so checks and pictures don't depend on what other specs
 * left in the database. The rest of the page is the real app.
 */

type Row = Record<string, unknown>;
interface Entry {
  source: string;
  /** Minutes ago. */
  ago: number;
  urgent?: boolean;
  item?: Row;
  proposal?: Row & { id: number };
}

const at = (minutes: number) => new Date(Date.now() - minutes * 60_000).toISOString().slice(0, 19).replace('T', ' ');
const key = (row: Entry) => (row.proposal ? `proposal:${row.proposal.id}` : `${row.source}:${String(row.item?.id)}`);

export function sampleProposal(id: number, ago: number, more: Row): Row & { id: number } {
  return {
    id, agent: { name: 'Sales agent', nameAr: 'مساعد المبيعات' }, status: 'waiting', tool: 'post_api_contacts', tier: 1, summary: '', subject: null, arguments: {},
    diff: null, permissions: [], undoWindowSeconds: 1800, result: null, decidedAt: null, expiresAt: at(-900), createdAt: at(ago), action: null, items: null, agentPaused: false, ...more,
  };
}

function waiting(ar: boolean, many: boolean): Entry[] {
  const L = (en: string, arabic: string) => (ar ? arabic : en);
  const person = (id: number, name: string) => ({ kind: 'person', profile_id: id, name });
  const item = (source: string, ago: number, id: string, title: string, subtitle: string | null, type: string, rid: string, meta: Row, sender: Row | null = null, urgent = false): Entry => ({
    source, ago, urgent, item: { id, title, subtitle, status: 'waiting', resource_type: type, resource_id: rid, sender, urgent, meta },
  });
  const routed = (id: string, doc: number, title: string, subtitle: string, ago: number, sender: Row, meta: Row = {}) =>
    item('document_routing', ago, id, title, subtitle, 'document', String(doc), {
      route_id: 5, step_id: 6, document_id: doc, subject_type: 'document', subject_id: doc, open: true, arrived_by: 'issued', decision: true, document_withdrawn: false, ...meta,
    }, sender);
  const asked = (id: number, ago: number, more: Row): Entry => ({ source: 'agent_proposals', ago, proposal: sampleProposal(id, ago, more) });
  const ahmad = person(9, L('Ahmad Khalil', 'أحمد خليل'));
  const awss = person(8, L('Awss Haddad', 'أوس حداد'));
  return [
    item('payments', 40, '9', 'Payment', null, 'payment', '9', { text: 'payment_waiting', amount: '$120.00', customer: 'Northwind', reason: 'amount' }, null, true),
    asked(31, 12, { summary: 'Send an invoice', subject: 'INV-2026-0142 · $312.00 · Northwind', tier: 2, undoWindowSeconds: null, permissions: ['invoices:write'], toolInfo: { plainName: 'Send an invoice', plainNameAr: 'إرسال فاتورة' } }),
    asked(32, 18, { summary: 'Add a contact', permissions: ['contacts:write'], arguments: { name: 'Learnco', phone: '06 555 0142' }, toolInfo: { plainName: 'Add a contact', plainNameAr: 'إضافة جهة اتصال' } }),
    routed('88', 12, L('Purchase of flour and butter', 'شراء طحين وزبدة'), L('Purchase request', 'طلب شراء'), 25, ahmad),
    item('messages', 38, '52', L('Emad Nasser', 'عماد ناصر'), L('Do you make cakes without nuts?', 'هل تصنعون كعكًا بلا مكسرات؟'), 'conversation', '52', { channel: 'whatsapp' }),
    item('opinions', 70, '4', L('New oven for the second branch', 'فرن جديد للفرع الثاني'), null, 'opinion', '14', { text: 'opinion_requested', subject_type: 'document', subject_id: 14, answered: false }, awss),
    routed('87', 15, L('Leave request, 3 to 5 January', 'طلب إجازة، 3 إلى 5 يناير'), L('Leave', 'إجازة'), 190, person(10, L('Ibrahim Mansour', 'إبراهيم منصور'))),
    item('crm', 300, '61', 'x', null, 'crm_deal', '6', { text: 'next_step', kind: 'call', subject: L('Call about the wedding cake', 'مكالمة بشأن كعكة الزفاف'), about: 'Northwind' }),
    routed('85', 17, L('Supplier contract, Northwind', 'عقد توريد، Northwind'), L('Contract', 'عقد'), 1700, awss, { arrived_by: 'returned', decision: false }),
    ...(many ? Array.from({ length: 60 }, (_, i) => routed(`m${i}`, 200 + i, `Order ${200 + i}`, 'Order', 6000 + i, ahmad)) : []),
  ];
}

export async function showSampleInbox(page: Page, { arabic = false, many = false } = {}): Promise<void> {
  const L = (en: string, ar: string) => (arabic ? ar : en);
  const gone = new Set<string>();
  const all = waiting(arabic, many);
  const open = () => all.filter((row) => !gone.has(key(row)));

  await page.route((url) => url.pathname === '/api/v1/me/waiting', (route) => {
    const q = new URL(route.request().url()).searchParams;
    const source = q.get('source');
    const rows = q.get('state') === 'done' ? [] : open();
    const listed = rows.filter((row) => source === null || row.source === source).sort((a, b) => Number(b.urgent ?? false) - Number(a.urgent ?? false) || a.ago - b.ago);
    const start = Number(q.get('cursor') ?? 0);
    const end = start + Number(q.get('limit') ?? 25);
    const proposals = open().filter((row) => row.proposal).length;
    return route.fulfill({
      json: {
        data: listed.slice(start, end).map((row) => ({
          key: key(row), kind: row.proposal ? 'proposal' : 'inbox', at: at(row.ago), source: row.source,
          ...(row.proposal ? { proposal: row.proposal } : { item: { ...row.item, timestamp: at(row.ago) } }),
        })),
        counts: { inbox: open().length - proposals, proposals, total: open().length },
        types: [...new Set(rows.map((row) => row.source))].map((name) => ({ key: name, label: name, count: rows.filter((row) => row.source === name).length })),
        next_cursor: end < listed.length ? String(end) : null,
        unavailable: [],
        truncated: [],
      },
    });
  });
  await page.route((url) => /^\/api\/v1\/me\/agent-proposals\/\d+\/decline(\/undo)?$/.test(url.pathname), (route) => {
    const path = new URL(route.request().url()).pathname;
    const row = all.find((entry) => entry.proposal?.id === Number(path.split('/')[5]));
    if (!row) return route.fulfill({ status: 404, json: { error: 'Not found' } });
    if (path.endsWith('/undo')) gone.delete(key(row));
    else gone.add(key(row));
    return route.fulfill({ json: { data: { ...row.proposal, status: path.endsWith('/undo') ? 'waiting' : 'declined' } } });
  });
  await page.route((url) => url.pathname === '/api/v1/me/notifications', (route) => {
    const tab = new URL(route.request().url()).searchParams.get('tab');
    const notice = (id: number, ago: number, subject: string, body: string) => ({ id, type: 'sample', subject, body, data: { url: '/dashboard' }, read: false, created_at: at(ago) });
    const mentions = [
      notice(1, 30, L('Awss Haddad mentioned you', 'ذكرك أوس حداد'), L('Can you look at the price for Northwind?', 'هل يمكنك مراجعة سعر Northwind؟')),
      notice(2, 400, L('Ahmad Khalil mentioned you', 'ذكرك أحمد خليل'), L('The oven quote is here.', 'وصل عرض سعر الفرن.')),
    ];
    const updates = [notice(3, 50, L('Your request was approved', 'تمت الموافقة على طلبك'), L('Purchase of cake boxes', 'شراء علب كعك'))];
    const data = tab === 'mentions' ? mentions : tab === 'updates' ? updates : [...mentions, ...updates];
    return route.fulfill({ json: { data, pagination: { page: 1, perPage: 25, total: data.length, totalPages: 1 }, unread: { mentions: 2, updates: 1 }, unread_count: 3 } });
  });
}
