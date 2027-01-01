/**
 * WHIT-2316: a plugin page's badge, number tile and table carry the kit's own
 * slots and status colours. A skin draws its choices on those names, so a part
 * drawn by hand would look like Whity inside another brand.
 */
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { apiFetch } from '@/lib/api/client';
import { BlockRenderer } from '@/components/plugin/blocks/block-renderer';
import type { Block } from '@/lib/plugin-features';

jest.mock('@/lib/api/client', () => ({ apiFetch: jest.fn() }));
jest.mock('@/components/lazy-heavy', () => ({ Chart: () => null, DocumentViewer: () => null, MathText: () => null }));

const push = jest.fn();
jest.mock('next/navigation', () => ({ ...jest.requireActual('next/navigation'), useRouter: () => ({ push }) }));

const slot = (el: Element | null, name: string) => el?.closest(`[data-slot="${name}"]`) ?? null;

it.each([
  ['neutral', 'outline'],
  ['info', 'info'],
  ['success', 'success'],
  ['warning', 'warning'],
  ['danger', 'destructive'],
])('a %s badge is the kit’s own %s badge', (variant, expected) => {
  render(<BlockRenderer blocks={[{ type: 'badge', variant, label: 'State' } as Block]} />);
  const badge = slot(screen.getByText('State'), 'badge');
  expect(badge).toHaveAttribute('data-variant', expected);
  // The bare status colours are for fills: as words on a tint they fall under 4.5:1.
  expect(badge?.className).not.toMatch(/\btext-(info|success|warning|destructive)(\s|$)/);
});

it('a number tile has the slots a skin draws on', () => {
  render(<BlockRenderer blocks={[{ type: 'stat', label: 'Due today', value: '1,250', hint: '2 at risk' } as Block]} />);
  const tile = slot(screen.getByText('1,250'), 'kpi');
  expect(tile).not.toBeNull();
  expect(slot(screen.getByText('1,250'), 'kpi-value')).toHaveAttribute('data-long');
  expect(slot(screen.getByText('Due today'), 'kpi-label')).not.toBeNull();
  expect(slot(screen.getByText('2 at risk'), 'kpi-note')).not.toBeNull();
});

it('a table has the slots a skin draws on', () => {
  render(<BlockRenderer blocks={[{ type: 'table', columns: [{ key: 'n', label: 'Order' }], rows: [{ n: 'A-1' }] } as Block]} />);
  expect(slot(screen.getByText('A-1'), 'table-cell')).not.toBeNull();
  expect(slot(screen.getByText('A-1'), 'table-row')).not.toBeNull();
  expect(slot(screen.getByText('A-1'), 'data-table')).toHaveAttribute('data-stack');
  expect(screen.getByRole('columnheader', { name: 'Order' })).toHaveAttribute('data-slot', 'table-head');
});

it('a featured card or number tile is marked for the skin, and only when the page says so', () => {
  const card = (title: string, featured?: boolean) => ({ type: 'card', title, featured, children: [] });
  const stat = (label: string, featured?: boolean) => ({ type: 'stat', label, value: '3', featured });
  render(<BlockRenderer blocks={[card('Design ready', true), card('Notes'), stat('Due today', true), stat('This year')] as Block[]} />);
  expect(slot(screen.getByText('Design ready'), 'card')).toHaveAttribute('data-featured');
  expect(slot(screen.getByText('Notes'), 'card')).not.toHaveAttribute('data-featured');
  expect(slot(screen.getByText('Due today'), 'kpi')).toHaveAttribute('data-featured');
  expect(slot(screen.getByText('This year'), 'kpi')).not.toHaveAttribute('data-featured');
});

it('a list with a code, a status or buttons shows each item as a row, and finds it by any of its words', async () => {
  const rows = [
    { id: 1, ref: 'N-1041', who: 'Omar Nasser', state: 'Late', tone: 'danger', next: 'Call today', empty: '' },
    { id: 2, ref: 'N-1042', who: 'Lina Saleh', state: 'Ready', tone: 'made-up', next: 'Send it', empty: '' },
  ];
  (apiFetch as jest.Mock).mockResolvedValue({ ok: true, status: 200, json: async () => ({ data: rows }) });
  const list = {
    type: 'dataList', source: '/api/v1/x/rows', itemField: 'who', codeField: 'ref', statusField: 'state', toneField: 'tone',
    detailFields: ['next', 'empty'], rowActions: [{ label: 'Open', href: '/admin/x/orders/{id}' }], filterable: true,
  };
  render(<BlockRenderer blocks={[list as Block]} />);

  const row = (await screen.findByText('Omar Nasser')).closest('[data-slot="list-row"]');
  expect(row).toHaveTextContent('N-1041');
  expect(row).toHaveTextContent('Call today');
  expect(slot(screen.getByText('Late'), 'badge')).toHaveAttribute('data-variant', 'destructive');
  expect(slot(screen.getByText('Ready'), 'badge')).toHaveAttribute('data-variant', 'outline');
  expect(screen.getAllByRole('link', { name: 'Open' })[0]).toHaveAttribute('href', '/admin/x/orders/1');

  fireEvent.change(screen.getByLabelText('Filter items'), { target: { value: '1042' } });
  expect(screen.queryByText('Omar Nasser')).not.toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'Open' })).toHaveAttribute('href', '/admin/x/orders/2');
});

it('stages keep the payload order, with a number, a word for what is wrong and an arrow between them', async () => {
  const rows = [
    { name: { en: 'Intake', ar: 'الاستلام' }, open: 2, note: 'Check and route' },
    { name: 'Baking', open: 0, state: 'Late', tone: 'danger' },
    { name: 'Dispatch', open: 11, tone: 'danger' },
  ];
  (apiFetch as jest.Mock).mockResolvedValue({ ok: true, status: 200, json: async () => ({ data: rows }) });
  render(<BlockRenderer blocks={[{ type: 'stages', source: '/api/v1/x/stages', labelField: 'name', valueField: 'open', hintField: 'note', statusField: 'state', toneField: 'tone' } as Block]} />);
  const stages = await screen.findAllByRole('listitem');
  expect(stages.map((stage) => stage.textContent)).toEqual(['01Intake2Check and route', '02Baking0Late', '03Dispatch11']);
  // A colour without a word says nothing, and the last stage leads nowhere.
  expect(stages[2].querySelector('[data-slot="badge"]')).toBeNull();
  expect(stages.map((stage) => stage.querySelector('[data-slot="stage-arrow"]') !== null)).toEqual([true, true, false]);
});

it('a card that invites is tinted, unless it is the featured one, and its button may fill it', () => {
  const card = (title: string, more: object) => ({ type: 'card', title, children: [], ...more });
  render(<BlockRenderer blocks={[
    card('New order', { tinted: true, children: [{ type: 'button', label: 'Start', href: '/x', wide: true }, { type: 'button', label: 'Later', href: '/x' }] }),
    card('Ready', { tinted: true, featured: true }), card('Notes', {}),
  ] as Block[]} />);
  expect(slot(screen.getByText('New order'), 'card')).toHaveAttribute('data-tinted');
  expect(slot(screen.getByText('Ready'), 'card')).not.toHaveAttribute('data-tinted');
  expect(slot(screen.getByText('Notes'), 'card')).not.toHaveAttribute('data-tinted');
  expect(screen.getByRole('link', { name: 'Start' })).toHaveClass('w-full');
  expect(screen.getByRole('link', { name: 'Later' })).not.toHaveClass('w-full');
});

it('a search with an address opens that page with the words, and never leaves the app', () => {
  const search = (label: string, href: string) => ({ type: 'search', name: 'q', label, href });
  render(<BlockRenderer blocks={[search('Customer', '/orders?state=open'), search('Elsewhere', '//evil.example')] as Block[]} />);
  const field = screen.getByRole('searchbox', { name: 'Customer' });
  fireEvent.change(field, { target: { value: ' Lina & co ' } });
  fireEvent.keyDown(field, { key: 'Enter' });
  expect(push).toHaveBeenCalledWith('/orders?state=open&q=Lina%20%26%20co');
  push.mockClear();
  const other = screen.getByRole('searchbox', { name: 'Elsewhere' });
  fireEvent.change(other, { target: { value: 'x' } });
  fireEvent.keyDown(other, { key: 'Enter' });
  expect(push).not.toHaveBeenCalled();
});

it('a search without an address filters the lists that name it', async () => {
  jest.mocked(apiFetch).mockResolvedValue({ ok: true, status: 200, json: async () => ({ data: [{ id: 1, who: 'Lina Saleh' }] }) } as Response);
  render(<BlockRenderer blocks={[
    { type: 'search', name: 'q', label: 'Find' },
    { type: 'dataList', source: '/api/orders/all', itemField: 'who', params: [{ param: 'find', from: 'q' }] },
  ] as Block[]} />);
  await screen.findByText('Lina Saleh');
  fireEvent.change(screen.getByRole('searchbox', { name: 'Find' }), { target: { value: 'lina' } });
  await waitFor(() => expect(jest.mocked(apiFetch).mock.calls.map(([to]) => String(to))).toContain('/api/orders/all?find=lina'));
});
