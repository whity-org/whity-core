/**
 * The sales tax of an item (WHIT-2334): the form offers the workspace's own
 * rates, No tax and Not set, sends the tax only when it was changed, and keeps
 * a stored tax no rate has any more. The item's page says it beside the price.
 */
import fs from 'node:fs';
import path from 'node:path';
import { Suspense } from 'react';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

let language: 'en' | 'ar' = 'en';
const arabic: Record<string, string> = JSON.parse(fs.readFileSync(path.resolve(__dirname, '../../database/i18n/ar/admin.json'), 'utf8')).keys;
jest.mock('@whity/features/i18n', () => {
  const actual = jest.requireActual('@whity/features/i18n');
  const t = (key: string, english: string, values?: Record<string, string | number>) => actual.interpolate(language === 'ar' ? (arabic[key] ?? english) : english, values, language);
  return { ...actual, useLanguageCode: () => language, useTranslation: () => t };
});
jest.mock('next/navigation', () => ({ useRouter: () => ({ push: jest.fn() }), useSearchParams: () => new URLSearchParams() }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/lib/branding-context', () => ({ useWorkspaceCurrency: () => 'USD' }));
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => p.startsWith('inventory:'), hasPermission: (p: string) => p.startsWith('inventory:'), loading: false }),
}));
const GET = jest.fn();
const PATCH = jest.fn();
const POST = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: { GET: (...a: unknown[]) => GET(...a), PATCH: (...a: unknown[]) => PATCH(...a), POST: (...a: unknown[]) => POST(...a) },
}));

import InventoryItemPage from '@/app/(protected)/inventory/items/[id]/page';
import { ItemFormDialog } from '@/components/inventory/item-form-dialog';
import type { InventoryItem, InventoryTaxRate, InventoryUnit } from '@/lib/inventory/api';

const ok = (data: unknown) => ({ data: { data }, error: undefined, response: new Response(null, { status: 200 }) });
const unit = { id: 1, code: 'pc', name: 'Piece', names: { en: 'Piece', ar: 'قطعة' }, decimals: 0 } as unknown as InventoryUnit;
const cake = (tax_category: string) =>
  ({
    id: 7, name: 'Birthday cake', names: { en: 'Birthday cake' }, description: '', kind: 'service', category_id: null, base_unit: unit, tracking: 'none', expires: false,
    sale_price_minor: 1000, purchase_price_minor: null, currency: 'USD', tax_category, units: [], on_hand: '0', archived: false, created_at: '', updated_at: '',
    variants: [{ id: 70, item_id: 7, sku: 'CAKE', options: {}, barcodes: [], sale_price_minor: null, purchase_price_minor: null, on_hand: '0', archived: false }],
  }) as unknown as InventoryItem;
const RATES: InventoryTaxRate[] = [
  { category: 'standard', name: 'Sales tax 16%', names: { en: 'Sales tax 16%', ar: 'ضريبة المبيعات 16%' }, rate_bp: 1600, code: 'JO-GST-16', state: 'current' },
  { category: 'reduced_8', name: 'Reduced', names: { en: 'Reduced', ar: 'مخفّضة' }, rate_bp: 800, code: 'RED-8', state: 'current' },
  { category: 'exempt', name: 'Exempt', names: { en: 'Exempt', ar: 'معفى' }, rate_bp: 0, code: 'JO-EXEMPT', state: 'current' },
  { category: 'zero', name: 'Zero-rated', names: { en: 'Zero-rated', ar: 'خاضع بنسبة صفر' }, rate_bp: 0, code: 'JO-GST-0', state: 'current' },
];

let rates: InventoryTaxRate[] | Error = RATES;
let stored = cake('');
beforeEach(() => {
  language = 'en';
  rates = RATES;
  stored = cake('');
  for (const call of [GET, PATCH, POST]) call.mockReset();
  GET.mockImplementation(async (url: string) => {
    if (url === '/api/v1/inventory/tax-rates') {
      if (rates instanceof Error) throw rates;
      return ok(rates);
    }
    return ok(url === '/api/v1/inventory/items/{id}' ? stored : []);
  });
  for (const write of [PATCH, POST]) write.mockResolvedValue(ok(cake('')));
});

async function form(tax: string | null) {
  await act(async () => {
    render(<ItemFormDialog open onOpenChange={jest.fn()} item={tax === null ? null : cake(tax)} units={[unit]} places={[]} onSaved={jest.fn()} />);
  });
  return screen.getByRole('combobox', { name: language === 'ar' ? 'الضريبة' : 'Tax' });
}
const open = async (field: HTMLElement) => {
  await userEvent.click(field);
  return screen.getAllByRole('option').map((o) => o.textContent);
};
const choose = async (field: HTMLElement, name: string) => {
  await userEvent.click(field);
  await userEvent.click(screen.getByRole('option', { name }));
};
const save = () => userEvent.click(screen.getByTestId('item-form-save'));

it('offers the workspace’s rates, No tax and Not set, and sends what was chosen', async () => {
  const field = await form('');
  expect(field).toHaveTextContent('Not set');
  expect(screen.getByText('Changing it never touches quotes, orders or invoices already saved.')).toBeInTheDocument();
  expect(screen.getByTestId('item-tax-about')).toHaveTextContent('Quotes and orders get no tax, but an invoice you write directly uses the standard rate, 16%.');
  expect(await open(field)).toEqual(['Not set', 'Sales tax 16%', 'Reduced · 8%', 'Exempt · 0%', 'No tax']);
  await userEvent.click(screen.getByRole('option', { name: 'Reduced · 8%' }));
  expect(screen.queryByTestId('item-tax-about')).toBeNull();
  await save();
  expect(PATCH.mock.calls[0][1].body).toMatchObject({ tax_category: 'reduced_8' });
});

it.each([
  ['standard', 'No tax', 'zero'],
  ['standard', 'Exempt · 0%', 'exempt'],
  ['standard', 'Not set', ''],
  ['', 'No tax', 'zero'],
])('from "%s", %s is sent as "%s"', async (from, name, sent) => {
  await choose(await form(from), name);
  await save();
  expect(PATCH.mock.calls[0][1].body).toHaveProperty('tax_category', sent);
});

it('adds an item with its tax, and with none sent when nobody chose', async () => {
  const field = await form(null);
  await userEvent.type(screen.getAllByRole('textbox')[0], 'Tart');
  await save();
  expect(POST.mock.calls[0][1].body).not.toHaveProperty('tax_category');
  await choose(field, 'Sales tax 16%');
  await save();
  expect(POST.mock.calls[1][1].body).toHaveProperty('tax_category', 'standard');
});

it('shows a tax no rate has any more, keeps it when something else is saved, and can go back to it', async () => {
  const field = await form('luxury');
  expect(field).toHaveTextContent('luxury (not one of your rates)');
  expect(screen.getByTestId('item-tax-about')).toHaveTextContent('an invoice you write directly asks you to choose one');
  await save();
  expect(PATCH.mock.calls[0][1].body).not.toHaveProperty('tax_category');
  await choose(field, 'No tax');
  await choose(field, 'luxury (not one of your rates)');
  await save();
  expect(PATCH.mock.calls[1][1].body).not.toHaveProperty('tax_category');
});

it('explains itself without tax rates, and when they can’t be loaded', async () => {
  rates = [];
  const field = await form('');
  expect(screen.getByTestId('item-tax-about')).toHaveTextContent('There are no sales tax rates here yet.');
  expect(await open(field)).toEqual(['Not set', 'No tax']);
});

it('keeps the tax when the rates can’t be loaded', async () => {
  rates = new Error('offline');
  expect(await form('reduced_8')).toHaveTextContent('reduced_8');
  expect(screen.getByTestId('item-tax-about')).toHaveTextContent('could not be loaded');
  await save();
  expect(PATCH.mock.calls[0][1].body).not.toHaveProperty('tax_category');
});

it('reads in Arabic', async () => {
  language = 'ar';
  const field = await form('');
  expect(screen.getByTestId('item-tax-about')).toHaveTextContent('الفاتورة التي تكتبها مباشرة تُحسب بالنسبة الأساسية، 16%');
  expect(await open(field)).toEqual(['غير محددة', 'ضريبة المبيعات 16%', 'مخفّضة · 8%', 'معفى · 0%', 'بدون ضريبة']);
});

it.each([
  ['', 'Not set'],
  ['zero', 'No tax'],
  ['exempt', 'Exempt · 0%'],
  ['reduced_8', 'Reduced · 8%'],
  ['luxury', 'luxury (not one of your rates)'],
])('the page of an item with "%s" says %s', async (category, text) => {
  stored = cake(category);
  const params = Promise.resolve({ id: '7' });
  await act(async () => {
    render(
      <Suspense>
        <InventoryItemPage params={params} />
      </Suspense>
    );
  });
  await waitFor(() => expect(within(screen.getByTestId('item-tax-shown')).getByText('Tax')).toBeInTheDocument());
  expect(screen.getByTestId('item-tax-shown')).toHaveTextContent(`Tax${text}`);
});

/** As a rate added in Money settings comes: no category was given, so it has its own. */
const added = (code: string, name: string, state: InventoryTaxRate['state'] = 'current'): InventoryTaxRate => ({ category: `code:${code.toLowerCase()}`, code, name, names: { en: name }, rate_bp: 500, state });

it('tells apart two rates with one name and one percent, and sends the one chosen', async () => {
  rates = [...RATES, added('SWEET-1', 'Sweet'), added('SWEET-2', 'Sweet'), added('BREAD', 'Bread')];
  const field = await form('');
  expect(await open(field)).toEqual(expect.arrayContaining(['Sweet · 5% · SWEET-1', 'Sweet · 5% · SWEET-2', 'Bread · 5%']));
  await userEvent.click(screen.getByRole('option', { name: 'Sweet · 5% · SWEET-2' }));
  await save();
  expect(PATCH.mock.calls[0][1].body).toHaveProperty('tax_category', 'code:sweet-2');
});

it.each([
  ['archived', 'Bread · 5% (archived)', 'en'],
  ['ended', 'Bread · 5% (ended)', 'en'],
  ['later', 'Bread · 5% (not started yet)', 'en'],
  ['archived', 'Bread · 5% (مؤرشفة)', 'ar'],
] as const)('keeps showing a rate that is %s, marked, and offers it to no other item', async (state, text, spoken) => {
  language = spoken;
  rates = [...RATES, added('BREAD', 'Bread', state)];
  const field = await form('code:bread');
  expect(field).toHaveTextContent(text);
  expect(screen.getByTestId('item-tax-about')).toHaveTextContent(spoken === 'ar' ? 'تطلب منك اختيار ضريبة' : 'asks you to choose a tax');
  await save();
  expect(PATCH.mock.calls[0][1].body).not.toHaveProperty('tax_category');
});

it('offers an archived rate to nobody who doesn’t have it', async () => {
  rates = [...RATES, added('BREAD', 'Bread', 'archived')];
  expect((await open(await form(''))).join()).not.toContain('Bread');
});
