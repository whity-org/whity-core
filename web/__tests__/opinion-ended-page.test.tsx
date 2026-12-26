/** WHIT-1871: the button in a reviewer's email, after nobody waits for their opinion any more. */
import React, { Suspense } from 'react';
import { act, render, screen } from '@testing-library/react';

let mockSearch = '';
let mockDir = 'ltr';
jest.mock('next/navigation', () => ({ usePathname: () => '/admin/routes/form_submission/14', useSearchParams: () => new URLSearchParams(mockSearch), useRouter: () => ({ push: jest.fn(), replace: jest.fn() }) }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 30 } }) }));
jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: mockDir }) }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/components/chat/discuss-in-chat', () => ({ DiscussInChat: () => null, recordLink: () => '' }));
const mockFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: jest.requireActual('./helpers/client-via-mock').clientVia(() => mockFetch).api,
  apiFetch: (...args: unknown[]) => mockFetch(...args),
}));

import RouteSubjectPage from '@/app/(protected)/admin/routes/[type]/[id]/page';

const answer = (body: unknown, status: number) => mockFetch.mockResolvedValue(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
const open = async () => {
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <RouteSubjectPage params={Promise.resolve({ type: 'form_submission', id: '14' })} />
      </Suspense>
    );
  });
};

describe('a request for an opinion that ended', () => {
  beforeEach(() => {
    mockSearch = '';
  });

  it.each([
    ['cancelled', 'This request was taken back', /no longer needed/],
    ['moved_on', 'Your opinion is no longer needed', /went on without it/],
  ])('%s: the page says so', async (how, title, line) => {
    answer({ error: 'Your opinion is no longer needed.', opinion_ended: how }, 410);
    await open();
    expect(await screen.findByRole('heading', { name: title })).toBeInTheDocument();
    expect(screen.getByText(line)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Back to the list' })).toHaveAttribute('href', '/admin/reviews');
    expect(screen.queryByRole('link', { name: 'Show everything' })).toBeNull();
  });

  it('keeps everything one step away for somebody who may read it', async () => {
    answer({ data: { subject: { type: 'form_submission', id: 14, title: 'Research request', document_id: null, version: 1, can_send_back: false, form: null }, routes: [], people: {}, my_opinions: [], opinion_ended: 'cancelled' } }, 200);
    await open();
    expect(await screen.findByRole('heading', { name: 'This request was taken back' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Show everything' })).toHaveAttribute('href', '/admin/routes/form_submission/14?whole=1');
  });

  it('still says when it was never theirs', async () => {
    answer({ error: 'Not found' }, 404);
    await open();
    expect(await screen.findByText('This could not be found')).toBeInTheDocument();
  });
});

describe('the name at the top of a request', () => {
  const names = { en: 'Research application', ar: 'طلب بحث' };
  const view = (more: object) => ({ data: { subject: { type: 'form_submission', id: 14, title: 'Research application', document_id: null, version: 1, can_send_back: false, form: null, ...more }, routes: [], people: {}, my_opinions: [] } });
  afterEach(() => {
    mockDir = 'ltr';
  });

  it.each([
    ['rtl', { names }, 'طلب بحث'],
    ['ltr', { names }, 'Research application'],
    ['rtl', {}, 'Research application'],
  ])('%s: is the form’s name in the reader’s language', async (dir, more, name) => {
    mockSearch = '';
    mockDir = dir;
    answer(view(more), 200);
    await open();
    expect(await screen.findByRole('heading', { name })).toBeInTheDocument();
  });
});

describe('what is approved (WHIT-2039)', () => {
  const view = (subject: object, routes: object[] = []) => ({
    data: { subject: { type: 'inventory.purchase_order', id: 14, title: 'Purchase order PO-0001', document_id: null, version: 2, can_send_back: false, ...subject }, routes, people: {}, my_opinions: [] },
  });
  beforeEach(() => {
    mockSearch = '';
    mockDir = 'ltr';
  });

  it('shows the recorded values and lines', async () => {
    answer(
      view({
        content: {
          rows: [
            { label: 'Supplier', value: 'Jordan Flour Mills', kind: 'text' },
            { label: 'Total', value: '$84.00', kind: 'money' },
          ],
          table: {
            columns: [
              { label: 'Item', kind: 'text' },
              { label: 'Discount', kind: 'number' },
              { label: 'Amount', kind: 'money' },
            ],
            rows: [['Flour', null, '$80.00']],
          },
          unshown: [],
          value_withheld: false,
        },
      }),
      200
    );
    await open();
    expect(await screen.findByText('Jordan Flour Mills')).toBeInTheDocument();
    expect(screen.getByText('$84.00')).toBeInTheDocument();
    expect(screen.getByText('Version 2')).toBeInTheDocument();
    expect(screen.getByRole('columnheader', { name: 'Amount' })).toBeInTheDocument();
    expect(screen.getAllByRole('cell').map((cell) => cell.textContent)).toEqual(['Flour', '—', '$80.00']);
  });

  it('says what it leaves out: a value the reader has no right to, and one it can’t write', async () => {
    answer(view({ content: { rows: [], table: null, unshown: ['Total', 'Price'], value_withheld: true } }), 200);
    await open();
    expect(await screen.findByText('You don’t have the right to see the value.')).toBeInTheDocument();
    expect(screen.getByText(/can’t be shown here: Total, Price\./)).toBeInTheDocument();
  });

  it.each([
    ['shows what changed', [{ key: 'total', label: 'Total', kind: 'money', before: '$84.00', after: '$100.00' }], ['$84.00', '$100.00']],
    ['says so when what changed can’t be shown', [], ['What changed can’t be shown here. Read all of it again.']],
  ])('%s since the version last seen', async (_what, changes, texts) => {
    const route = { id: 5, title: 'Purchase order PO-0001', steps: [], edges: [], trail: [], recipients: [], values: [], finalisation: null, changes: { seen_version: 1, current_version: 2, changes } };
    answer(view({ content: null }, [route]), 200);
    await open();
    expect(await screen.findByRole('heading', { name: 'Changed since version 1' })).toBeInTheDocument();
    for (const text of texts) expect(screen.getByText(text)).toBeInTheDocument();
  });

  it('says so when there is nothing it can show', async () => {
    answer(view({ content: null }), 200);
    await open();
    expect(await screen.findByText(/can’t be shown here/)).toBeInTheDocument();
  });

  it('shows a form’s table answer row by row', async () => {
    const field = {
      id: 1,
      field_key: 'items',
      field_type: 'repeating',
      label: { en: 'Items' },
      help_text: null,
      required: false,
      options: [],
      validation: { columns: [{ key: 'what', type: 'text', label: { en: 'What' } }] },
    };
    answer(view({ type: 'form_submission', form: { fields: [field], files: [], data: { items: [{ what: 'Oven' }, { what: 'Mixer' }] } } }), 200);
    await open();
    expect(await screen.findByText('What: Oven')).toBeInTheDocument();
    expect(screen.getByText('What: Mixer')).toBeInTheDocument();
    expect(screen.queryByText(/can’t be shown here/)).toBeNull();
  });
});
