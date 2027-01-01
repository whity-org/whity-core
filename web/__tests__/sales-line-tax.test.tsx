/**
 * The tax of a quote's or an order's line (#3460): picking an item fills its
 * own rate in, an emptied tax is left to the server (which uses the item's),
 * and 0 is a real answer: a saved 0 is drawn as 0 and sent as 0, so opening an
 * old quote never adds tax to it.
 */
import { act, fireEvent, render, screen } from '@testing-library/react';

jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: () => true, hasPermission: () => true, loading: false }),
}));
const GET = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { GET: (...a: unknown[]) => GET(...a) } }));

import { OrderForm } from '@/components/sales/order-form';
import { QuoteForm } from '@/components/sales/quote-form';
import type { SalesOrder, SalesQuote } from '@/lib/sales/api';

const ok = (data: unknown) => ({ data, error: undefined, response: new Response(null, { status: 200 }) });
const cake = (sale_tax_bp: number | null): { sale_tax_over?: boolean; [key: string]: unknown } => ({
  id: 3,
  name: 'Birthday cake',
  names: { en: 'Birthday cake' },
  sale_tax_bp,
  variants: [{ id: 31, sku: 'CAKE-B', options: {}, sale_price_minor: 10000, archived: false }],
});
const saved = {
  id: 7,
  contact_id: 41,
  currency: 'USD',
  prices_include_tax: false,
  valid_until: '2027-01-31',
  order_date: '2027-01-01',
  notes: '',
  terms: '',
  customer_ref: '',
  lines: [
    { id: 1, variant_id: 31, sku: 'CAKE-B', unit: 'pc', description: 'Birthday cake', quantity: '1', price_minor: 10000, discount_bp: 0, tax_bp: 0, item_tax_bp: 1600, line_total_minor: 10000 },
    { id: 2, variant_id: null, sku: null, unit: null, description: 'Decorating', quantity: '1', price_minor: 2000, discount_bp: 0, tax_bp: 0, item_tax_bp: null, line_total_minor: 2000 },
  ],
};

let item = cake(1600);
beforeEach(() => {
  item = cake(1600);
  GET.mockReset();
  GET.mockImplementation(async (path: string) =>
    ok(path === '/api/v1/inventory/items' ? { data: [item], pagination: {} } : { data: [], pagination: {} })
  );
});

const taxes = () => screen.getAllByLabelText<HTMLInputElement>('Tax %');

async function quoteForm(quote?: unknown) {
  const onSave = jest.fn().mockResolvedValue(undefined);
  await act(async () => {
    render(<QuoteForm quote={quote as SalesQuote | undefined} currency="USD" customerId={41} saveLabel="Save" onSave={onSave} onCancel={jest.fn()} />);
  });
  return onSave;
}

async function pickTheCake() {
  fireEvent.change(screen.getByLabelText('Add an item'), { target: { value: 'cake' } });
  fireEvent.click(await screen.findByRole('button', { name: /CAKE-B/ }));
}

async function linesSent(onSave: jest.Mock, form = 'quote-form') {
  await act(async () => {
    fireEvent.submit(screen.getByTestId(form));
  });
  return onSave.mock.calls.at(-1)?.[0].lines;
}

it('fills the item’s own tax in when it is picked, and sends what is seen', async () => {
  const onSave = await quoteForm();
  await pickTheCake();
  expect(taxes()[0]).toHaveValue('16');
  expect((await linesSent(onSave))[0]).toMatchObject({ variant_id: 31, price_minor: 10000, tax_bp: 1600 });
});

it('leaves an emptied tax to the server and shows the rate it will use; a typed 0 is sent', async () => {
  const onSave = await quoteForm();
  await pickTheCake();
  fireEvent.change(taxes()[0], { target: { value: '' } });
  expect(taxes()[0]).toHaveAttribute('placeholder', '16');
  expect((await linesSent(onSave))[0]).not.toHaveProperty('tax_bp');

  fireEvent.change(taxes()[0], { target: { value: '0' } });
  expect((await linesSent(onSave))[0]).toHaveProperty('tax_bp', 0);
});

it('asks for a tax when the item’s own was archived, and takes the one typed', async () => {
  item = { ...cake(null), sale_tax_over: true };
  const onSave = await quoteForm();
  await pickTheCake();
  expect(screen.getByTestId('quote-line-tax-over')).toHaveTextContent('Line 1: the tax of Birthday cake');
  expect(taxes()[0]).not.toHaveAttribute('placeholder', '0');
  await linesSent(onSave);
  expect(onSave).not.toHaveBeenCalled();

  fireEvent.change(taxes()[0], { target: { value: '0' } });
  expect(screen.queryByTestId('quote-line-tax-over')).toBeNull();
  expect((await linesSent(onSave))[0]).toHaveProperty('tax_bp', 0);
});

it('guesses nothing for an item with no rate', async () => {
  item = cake(null);
  const onSave = await quoteForm();
  await pickTheCake();
  expect(taxes()[0]).toHaveValue('');
  expect(taxes()[0]).toHaveAttribute('placeholder', '0');
  expect((await linesSent(onSave))[0]).not.toHaveProperty('tax_bp');
});

it('draws a saved 0 as 0 and sends it back, so an old quote stays without tax', async () => {
  const onSave = await quoteForm(saved);
  expect(taxes().map((t) => t.value)).toEqual(['0', '0']);
  expect(await linesSent(onSave)).toEqual([
    { variant_id: 31, unit: 'pc', description: 'Birthday cake', quantity: '1', price_minor: 10000, discount_bp: 0, tax_bp: 0 },
    { description: 'Decorating', quantity: '1', price_minor: 2000, discount_bp: 0, tax_bp: 0 },
  ]);

  // Emptied on purpose: the item's own tax for the item, none for the free line.
  taxes().forEach((t) => fireEvent.change(t, { target: { value: '' } }));
  expect(taxes()[0]).toHaveAttribute('placeholder', '16');
  expect(taxes()[1]).not.toHaveAttribute('placeholder');
  const sent = await linesSent(onSave);
  expect(sent[0]).not.toHaveProperty('tax_bp');
  expect(sent[1]).toHaveProperty('tax_bp', 0);
});

it('treats a sales order’s lines the same way', async () => {
  const onSave = jest.fn().mockResolvedValue(undefined);
  await act(async () => {
    render(<OrderForm order={saved as unknown as SalesOrder} currency="USD" saveLabel="Save" onSave={onSave} onCancel={jest.fn()} />);
  });
  expect(taxes()[0]).toHaveValue('0');
  await pickTheCake();
  expect(taxes()[2]).toHaveValue('16');
  expect((await linesSent(onSave, 'order-form')).map((l: { tax_bp?: number }) => l.tax_bp)).toEqual([0, 0, 1600]);
});
