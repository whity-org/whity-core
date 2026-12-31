'use client';

/**
 * Taking a sales order directly (WHIT-1584): the customer (a contact marked
 * as one), the place it ships from (its goods are held there at once; "No
 * stock" for an order that moves none), the dates, the customer's own order
 * number, and its lines, written as a quote's are (item or free line).
 * Notes stay with the team.
 *
 * New orders and orders not yet delivered or invoiced share this form; one
 * main button saves. No brand team card yet; this follows section 21's record
 * page meanwhile.
 */

import { useState } from 'react';
import { AddFirstContact } from '@/components/contacts/add-first-contact';
import { DatePicker } from '@/components/ui/date-picker';
import { Input } from '@/components/ui/input';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { contactsApi } from '@/lib/contacts/api';
import { inventoryApi, nameIn, yours } from '@/lib/inventory/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Textarea } from '@whity/ui/textarea';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useSalesRefusal } from '@/components/sales/use-sales-refusal';
import { type SalesOrder, type SalesOrderRequest } from '@/lib/sales/api';
import { SalesLinesEditor, blankLine, draftLines, lineRequests, type QuoteLineDraft } from './sales-lines';

const NO_STOCK = 'none';

function isoDay(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

export type OrderFormBody = Omit<SalesOrderRequest, 'idempotency_key'>;

export interface OrderFormProps {
  /** The order being changed; a new order when left out. */
  order?: SalesOrder;
  /** The workspace's currency, for a new order (CU.1). */
  currency: string;
  /** Start from this customer (from a contact's or a deal's page). */
  customerId?: number;
  /** The deal a new order goes on. */
  dealId?: number;
  saveLabel: string;
  onSave: (body: OrderFormBody) => Promise<void>;
  onCancel: () => void;
}

export function OrderForm({ order, currency: workspaceCurrency, customerId, dealId, saveLabel, onSave, onCancel }: OrderFormProps) {
  const t = useTranslation('admin');
  const refused = useSalesRefusal();
  const language = useLanguageCode();
  const { has } = useCapabilities();
  const currency = order?.currency ?? workspaceCurrency;
  const customers = useFetch(() => contactsApi.list({ kind: 'customer', perPage: 200 }), []);
  const places = useFetch(() => (has('inventory:read') ? inventoryApi.locations() : Promise.resolve([])), [has('inventory:read')]);
  const [customer, setCustomer] = useState(order ? String(order.contact_id) : customerId !== undefined ? String(customerId) : '');
  // A new order leaves the place to the server (the workspace's only place, if it has one) until one is chosen.
  const [place, setPlace] = useState<string | null>(order ? (order.location_id != null ? String(order.location_id) : NO_STOCK) : null);
  const [orderDate, setOrderDate] = useState<string | null>(order?.order_date ?? null);
  const [expectedOn, setExpectedOn] = useState<string | null>(order?.expected_on ?? null);
  const [customerRef, setCustomerRef] = useState(order?.customer_ref ?? '');
  const [includeTax, setIncludeTax] = useState(order?.prices_include_tax ?? false);
  const [lines, setLines] = useState<QuoteLineDraft[]>(() => (order ? draftLines(order.lines, order.currency) : [blankLine()]));
  const [notes, setNotes] = useState(order?.notes ?? '');
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    if (customer === '') {
      setProblem(t('sales.form.noCustomer', 'Choose the customer.'));
      return;
    }
    const built = lineRequests(lines, currency, t);
    if ('problem' in built) {
      setProblem(built.problem);
      return;
    }
    setSaving(true);
    setProblem(null);
    try {
      await onSave({
        contact_id: Number(customer),
        ...(dealId !== undefined && !order ? { deal_id: dealId } : {}),
        ...(place !== null ? { location_id: place === NO_STOCK ? null : Number(place) } : {}),
        ...(orderDate ? { order_date: orderDate } : {}),
        expected_on: expectedOn,
        ...(order ? {} : { currency }),
        prices_include_tax: includeTax,
        customer_ref: customerRef.trim(),
        notes: notes.trim(),
        lines: built.lines,
      });
    } catch (error) {
      setProblem(refused(error));
    } finally {
      setSaving(false);
    }
  };

  const customerList = customers.data?.data ?? [];
  const placeList = yours(places.data ?? []).filter((p) => p.kind !== 'virtual' && p.is_active);

  return (
    <form
      className="@container space-y-6"
      data-testid="order-form"
      onSubmit={(e) => {
        e.preventDefault();
        void save();
      }}
    >
      <section className="grid gap-4 rounded-lg border border-border p-5 sm:grid-cols-2 lg:grid-cols-3">
        <div className="flex flex-col gap-1">
          <label className="text-xs font-semibold text-foreground" htmlFor="order-customer">
            {t('sales.form.customer', 'Customer')}
          </label>
          <Select value={customer} onValueChange={setCustomer}>
            <SelectTrigger id="order-customer" className="w-full">
              <SelectValue placeholder={t('sales.form.chooseCustomer', 'Choose a customer')} />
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
              as="customer"
              onAdded={async (contact) => {
                await customers.refetchSilent();
                setCustomer(String(contact.id));
              }}
            />
          )}
        </div>
        {has('inventory:read') && (
          <div className="flex flex-col gap-1">
            <label className="text-xs font-semibold text-foreground" htmlFor="order-place">
              {t('sales.order.form.place', 'Ships from')}
            </label>
            <Select value={place ?? ''} onValueChange={setPlace}>
              <SelectTrigger id="order-place" className="w-full" data-testid="order-place">
                <SelectValue placeholder={t('sales.order.form.placeDefault', 'The usual place')} />
              </SelectTrigger>
              <SelectContent>
                {placeList.map((p) => (
                  <SelectItem key={p.id} value={String(p.id)}>
                    {nameIn(p.names, p.name, language)}
                  </SelectItem>
                ))}
                <SelectItem value={NO_STOCK}>{t('sales.order.form.noStock', 'No stock: nothing leaves a place')}</SelectItem>
              </SelectContent>
            </Select>
            <p className="text-sm text-muted-foreground">{t('sales.order.form.placeHint', 'Its goods are held there for this order at once.')}</p>
          </div>
        )}
        <Input
          id="order-customer-ref"
          dir="auto"
          label={t('sales.order.form.customerRef', 'Customer’s order number')}
          value={customerRef}
          onChange={(e) => setCustomerRef(e.target.value)}
        />
        <DatePicker
          label={t('sales.order.form.orderDate', 'Ordered on')}
          value={orderDate ?? undefined}
          onChange={(d) => setOrderDate(d ? isoDay(d) : null)}
          helperText={orderDate === null ? t('sales.order.form.orderDateDefault', 'Today when left empty.') : undefined}
        />
        <DatePicker
          label={t('sales.order.form.expectedOn', 'Customer expects it on')}
          value={expectedOn ?? undefined}
          onChange={(d) => setExpectedOn(d ? isoDay(d) : null)}
        />
        <label className="flex items-center gap-2 self-end pb-2 text-sm">
          <Checkbox checked={includeTax} onCheckedChange={(v) => setIncludeTax(v === true)} data-testid="order-include-tax" />
          {t('sales.form.includeTax', 'Prices include tax')}
        </label>
      </section>

      <SalesLinesEditor title={t('sales.order.form.lines', 'What they ordered')} currency={currency} lines={lines} setLines={setLines} testIdPrefix="order" />

      <section className="rounded-lg border border-border p-5">
        <div className="flex flex-col gap-1">
          <label htmlFor="order-notes" className="text-xs font-semibold text-foreground">
            {t('sales.form.notes', 'Notes for the team')}
          </label>
          <Textarea id="order-notes" dir="auto" rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} />
          <p className="text-sm text-muted-foreground">{t('sales.form.notesHint', 'Never shown to the customer.')}</p>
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
        <Button type="submit" loading={saving} data-testid="order-save">
          {saveLabel}
        </Button>
      </div>
    </form>
  );
}
