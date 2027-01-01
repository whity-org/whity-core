/**
 * Archiving a sales tax rate (WHIT-2334): it says how many items use it, and the
 * person chooses what becomes of them. Nothing is moved that nobody chose.
 */
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const mockGet = jest.fn();
const mockPost = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { GET: (...a: unknown[]) => mockGet(...a), POST: (...a: unknown[]) => mockPost(...a) } }));

import { ArchiveTaxCode } from '@/components/money/archive-tax-code';
import type { TaxCode } from '@/lib/accounting/api';

const ok = (data: unknown) => ({ data: { data }, error: undefined, response: new Response(null, { status: 200 }) });
const code = (id: number, name: string, rate_bp: number, more: Partial<TaxCode> = {}) =>
  ({ id, code: `T-${id}`, name, names: { en: name }, rate_bp, direction: 'output', category: `code:t-${id}`, archived: false, ...more }) as unknown as TaxCode;
const OLD = code(1, 'Reduced', 800);
const CODES = [OLD, code(2, 'Reduced new', 1000), code(3, 'Gone', 500, { archived: true }), code(4, 'Buying', 1000, { direction: 'input' })];

const onDone = jest.fn();
async function dialog(use: object) {
  mockGet.mockResolvedValue(ok({ items: 3, next: null, may_move: true, ...use }));
  mockPost.mockResolvedValue(ok({ ...OLD, archived: true, items_moved: 3 }));
  await act(async () => {
    render(<ArchiveTaxCode code={OLD} codes={CODES} onOpenChange={jest.fn()} onDone={onDone} />);
  });
  await screen.findByTestId('tax-archive-count');
}
const button = () => screen.getByTestId('tax-archive-save');
const sent = () => mockPost.mock.calls[0][1].body;

beforeEach(() => [mockGet, mockPost, onDone].forEach((m) => m.mockReset()));

it('chooses nothing by itself, and moves the items only to the rate picked', async () => {
  await dialog({});
  expect(screen.getByTestId('tax-archive-count')).toHaveTextContent('Items that use this rate: 3');
  expect(screen.getAllByRole('radio').map((r) => r.getAttribute('aria-checked'))).toEqual(['false', 'false']);
  expect(button()).toBeDisabled();

  await userEvent.click(screen.getByRole('radio', { name: /Move them/ }));
  expect(button()).toBeDisabled();
  await userEvent.click(screen.getByRole('combobox', { name: 'Their new rate' }));
  expect(screen.getAllByRole('option').map((o) => o.textContent)).toEqual(['Reduced new (10%)']);
  await userEvent.click(screen.getByRole('option', { name: 'Reduced new (10%)' }));
  await userEvent.click(button());
  expect(sent()).toEqual({ move_items_to: 2 });
  await waitFor(() => expect(onDone).toHaveBeenCalledWith(3));
});

it('leaves them when that is chosen, also after looking at a rate', async () => {
  await dialog({});
  await userEvent.click(screen.getByRole('radio', { name: /Move them/ }));
  await userEvent.click(screen.getByRole('combobox', { name: 'Their new rate' }));
  await userEvent.click(screen.getByRole('option', { name: 'Reduced new (10%)' }));
  await userEvent.click(screen.getByRole('radio', { name: /Leave them/ }));
  await userEvent.click(button());
  expect(sent()).toEqual({});
});

it('says who can move them to somebody who can’t', async () => {
  await dialog({ may_move: false });
  expect(screen.queryByRole('radio')).toBeNull();
  expect(screen.getByTestId('tax-archive-who')).toHaveTextContent('Only people who may change items and their prices');
  await userEvent.click(button());
  expect(sent()).toEqual({});
});

it('asks nothing more when no item uses it', async () => {
  await dialog({ items: 0 });
  expect(screen.getByTestId('tax-archive-count')).toHaveTextContent('No items use this rate.');
  expect(screen.queryByRole('radio')).toBeNull();
  expect(button()).toBeEnabled();
});

it('says which rate they get by themselves when another has the same category', async () => {
  await dialog({ next: CODES[1] });
  expect(screen.getByText('They then use Reduced new (10%).')).toBeInTheDocument();
});
