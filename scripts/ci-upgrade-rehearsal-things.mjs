// Three things a workspace keeps, for scripts/ci-upgrade-rehearsal.sh: a form
// that was answered, the file attached to it, and an issued invoice.
//
//   node ci-upgrade-rehearsal-things.mjs make    on the old version: makes them
//   node ci-upgrade-rehearsal-things.mjs check   signs in, reads them back, and
//                                                fails on any difference
import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { join } from 'node:path';

const [what, when = ''] = process.argv.slice(2);
const { PASSWORD, PLAYWRIGHT, OUT } = process.env;
const { request } = createRequire(join(PLAYWRIGHT, 'package.json'))('playwright');
const kept = join(OUT, 'things.json');

const api = await request.newContext({ baseURL: 'http://localhost:3100', extraHTTPHeaders: { 'X-Requested-With': 'XMLHttpRequest' } });
async function send(method, path, options = {}) {
  const answer = await api[method](`/api/v1${path}`, options);
  if (!answer.ok()) throw new Error(`${method} ${path} answered ${answer.status()}: ${(await answer.text()).slice(0, 300)}`);
  return answer;
}
const post = async (path, data) => (await (await send('post', path, { data })).json()).data;
await post('/login', { email: 'admin@example.com', password: PASSWORD });

async function read({ form, answer, invoice }) {
  const shown = (await (await send('get', `/form-submissions/${answer}`)).json()).data;
  const bytes = await (await send('get', `/form-submissions/${answer}/files/${shown.files[0].id}`)).body();
  const bill = (await (await send('get', `/accounting/invoices/${invoice}`)).json()).data;
  return {
    form: (await (await send('get', `/forms/${form}`)).json()).data.name,
    answers: shown.data,
    file: { name: shown.files[0].filename ?? shown.files[0].name, sha256: createHash('sha256').update(bytes).digest('hex') },
    invoice: { number: bill.number, status: bill.status, total: bill.total_minor, due: bill.due_minor, customer: bill.contact_name },
  };
}

if (what === 'make') {
  const form = (await post('/forms', { form_key: 'rehearsal_request', name: { en: 'Supplier request', ar: 'طلب مورّد' } })).id;
  await post(`/forms/${form}/fields`, { field_key: 'title', field_type: 'text', required: true, label: { en: 'What do you need?', ar: 'ماذا تحتاج؟' } });
  await post(`/forms/${form}/fields`, { field_key: 'offer', field_type: 'file', required: true, label: { en: 'The offer', ar: 'العرض' } });
  await post(`/forms/${form}/publish`, {});
  const buffer = Buffer.from('%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n');
  const file = (await (await send('post', `/forms/${form}/uploads`, { multipart: { file: { name: 'عرض الطحين.pdf', mimeType: 'application/pdf', buffer } } })).json()).data;
  const answer = (await post(`/forms/${form}/submissions`, { data: { title: 'طحين، 40 كيسًا', offer: file.reference } })).id;

  const customer = (await post('/contacts', { name: 'Northwind مخبز', is_customer: true })).id;
  const draft = await post('/accounting/invoices', { contact_id: customer, lines: [{ description: 'Bread every morning', quantity: '3', unit_price_minor: 12500 }] });
  const invoice = draft.invoice?.id ?? draft.id;
  await post(`/accounting/invoices/${invoice}/issue`, {});

  const ids = { form, answer, invoice };
  const things = await read(ids);
  if (things.file.sha256 !== createHash('sha256').update(buffer).digest('hex')) throw new Error('The file did not come back as it was sent.');
  writeFileSync(kept, JSON.stringify({ ids, things }, null, 2));
  console.log('Made: a form with an answer and a file, and an issued invoice.', JSON.stringify(things));
} else {
  const { ids, things } = JSON.parse(readFileSync(kept, 'utf8'));
  const now = await read(ids);
  if (JSON.stringify(now) !== JSON.stringify(things)) {
    console.error(`::error::${when}: not what was made. Before: ${JSON.stringify(things)} Now: ${JSON.stringify(now)}`);
    process.exit(1);
  }
  console.log(`${when}: signed in; the form, its answer, the file and the invoice are as they were.`);
}
