/**
 * WHIT-2316: a plugin page's badge, number tile and table carry the kit's own
 * slots and status colours. A skin draws its choices on those names, so a part
 * drawn by hand would look like Whity inside another brand.
 */
import { render, screen } from '@testing-library/react';
import { BlockRenderer } from '@/components/plugin/blocks/block-renderer';
import type { Block } from '@/lib/plugin-features';

jest.mock('@/lib/api/client', () => ({ apiFetch: jest.fn() }));
jest.mock('@/components/lazy-heavy', () => ({ Chart: () => null, DocumentViewer: () => null, MathText: () => null }));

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
