'use client';

/**
 * Writing a sales invoice or a supplier bill (WHIT-1318, design section 32
 * §5.2-§5.3; `side`): the customer or supplier (and the supplier's own number),
 * the invoice and due dates, and its lines. A line is an item (its price and
 * tax category come from the item when left empty) or a free line, with a
 * quantity, a price in the invoice's currency, a discount and a tax code from
 * the books. The tax code is left on "As the item says" so the item's tax
 * category picks it. Notes stay with the team.
 *
 * New invoices and drafts share this form; one main button saves a draft,
 * which posts nothing. No card yet (brand ask): section 21's record page.
 */

import { useState } from 'react';
import { AddFirstContact } from '@/components/contacts/add-first-contact';
import { DatePicker } from '@/components/ui/date-picker';
import { Input } from '@/components/ui/input';
import { ItemSearch } from '@/components/sales/quote-form';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { contactsApi } from '@/lib/contacts/api';
import { nameIn } from '@/lib/inventory/api';
import { percentText, percentToBp } from '@/lib/sales/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { MoneyInput } from '@whity/ui/money/money-input';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Textarea } from '@whity/ui/textarea';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useAccountingErrorText } from '@/components/money/use-accounting-error-text';
import { accountingApi, isoDay, type Invoice, type InvoiceLineRequest, type InvoiceRequest, type Side, type TaxCode } from '@/lib/accounting/api';

/** "As the item says": the item's tax category picks the code on the server. */
const ITEM_TAX = '__item';

interface LineDraft {
  key: string;
  variantId: number | null;
  description: string;
  quantity: string;
  price: string;
  discount: string;
  taxCode: string;
  /** The branch the line was saved with; a new line has none yet. */
  ouId?: number | null;
}

let keys = 0;
const nextKey = () => `i${++keys}`;

function blankLine(defaultTax: string): LineDraft {
  return {
    key: nextKey(),
    variantId: null,
    description: '',
    quantity: '1',
    price: '',
    discount: '',
    taxCode: defaultTax,
  };
}

/** A quantity as stored (an integer with its decimals) back to text: 1500 with 3 decimals is "1.5". */
function quantityString(quantity: number, decimals: number): string {
  if (decimals <= 0) return String(quantity);
  return String(quantity / 10 ** decimals);
}

function linesOf(invoice: Invoice): LineDraft[] {
  return (invoice.lines ?? []).map((l) => ({
    key: nextKey(),
    variantId: l.variant_id ?? null,
    description: l.description,
    quantity: quantityString(l.quantity, l.quantity_decimals),
    price: toDecimalString(l.unit_price_minor, invoice.currency),
    discount: l.discount_bp ? percentText(l.discount_bp) : '',
    taxCode: String(l.tax_code_id),
    ouId: l.ou_id ?? null,
  }));
}

/** A tax code's name in the reader's language, with its rate. */
export function taxCodeText(code: TaxCode, language: string | null): string {
  const name = (language && code.names?.[language]) || code.name;
  return `${name} (${percentText(code.rate_bp)}%)`;
}

export interface InvoiceFormProps {
  /** The draft being changed; a new invoice when left out. */
  invoice?: Invoice;
  /** The workspace's currency, for a new invoice (CU.1). */
  currency: string;
  /** Start from this customer or supplier (from a contact's page). */
  customerId?: number;
  /** A sales invoice (default) or a supplier bill. */
  side?: Side;
  saveLabel: string;
  onSave: (body: InvoiceRequest & { supplier_number?: string }) => Promise<void>;
  onCancel: () => void;
}

export function InvoiceForm({ invoice, currency: workspaceCurrency, customerId, side = 'sale', saveLabel, onSave, onCancel }: InvoiceFormProps) {
  const accountingErrorText = useAccountingErrorText();
  const buying = side === 'purchase';
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const { has } = useCapabilities();
  const currency = invoice?.currency ?? workspaceCurrency;
  const customers = useFetch(() => contactsApi.list({ kind: buying ? 'supplier' : 'customer', perPage: 200 }), [buying]);
  const taxCodes = useFetch(() => accountingApi.taxCodes(buying ? 'input' : 'output'), [buying]);
  const settings = useFetch(() => (buying ? Promise.resolve(null) : accountingApi.invoiceSettings()), [buying]);
  const billSettings = useFetch(() => (buying ? accountingApi.billSettings() : Promise.resolve(null)), [buying]);
  // Only someone who writes for several branches is asked which one.
  const branches = (buying ? billSettings.data?.branches : settings.data?.branches) ?? [];
  const saved = (invoice?.lines ?? []).map((l) => l.ou_id ?? null);
  const [branch, setBranch] = useState<number | null>(saved.length > 0 && saved.every((id) => id === saved[0]) ? (saved[0] ?? null) : null);
  const [customer, setCustomer] = useState(invoice ? String(invoice.contact_id) : customerId !== undefined ? String(customerId) : '');
  const [issueDate, setIssueDate] = useState<string>(invoice?.issue_date ?? isoDay(new Date()));
  const [dueDate, setDueDate] = useState<string | null>(invoice?.due_date ?? null);
  const [includeTax, setIncludeTax] = useState<boolean | null>(invoice?.prices_include_tax ?? null);
  const [lines, setLines] = useState<LineDraft[]>(() => (invoice ? linesOf(invoice) : [blankLine(ITEM_TAX)]));
  const [notes, setNotes] = useState(invoice?.notes ?? '');
  const [supplierNumber, setSupplierNumber] = useState(invoice?.supplier_number ?? '');
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const pricesIncludeTax = includeTax ?? settings.data?.prices_include_tax ?? false;
  const codes = (taxCodes.data ?? []).filter((c) => !c.archived);
  // A draft keeps the code it was saved with, also once that is archived.
  const savedCodes = new Map((invoice?.lines ?? []).map((l) => [String(l.tax_code_id), `${l.tax_code} (${percentText(l.tax_rate_bp ?? 0)}%)`]));

  const change = (key: string, patch: Partial<LineDraft>) => setLines((all) => all.map((l) => (l.key === key ? { ...l, ...patch } : l)));
  const remove = (key: string) => setLines((all) => (all.length > 1 ? all.filter((l) => l.key !== key) : [blankLine(ITEM_TAX)]));

  /** What a line comes to before tax, for the form's own sum; the saved invoice's totals are the server's. */
  const lineMinor = (line: LineDraft): number | null => {
    if (line.price.trim() === '') return null;
    try {
      const price = parseMoney(line.price, currency);
      const quantity = Number(line.quantity);
      const discount = percentToBp(line.discount) ?? 0;
      return Number.isFinite(quantity) ? Math.round(price * quantity * (1 - discount / 10000)) : null;
    } catch {
      return null;
    }
  };
  const known = lines.map(lineMinor);
  const sum = known.every((v) => v !== null) ? known.reduce<number>((a, b) => a + (b ?? 0), 0) : null;

  const save = async () => {
    if (customer === '') {
      setProblem(buying ? t('money.form.noSupplier', 'Choose the supplier.') : t('money.form.noCustomer', 'Choose the customer.'));
      return;
    }
    if (branches.length > 0 && branch === null && lines.every((l) => l.ouId == null)) {
      setProblem(t('money.form.noBranch', 'Choose the branch.'));
      return;
    }
    const body: InvoiceLineRequest[] = [];
    for (const [i, line] of lines.entries()) {
      const n = i + 1;
      const quantity = line.quantity.trim();
      if (!/^\d+(\.\d+)?$/.test(quantity) || Number(quantity) <= 0) {
        setProblem(t('money.form.badQuantity', 'Line {n}: the quantity is a number more than 0.', { n }));
        return;
      }
      if (line.variantId === null && line.description.trim() === '') {
        setProblem(t('money.form.noDescription', 'Line {n}: say what it is, or choose an item.', { n }));
        return;
      }
      const discount = percentToBp(line.discount);
      if (discount === null) {
        setProblem(t('money.form.badDiscount', 'Line {n}: a discount is a percent from 0 to 100.', { n }));
        return;
      }
      let price: number | undefined;
      if (line.price.trim() !== '') {
        try {
          price = parseMoney(line.price, currency);
        } catch {
          setProblem(t('money.form.badPrice', 'Line {n}: the price doesn’t look right.', { n }));
          return;
        }
      } else if (line.variantId === null) {
        setProblem(t('money.form.noPrice', 'Line {n}: give a price.', { n }));
        return;
      }
      body.push({
        ...(line.variantId !== null ? { variant_id: line.variantId } : {}),
        ...(line.description.trim() !== '' ? { description: line.description.trim() } : {}),
        quantity,
        ...(price !== undefined ? { unit_price_minor: price } : {}),
        discount_bp: discount,
        ...(line.taxCode !== ITEM_TAX ? { tax_code: Number(line.taxCode) } : {}),
        ...((branch ?? line.ouId) != null ? { ou_id: branch ?? line.ouId } : {}),
      });
    }
    setSaving(true);
    setProblem(null);
    try {
      await onSave({
        contact_id: Number(customer),
        ...(buying ? { supplier_number: supplierNumber.trim() } : {}),
        issue_date: issueDate,
        due_date: dueDate,
        prices_include_tax: pricesIncludeTax,
        notes: notes.trim(),
        lines: body,
      });
    } catch (error) {
      setProblem(accountingErrorText(error));
    } finally {
      setSaving(false);
    }
  };

  const customerList = customers.data?.data ?? [];

  return (
    <form
      className="@container space-y-6"
      data-testid="invoice-form"
      onSubmit={(e) => {
        e.preventDefault();
        void save();
      }}
    >
      <section className="grid gap-4 rounded-lg border border-border p-5 sm:grid-cols-2 lg:grid-cols-4">
        <div className="space-y-1.5">
          <label className="text-sm font-medium" htmlFor="invoice-customer">
            {buying ? t('money.form.supplier', 'Supplier') : t('money.form.customer', 'Customer')}
          </label>
          <Select value={customer} onValueChange={setCustomer}>
            <SelectTrigger id="invoice-customer" data-testid="invoice-customer" className="w-full">
              <SelectValue placeholder={buying ? t('money.form.chooseSupplier', 'Choose a supplier') : t('money.form.chooseCustomer', 'Choose a customer')} />
            </SelectTrigger>
            <SelectContent>
              {customerList.map((c) => (
                <SelectItem key={c.id} value={String(c.id)}>
                  {c.name}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          {customers.data !== null && customerList.length === 0 && (
            <AddFirstContact
              as={buying ? 'supplier' : 'customer'}
              onAdded={async (contact) => {
                await customers.refetchSilent();
                setCustomer(String(contact.id));
              }}
            />
          )}
        </div>
        {branches.length > 0 && (
          <div className="space-y-1.5">
            <label className="text-sm font-medium" htmlFor="invoice-branch">
              {t('money.form.branch', 'Branch')}
            </label>
            <Select value={branch === null ? '' : String(branch)} onValueChange={(v) => setBranch(Number(v))}>
              <SelectTrigger id="invoice-branch" data-testid="invoice-branch" className="w-full">
                <SelectValue placeholder={t('money.form.chooseBranch', 'Choose a branch')} />
              </SelectTrigger>
              <SelectContent>
                {branches.map((b) => (
                  <SelectItem key={b.id} value={String(b.id)}>
                    <bdi>{b.name}</bdi>
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        )}
        {buying && (
          <Input
            id="bill-supplier-number"
            dir="ltr"
            label={t('money.form.supplierNumber', 'Their invoice number')}
            value={supplierNumber}
            onChange={(e) => setSupplierNumber(e.target.value)}
          />
        )}
        <DatePicker label={buying ? t('money.form.billDate', 'Bill date') : t('money.form.issueDate', 'Invoice date')} value={issueDate} onChange={(d) => setIssueDate(d ? isoDay(d) : isoDay(new Date()))} />
        <DatePicker
          label={t('money.form.dueDate', 'Pay by')}
          value={dueDate ?? undefined}
          onChange={(d) => setDueDate(d ? isoDay(d) : null)}
          helperText={
            dueDate === null
              ? buying
                ? t('money.form.dueDefaultSupplier', 'Leave it empty for the supplier’s usual terms.')
                : t('money.form.dueDefault', 'Leave it empty for the usual {days} days.', { days: settings.data?.invoice_payment_terms_days ?? 30 })
              : undefined
          }
        />
        <label className="flex items-center gap-2 self-end pb-2 text-sm">
          <Checkbox checked={pricesIncludeTax} onCheckedChange={(v) => setIncludeTax(v === true)} data-testid="invoice-include-tax" />
          {t('money.form.includeTax', 'Prices include tax')}
        </label>
      </section>

      <section className="space-y-3 rounded-lg border border-border p-5">
        <h2 className="font-semibold">{buying ? t('money.form.linesBought', 'What you bought') : t('money.form.lines', 'What you sold')}</h2>
        {has('inventory:read') && (
          <ItemSearch
            language={language}
            onPick={(item, variantId) => {
              const variant = item.variants.find((v) => v.id === variantId);
              const options = Object.values(variant?.options ?? {}).join(' ');
              const name = nameIn(item.names, item.name, language) + (options ? ` ${options}` : '');
              setLines((all) => {
                const line: LineDraft = {
                  ...blankLine(ITEM_TAX),
                  variantId,
                  description: name,
                  price: (() => {
                    const minor = buying ? variant?.purchase_price_minor : variant?.sale_price_minor;
                    return minor != null ? toDecimalString(minor, currency) : '';
                  })(),
                };
                const first = all[0];
                return all.length === 1 && first && first.variantId === null && first.description === '' && first.price === '' ? [line] : [...all, line];
              });
            }}
          />
        )}
        <div className="space-y-3" data-testid="invoice-lines">
          {lines.map((line, i) => {
            const amount = lineMinor(line);
            return (
              <div
                key={line.key}
                className="grid grid-cols-2 items-end gap-3 rounded-md border border-border p-3 @2xl:grid-cols-4 @5xl:grid-cols-[minmax(0,1fr)_6rem_9rem_6rem_12rem_auto]"
              >
                <div className="col-span-full @5xl:col-span-1">
                  <Input
                    id={`invoice-line-${line.key}-description`}
                    dir="auto"
                    label={t('money.form.description', 'Description')}
                    value={line.description}
                    onChange={(e) => change(line.key, { description: e.target.value })}
                  />
                </div>
                <Input
                  id={`invoice-line-${line.key}-quantity`}
                  dir="ltr"
                  inputMode="decimal"
                  label={t('money.form.quantity', 'Quantity')}
                  value={line.quantity}
                  onChange={(e) => change(line.key, { quantity: e.target.value })}
                />
                <div className="space-y-1.5">
                  <label className="text-sm font-medium" htmlFor={`invoice-line-${line.key}-price`}>
                    {t('money.form.price', 'Price of one')}
                  </label>
                  <MoneyInput
                    id={`invoice-line-${line.key}-price`}
                    currency={currency}
                    value={line.price}
                    onValueChange={(v) => change(line.key, { price: v })}
                    placeholder={line.variantId !== null ? t('money.form.itemPrice', 'Item’s price') : undefined}
                  />
                </div>
                <Input
                  id={`invoice-line-${line.key}-discount`}
                  dir="ltr"
                  inputMode="decimal"
                  label={t('money.form.discount', 'Discount %')}
                  value={line.discount}
                  onChange={(e) => change(line.key, { discount: e.target.value })}
                />
                <div className="space-y-1.5">
                  <label className="text-sm font-medium" htmlFor={`invoice-line-${line.key}-tax`}>
                    {t('money.form.tax', 'Sales tax')}
                  </label>
                  <Select value={line.taxCode} onValueChange={(v) => change(line.key, { taxCode: v })}>
                    <SelectTrigger id={`invoice-line-${line.key}-tax`} className="w-full">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value={ITEM_TAX}>{t('money.form.taxFromItem', 'As the item says')}</SelectItem>
                      {codes.map((code) => (
                        <SelectItem key={code.id} value={String(code.id)}>
                          {taxCodeText(code, language)}
                        </SelectItem>
                      ))}
                      {taxCodes.data !== null && savedCodes.has(line.taxCode) && !codes.some((c) => String(c.id) === line.taxCode) && (
                        <SelectItem value={line.taxCode}>{savedCodes.get(line.taxCode)}</SelectItem>
                      )}
                    </SelectContent>
                  </Select>
                </div>
                <div className="flex items-center gap-2 pb-1">
                  <span className="min-w-20 text-end text-sm">{amount !== null ? <Money minor={amount} currency={currency} /> : null}</span>
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => remove(line.key)}
                    aria-label={t('money.form.removeLine', 'Remove line {n}', {
                      n: i + 1,
                    })}
                  >
                    <Icon name="delete" />
                  </Button>
                </div>
              </div>
            );
          })}
        </div>
        <div className="flex flex-wrap items-center justify-between gap-3">
          <Button type="button" variant="outline" onClick={() => setLines((all) => [...all, blankLine(ITEM_TAX)])} data-testid="invoice-add-line">
            <Icon name="plus" />
            {t('money.form.addLine', 'Add a line')}
          </Button>
          {sum !== null && (
            <p className="text-sm">
              {pricesIncludeTax ? t('money.form.sumWithTax', 'Total with tax:') : t('money.form.sumBeforeTax', 'Before tax:')}{' '}
              <Money minor={sum} currency={currency} className="font-semibold" />
            </p>
          )}
        </div>
      </section>

      <section className="rounded-lg border border-border p-5">
        <div className="space-y-1.5">
          <label htmlFor="invoice-notes" className="text-sm font-medium">
            {t('money.form.notes', 'Notes for the team')}
          </label>
          <Textarea id="invoice-notes" dir="auto" rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} />
          <p className="text-sm text-muted-foreground">{buying ? t('money.form.notesHintBill', 'Only for your team.') : t('money.form.notesHint', 'Never printed on the invoice.')}</p>
        </div>
      </section>

      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      <div className="flex justify-end gap-2">
        <Button type="button" variant="outline" onClick={onCancel} disabled={saving}>
          {t('action.cancel', 'Cancel')}
        </Button>
        <Button type="submit" loading={saving} data-testid="invoice-save">
          {saveLabel}
        </Button>
      </div>
    </form>
  );
}
