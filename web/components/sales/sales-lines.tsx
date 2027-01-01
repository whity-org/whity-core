'use client';

/**
 * The lines of a quote or a sales order (WHIT-1341, WHIT-1584): an item
 * (found by name in either language or SKU, its price filled in when left
 * empty) or a free line with words of its own. Each line has a quantity, a
 * price in the document's currency, a discount and a tax rate as percents.
 * Picking an item fills its own tax in. Emptied, the server uses the item's
 * tax, which the field shows as its placeholder; a typed 0 is no tax (#3460).
 *
 * Shared by the quote form and the sales order form, so both write lines the
 * same way and send the same `SalesQuoteLineRequest`.
 */

import { useEffect, useState } from 'react';
import { Input } from '@/components/ui/input';
import { useCapabilities } from '@/hooks/useCapabilities';
import { inventoryApi, nameIn, type InventoryItem } from '@/lib/inventory/api';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { MoneyInput } from '@whity/ui/money/money-input';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { percentText, percentToBp, type SalesQuoteLineRequest } from '@/lib/sales/api';

export interface QuoteLineDraft {
  key: string;
  variantId: number | null;
  sku: string | null;
  unit: string | null;
  description: string;
  quantity: string;
  /** In normal units of the document's currency; empty on an item line for the item's own price. */
  price: string;
  discount: string;
  /** A percent; empty on an item line for the item's own tax, which isn't the same as 0. */
  tax: string;
  /** The item's own tax rate in basis points; null when it has none, or on a free line. */
  itemTaxBp: number | null;
  /** The item's tax was archived or isn't valid now, so this line has to name one (WHIT-2334). */
  taxOver?: boolean;
}

/** A saved line, as the quote and the order both send it back. */
export interface SavedLine {
  variant_id?: number | null;
  sku?: string | null;
  unit?: string | null;
  description: string;
  quantity: string;
  price_minor: number;
  discount_bp?: number;
  tax_bp?: number;
  item_tax_bp?: number | null;
}

let keys = 0;
const nextKey = () => `l${++keys}`;

export function blankLine(): QuoteLineDraft {
  return { key: nextKey(), variantId: null, sku: null, unit: null, description: '', quantity: '1', price: '', discount: '', tax: '', itemTaxBp: null };
}

/** Saved lines as drafts, to change. */
export function draftLines(lines: SavedLine[], currency: string): QuoteLineDraft[] {
  return lines.map((l) => ({
    key: nextKey(),
    variantId: l.variant_id ?? null,
    sku: l.sku ?? null,
    unit: l.unit ?? null,
    description: l.description,
    quantity: l.quantity,
    price: toDecimalString(l.price_minor, currency),
    discount: l.discount_bp ? percentText(l.discount_bp) : '',
    // A saved 0 is shown as 0: empty would mean the item's own tax, and saving would add it.
    tax: percentText(l.tax_bp ?? 0),
    itemTaxBp: l.item_tax_bp ?? null,
  }));
}

/** What a line comes to before tax, for the form's own sum; the saved totals are the server's. */
export function lineMinor(line: QuoteLineDraft, currency: string): number | null {
  if (line.price.trim() === '') return null;
  try {
    const price = parseMoney(line.price, currency);
    const quantity = Number(line.quantity);
    const discount = percentToBp(line.discount) ?? 0;
    return Number.isFinite(quantity) ? Math.round(price * quantity * (1 - discount / 10000)) : null;
  } catch {
    return null;
  }
}

type Translate = ReturnType<typeof useTranslation>;

const taxOverText = (t: Translate, n: number, name: string) =>
  t('sales.form.taxOver', 'Line {n}: the tax of {name} can’t be used any more. Type the tax for this line, or 0 for none.', { n, name });

/** The lines as the API takes them, or the sentence that says which line to fix. */
export function lineRequests(lines: QuoteLineDraft[], currency: string, t: Translate): { lines: SalesQuoteLineRequest[] } | { problem: string } {
  const body: SalesQuoteLineRequest[] = [];
  for (const [i, line] of lines.entries()) {
    const n = i + 1;
    const quantity = line.quantity.trim();
    if (!/^\d+(\.\d+)?$/.test(quantity) || Number(quantity) <= 0) {
      return { problem: t('sales.form.badQuantity', 'Line {n}: the quantity is a number more than 0.', { n }) };
    }
    if (line.variantId === null && line.description.trim() === '') {
      return { problem: t('sales.form.noDescription', 'Line {n}: say what it is, or choose an item.', { n }) };
    }
    const discount = percentToBp(line.discount);
    const tax = percentToBp(line.tax);
    if (discount === null || tax === null) {
      return { problem: t('sales.form.badPercent', 'Line {n}: a discount or tax is a percent from 0 to 100.', { n }) };
    }
    if (line.taxOver && line.tax.trim() === '') {
      return { problem: taxOverText(t, n, line.description.trim()) };
    }
    let price: number | undefined;
    if (line.price.trim() !== '') {
      try {
        price = parseMoney(line.price, currency);
      } catch {
        return { problem: t('sales.form.badPrice', 'Line {n}: the price doesn’t look right.', { n }) };
      }
    } else if (line.variantId === null) {
      return { problem: t('sales.form.noPrice', 'Line {n}: give a price.', { n }) };
    }
    body.push({
      ...(line.variantId !== null ? { variant_id: line.variantId } : {}),
      ...(line.unit ? { unit: line.unit } : {}),
      description: line.description.trim(),
      quantity,
      ...(price !== undefined ? { price_minor: price } : {}),
      discount_bp: discount,
      // An item line with no tax typed leaves it to the server, which uses the item's own.
      ...(line.variantId !== null && line.tax.trim() === '' ? {} : { tax_bp: tax }),
    });
  }
  return { lines: body };
}

/** The lines section: find an item, the lines themselves, Add a line and the sum before tax. */
export function SalesLinesEditor({
  title,
  currency,
  lines,
  setLines,
  testIdPrefix = 'quote',
}: {
  title: string;
  currency: string;
  lines: QuoteLineDraft[];
  setLines: React.Dispatch<React.SetStateAction<QuoteLineDraft[]>>;
  /** `quote` keeps the quote form's test ids; the order form passes `order`. */
  testIdPrefix?: string;
}) {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const { has } = useCapabilities();
  const change = (key: string, patch: Partial<QuoteLineDraft>) => setLines((all) => all.map((l) => (l.key === key ? { ...l, ...patch } : l)));
  const remove = (key: string) => setLines((all) => (all.length > 1 ? all.filter((l) => l.key !== key) : [blankLine()]));
  const known = lines.map((l) => lineMinor(l, currency));
  const sum = known.every((v) => v !== null) ? known.reduce<number>((a, b) => a + (b ?? 0), 0) : null;
  const id = (line: QuoteLineDraft, field: string) => `${testIdPrefix}-line-${line.key}-${field}`;

  return (
    <section className="space-y-3 rounded-lg border border-border p-5">
      <h2 className="font-semibold">{title}</h2>
      {has('inventory:read') && (
        <ItemSearch
          language={language}
          onPick={(item, variantId) => {
            const variant = item.variants.find((v) => v.id === variantId);
            const options = Object.values(variant?.options ?? {}).join(' ');
            const name = nameIn(item.names, item.name, language) + (options ? ` ${options}` : '');
            setLines((all) => {
              const line: QuoteLineDraft = {
                ...blankLine(),
                variantId,
                sku: variant?.sku ?? null,
                description: name,
                price: variant?.sale_price_minor != null ? toDecimalString(variant.sale_price_minor, currency) : '',
                tax: item.sale_tax_bp != null ? percentText(item.sale_tax_bp) : '',
                itemTaxBp: item.sale_tax_bp ?? null,
                taxOver: item.sale_tax_over === true,
              };
              // An empty first line is replaced, not kept.
              const first = all[0];
              return all.length === 1 && first && first.variantId === null && first.description === '' && first.price === '' ? [line] : [...all, line];
            });
          }}
        />
      )}
      <div className="space-y-3" data-testid={`${testIdPrefix}-lines`}>
        {lines.map((line, i) => {
          const amount = lineMinor(line, currency);
          return (
            <div
              key={line.key}
              className="grid grid-cols-2 items-end gap-3 rounded-md border border-border p-3 @2xl:grid-cols-4 @5xl:grid-cols-[minmax(0,1fr)_6rem_9rem_6rem_6rem_auto]"
            >
              <div className="col-span-full @5xl:col-span-1">
                <Input
                  id={id(line, 'description')}
                  dir="auto"
                  label={line.sku ? t('sales.form.itemLine', 'Item {sku}', { sku: line.sku }) : t('sales.form.description', 'Description')}
                  value={line.description}
                  onChange={(e) => change(line.key, { description: e.target.value })}
                />
              </div>
              <Input
                id={id(line, 'quantity')}
                dir="ltr"
                inputMode="decimal"
                label={line.unit ? t('sales.form.quantityIn', 'Quantity ({unit})', { unit: line.unit }) : t('sales.form.quantity', 'Quantity')}
                value={line.quantity}
                onChange={(e) => change(line.key, { quantity: e.target.value })}
              />
              <div className="flex flex-col gap-1">
                <label className="text-xs font-semibold text-foreground" htmlFor={id(line, 'price')}>
                  {t('sales.form.price', 'Price of one')}
                </label>
                <MoneyInput
                  id={id(line, 'price')}
                  currency={currency}
                  value={line.price}
                  onValueChange={(v) => change(line.key, { price: v })}
                  placeholder={line.variantId !== null ? t('sales.form.itemPrice', 'Item’s price') : undefined}
                />
              </div>
              <Input
                id={id(line, 'discount')}
                dir="ltr"
                inputMode="decimal"
                label={t('sales.form.discount', 'Discount %')}
                value={line.discount}
                onChange={(e) => change(line.key, { discount: e.target.value })}
              />
              <Input
                id={id(line, 'tax')}
                dir="ltr"
                inputMode="decimal"
                label={t('sales.form.tax', 'Tax %')}
                value={line.tax}
                onChange={(e) => change(line.key, { tax: e.target.value })}
                placeholder={line.variantId !== null && !line.taxOver ? percentText(line.itemTaxBp ?? 0) : undefined}
              />
              <div className="flex items-center gap-2 pb-1">
                <span className="min-w-20 text-end text-sm">{amount !== null ? <Money minor={amount} currency={currency} /> : null}</span>
                <Button type="button" variant="outline" size="sm" onClick={() => remove(line.key)} aria-label={t('sales.form.removeLine', 'Remove line {n}', { n: i + 1 })}>
                  <Icon name="delete" />
                </Button>
              </div>
              {line.taxOver && line.tax.trim() === '' && (
                <p className="col-span-full text-sm text-destructive" role="status" data-testid={`${testIdPrefix}-line-tax-over`}>
                  {taxOverText(t, i + 1, line.description)}
                </p>
              )}
            </div>
          );
        })}
      </div>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <Button type="button" variant="outline" onClick={() => setLines((all) => [...all, blankLine()])} data-testid={`${testIdPrefix}-add-line`}>
          <Icon name="plus" />
          {t('sales.form.addLine', 'Add a line')}
        </Button>
        {sum !== null && (
          <p className="text-sm">
            {t('sales.form.sumBeforeTax', 'Before tax:')} <Money minor={sum} currency={currency} className="font-semibold" />
          </p>
        )}
      </div>
    </section>
  );
}

/** Find an item by name or SKU and add it as a line; each variant is its own choice. */
export function ItemSearch({ language, onPick }: { language: string | null; onPick: (item: InventoryItem, variantId: number) => void }) {
  const t = useTranslation('admin');
  const [q, setQ] = useState('');
  const [found, setFound] = useState<InventoryItem[]>([]);

  useEffect(() => {
    const text = q.trim();
    if (text.length < 2) return;
    let live = true;
    const timer = setTimeout(() => {
      inventoryApi
        .items({ q: text, perPage: 8 })
        .then((page) => {
          if (live) setFound(page.data);
        })
        .catch(() => {
          if (live) setFound([]);
        });
    }, 250);
    return () => {
      live = false;
      clearTimeout(timer);
    };
  }, [q]);

  return (
    <div className="space-y-2">
      <Input
        id="quote-item-search"
        dir="auto"
        label={t('sales.form.findItem', 'Add an item')}
        placeholder={t('sales.form.findItemHint', 'Name or SKU')}
        value={q}
        onChange={(e) => setQ(e.target.value)}
      />
      {q.trim().length >= 2 && found.length > 0 && (
        <ul className="divide-y divide-border rounded-md border border-border" data-testid="quote-item-results">
          {found.flatMap((item) =>
            item.variants
              .filter((v) => !v.archived)
              .map((v) => {
                const options = Object.values(v.options ?? {}).join(' ');
                return (
                  <li key={v.id}>
                    <button
                      type="button"
                      className="flex min-h-12 w-full items-center justify-between gap-3 px-3 text-start text-sm hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring"
                      onClick={() => {
                        onPick(item, v.id);
                        setQ('');
                        setFound([]);
                      }}
                    >
                      <span>
                        {nameIn(item.names, item.name, language)}
                        {options && <span className="ms-1 text-muted-foreground">{options}</span>}
                      </span>
                      <bdi dir="ltr" className="font-mono text-sm text-muted-foreground">
                        {v.sku}
                      </bdi>
                    </button>
                  </li>
                );
              })
          )}
        </ul>
      )}
    </div>
  );
}
