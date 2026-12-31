'use client';

/**
 * Writing a quote (WHIT-1341, design section 34 §3.1-§3.2): the customer (a
 * contact marked as one), how long it is valid, and its lines. A line is an
 * item (found by name in either language or SKU, its price filled in when
 * left empty) or a free line with words of its own, for workspaces that sell
 * services and never open Inventory. Each line has a quantity, a price in the
 * quote's currency, a discount and a tax rate as percents. Terms print on the
 * quote; notes stay with the team.
 *
 * New quotes and drafts share this form; one main button saves. The brand
 * team's card is an Ask; this follows section 21's record page meanwhile.
 */

import { useState } from 'react';
import { AddFirstContact } from '@/components/contacts/add-first-contact';
import { DatePicker } from '@/components/ui/date-picker';
import { useFetch } from '@/hooks/useFetch';
import { contactsApi } from '@/lib/contacts/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';
import { useSalesRefusal } from '@/components/sales/use-sales-refusal';
import { type SalesQuote, type SalesQuoteRequest } from '@/lib/sales/api';
import { SalesLinesEditor, blankLine, draftLines, lineRequests, type QuoteLineDraft } from './sales-lines';

export { ItemSearch, type QuoteLineDraft } from './sales-lines';

function isoDay(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

/** The lines of a saved quote, to change. */
export function linesOf(quote: SalesQuote): QuoteLineDraft[] {
  return draftLines(quote.lines ?? [], quote.currency);
}

export interface QuoteFormProps {
  /** The draft being changed; a new quote when left out. */
  quote?: SalesQuote;
  /** The workspace's currency, for a new quote (CU.1). */
  currency: string;
  /** Start from this customer (from a contact's page). */
  customerId?: number;
  saveLabel: string;
  onSave: (body: SalesQuoteRequest) => Promise<void>;
  onCancel: () => void;
}

export function QuoteForm({ quote, currency: workspaceCurrency, customerId, saveLabel, onSave, onCancel }: QuoteFormProps) {
  const t = useTranslation('admin');
  const refused = useSalesRefusal();
  const currency = quote?.currency ?? workspaceCurrency;
  const customers = useFetch(() => contactsApi.list({ kind: 'customer', perPage: 200 }), []);
  const [customer, setCustomer] = useState(quote ? String(quote.contact_id) : customerId !== undefined ? String(customerId) : '');
  const [validUntil, setValidUntil] = useState<string | null>(quote?.valid_until ?? null);
  const [includeTax, setIncludeTax] = useState(quote?.prices_include_tax ?? false);
  const [lines, setLines] = useState<QuoteLineDraft[]>(() => (quote ? linesOf(quote) : [blankLine()]));
  const [terms, setTerms] = useState(quote?.terms ?? '');
  const [notes, setNotes] = useState(quote?.notes ?? '');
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
        ...(validUntil ? { valid_until: validUntil } : {}),
        ...(quote ? {} : { currency }),
        prices_include_tax: includeTax,
        terms: terms.trim(),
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

  return (
    <form
      className="@container space-y-6"
      data-testid="quote-form"
      onSubmit={(e) => {
        e.preventDefault();
        void save();
      }}
    >
      <section className="grid gap-4 rounded-lg border border-border p-5 sm:grid-cols-3">
        <div className="flex flex-col gap-1">
          <label className="text-xs font-semibold text-foreground" htmlFor="quote-customer">
            {t('sales.form.customer', 'Customer')}
          </label>
          <Select value={customer} onValueChange={setCustomer}>
            <SelectTrigger id="quote-customer" className="w-full">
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
        <DatePicker
          label={t('sales.form.validUntil', 'Valid until')}
          value={validUntil ?? undefined}
          onChange={(d) => setValidUntil(d ? isoDay(d) : null)}
          helperText={validUntil === null ? t('sales.form.validDefault', 'Leave it empty for the workspace’s usual number of days.') : undefined}
        />
        <label className="flex items-center gap-2 self-end pb-2 text-sm">
          <Checkbox checked={includeTax} onCheckedChange={(v) => setIncludeTax(v === true)} data-testid="quote-include-tax" />
          {t('sales.form.includeTax', 'Prices include tax')}
        </label>
      </section>

      <SalesLinesEditor title={t('sales.form.lines', 'What you are quoting')} currency={currency} lines={lines} setLines={setLines} />

      <section className="grid gap-4 rounded-lg border border-border p-5 sm:grid-cols-2">
        <div className="flex flex-col gap-1">
          <label htmlFor="quote-terms" className="text-xs font-semibold text-foreground">
            {t('sales.form.terms', 'Terms')}
          </label>
          <Textarea id="quote-terms" dir="auto" rows={3} value={terms} onChange={(e) => setTerms(e.target.value)} />
          <p className="text-sm text-muted-foreground">{t('sales.form.termsHint', 'Printed on the quote, for the customer.')}</p>
        </div>
        <div className="flex flex-col gap-1">
          <label htmlFor="quote-notes" className="text-xs font-semibold text-foreground">
            {t('sales.form.notes', 'Notes for the team')}
          </label>
          <Textarea id="quote-notes" dir="auto" rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} />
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
        <Button type="submit" loading={saving} data-testid="quote-save">
          {saveLabel}
        </Button>
      </div>
    </form>
  );
}
