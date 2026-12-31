'use client';

/**
 * One provider price in a side panel (WHIT-1476, design section 44 §9,
 * PQ.15-PQ.17): what is bought, its price (empty while nobody knows it, never
 * a guess), where the price was read and when, and every check before.
 */

import { useState } from 'react';
import { BilingualField, useUnitLabel } from '@/components/proposals/bits';
import { DatePicker } from '@/components/ui/date-picker';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { useFetch } from '@/hooks/useFetch';
import { useWorkspaceCurrency } from '@/lib/branding-context';
import {
  PRICE_UNITS,
  filled,
  keyFrom,
  proposalsApi,
  westernDigits,
  type Bilingual,
  type PriceUnit,
  type ProposalPriceEntry,
} from '@/lib/proposals/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Money } from '@whity/ui/money/money';
import { MoneyInput } from '@whity/ui/money/money-input';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Textarea } from '@whity/ui/textarea';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from './use-proposals-refusal';

/** YYYY-MM-DD of a local calendar day. */
function dayOf(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

export function PriceSheet({ entry, canWrite, onClose, onSaved }: { entry?: ProposalPriceEntry; canWrite: boolean; onClose: () => void; onSaved: () => void }) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const unitLabel = useUnitLabel();
  const workspaceCurrency = useWorkspaceCurrency();
  const start = entry?.currency ?? workspaceCurrency;
  const money = (minor: number | null | undefined) => (minor == null ? '' : toDecimalString(minor, start));
  const count = (n: number | null | undefined) => (n == null ? '' : String(n));
  const [item, setItem] = useState<Bilingual>({ ...(entry?.items ?? {}) });
  const [unit, setUnit] = useState<PriceUnit>((entry?.unit as PriceUnit | undefined) ?? 'month');
  const [form, setForm] = useState({
    provider: entry?.provider ?? '',
    currency: start,
    price: money(entry?.price_minor),
    renewal: money(entry?.renewal_price_minor),
    introMonths: count(entry?.intro_months),
    freeQuantity: count(entry?.free_quantity),
    freeUnit: entry?.free_unit ?? '',
    tierGroup: entry?.tier_group ?? '',
    capacity: count(entry?.capacity),
    capacityUnit: entry?.capacity_unit ?? '',
    sourceUrl: entry?.source_url ?? '',
    checkedOn: entry?.checked_on ?? '',
    note: entry?.note ?? '',
  });
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const set = (change: Partial<typeof form>) => setForm((f) => ({ ...f, ...change }));
  const currency = /^[A-Z]{3}$/.test(form.currency) ? form.currency : start;

  const run = async (work: () => Promise<unknown>) => {
    setBusy(true);
    setProblem(null);
    try {
      await work();
      onSaved();
    } catch (e) {
      setProblem(proposalsErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  const save = () => {
    const names = filled(item);
    if (form.provider.trim() === '' || (!names.en && !names.ar)) {
      setProblem(t('proposals.price.needNames', 'Say who the provider is and what you buy from them.'));
      return;
    }
    const amount = (text: string): number | null => (text.trim() === '' ? null : parseMoney(text, currency));
    const whole = (text: string): number | null => {
      const v = westernDigits(text).replace(/[,\s]/g, '');
      return v === '' ? null : /^\d+$/.test(v) ? Number(v) : Number.NaN;
    };
    let prices: [number | null, number | null];
    try {
      prices = [amount(form.price), amount(form.renewal)];
    } catch {
      setProblem(t('proposals.price.badAmount', 'A price is an amount in {currency}, or empty while you don’t know it.', { currency }));
      return;
    }
    const counts = [whole(form.introMonths), whole(form.freeQuantity), whole(form.capacity)];
    if (counts.some((n) => Number.isNaN(n))) {
      setProblem(t('proposals.price.badNumber', 'Months, free amount and size are whole numbers, or empty.'));
      return;
    }
    const body = {
      provider: form.provider.trim(),
      item: names,
      unit,
      currency: form.currency,
      price_minor: prices[0],
      renewal_price_minor: prices[1],
      intro_months: counts[0],
      free_quantity: counts[1],
      free_unit: form.freeUnit.trim(),
      tier_group: keyFrom(form.tierGroup) || null,
      capacity: counts[2],
      capacity_unit: form.capacityUnit.trim(),
      source_url: form.sourceUrl.trim(),
      checked_on: form.checkedOn || null,
      note: form.note.trim(),
    };
    void run(() => (entry ? proposalsApi.updatePrice(entry.id, body) : proposalsApi.createPrice(body)));
  };

  return (
    <Sheet open onOpenChange={(open) => !open && onClose()}>
      <SheetContent className="w-full gap-5 text-sm sm:max-w-xl" data-testid="price-sheet">
        <SheetHeader>
          <SheetTitle className="text-lg">{entry ? t('proposals.price.title', 'Provider price') : t('proposals.price.new', 'New price')}</SheetTitle>
          <SheetDescription className="text-sm">{t('proposals.price.hint', 'What customers pay a provider. Keep the page you read it on and the day you checked.')}</SheetDescription>
        </SheetHeader>

        <fieldset className="space-y-5" disabled={!canWrite || busy}>
          <Input id="price-provider" label={t('proposals.price.provider', 'Provider')} value={form.provider} maxLength={120} onChange={(e) => set({ provider: e.target.value })} />
          <BilingualField id="price-item" label={t('proposals.price.item', 'What you buy')} value={item} maxLength={200} disabled={!canWrite} onChange={setItem} />
          <div className="grid gap-4 sm:grid-cols-3">
            <Input
              id="price-currency"
              dir="ltr"
              className="font-mono"
              label={t('proposals.catalog.currency', 'Currency')}
              value={form.currency}
              maxLength={3}
              onChange={(e) => set({ currency: e.target.value.toUpperCase() })}
            />
            <div className="space-y-1.5">
              <label htmlFor="price-amount" className="text-xs font-semibold">
                {t('proposals.price.amount', 'Price')}
              </label>
              <MoneyInput id="price-amount" currency={currency} value={form.price} onValueChange={(price) => set({ price })} />
            </div>
            <div className="space-y-1.5">
              <label htmlFor="price-unit" className="text-xs font-semibold">
                {t('proposals.price.unit', 'Paid')}
              </label>
              <Select value={unit} onValueChange={(v) => setUnit(v as PriceUnit)} disabled={!canWrite}>
                <SelectTrigger id="price-unit" className="w-full">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {PRICE_UNITS.map((u) => (
                    <SelectItem key={u} value={u}>
                      {unitLabel(u)}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          </div>
          <p className="text-muted-foreground">{t('proposals.price.unknown', 'Leave the price empty while you don’t know it. A proposal that needs it waits until someone fills it in.')}</p>
          <div className="grid gap-4 sm:grid-cols-2">
            <Input
              id="price-intro"
              dir="ltr"
              inputMode="numeric"
              label={t('proposals.price.intro', 'First price lasts, months')}
              value={form.introMonths}
              onChange={(e) => set({ introMonths: e.target.value })}
            />
            <div className="space-y-1.5">
              <label htmlFor="price-renewal" className="text-xs font-semibold">
                {t('proposals.price.renewal', 'Price after that')}
              </label>
              <MoneyInput id="price-renewal" currency={currency} value={form.renewal} onValueChange={(renewal) => set({ renewal })} />
            </div>
            <Input
              id="price-free"
              dir="ltr"
              inputMode="numeric"
              label={t('proposals.price.free', 'Free amount')}
              value={form.freeQuantity}
              onChange={(e) => set({ freeQuantity: e.target.value })}
            />
            <Input id="price-free-unit" label={t('proposals.price.freeUnit', 'Of what')} placeholder={t('proposals.price.freeUnitExample', 'map loads')} value={form.freeUnit} maxLength={40} onChange={(e) => set({ freeUnit: e.target.value })} />
            <Input
              id="price-tier"
              dir="ltr"
              label={t('proposals.price.tier', 'Product it is a size of')}
              helperText={t('proposals.price.tierHint', 'The same word on each size, such as kvm. The smallest that fits is picked.')}
              value={form.tierGroup}
              maxLength={60}
              onChange={(e) => set({ tierGroup: e.target.value })}
            />
            <div className="grid grid-cols-2 gap-3">
              <Input id="price-capacity" dir="ltr" inputMode="numeric" label={t('proposals.price.capacity', 'Size')} value={form.capacity} onChange={(e) => set({ capacity: e.target.value })} />
              <Input id="price-capacity-unit" label={t('proposals.price.freeUnit', 'Of what')} placeholder="GB" value={form.capacityUnit} maxLength={40} onChange={(e) => set({ capacityUnit: e.target.value })} />
            </div>
          </div>
          <Input
            id="price-source"
            dir="ltr"
            type="url"
            label={t('proposals.price.source', 'Page it was read on')}
            placeholder="https://"
            value={form.sourceUrl}
            maxLength={1000}
            onChange={(e) => set({ sourceUrl: e.target.value })}
          />
          <div className="flex flex-wrap items-end gap-3">
            <div className="w-full sm:w-56">
              <DatePicker label={t('proposals.price.checkedOn', 'Checked on')} value={form.checkedOn || undefined} onChange={(d) => set({ checkedOn: d ? dayOf(d) : '' })} />
            </div>
            {canWrite && (
              <Button type="button" variant="outline" onClick={() => set({ checkedOn: dayOf(new Date()) })} data-testid="price-today">
                {t('proposals.price.today', 'I checked it today')}
              </Button>
            )}
          </div>
          <div className="space-y-1.5">
            <label htmlFor="price-note" className="text-xs font-semibold">
              {t('proposals.price.note', 'Note')}
            </label>
            <Textarea id="price-note" rows={2} maxLength={1000} value={form.note} onChange={(e) => set({ note: e.target.value })} />
          </div>
        </fieldset>

        {entry && <Checks entry={entry} />}

        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        {canWrite && (
          <SheetFooter>
            {entry && (
              <Button variant="outline" className="sm:me-auto" disabled={busy} onClick={() => void run(() => proposalsApi.updatePrice(entry.id, { archived: entry.archived_at === null }))}>
                {entry.archived_at === null ? t('proposals.archive', 'Archive') : t('proposals.restore', 'Bring back')}
              </Button>
            )}
            <Button variant="outline" onClick={onClose} disabled={busy}>
              {t('action.cancel', 'Cancel')}
            </Button>
            <Button onClick={save} loading={busy} data-testid="price-save">
              {entry ? t('action.save', 'Save') : t('proposals.price.add', 'Add the price')}
            </Button>
          </SheetFooter>
        )}
      </SheetContent>
    </Sheet>
  );
}

/** Every check of the price, newest first: they are kept as they were. */
function Checks({ entry }: { entry: ProposalPriceEntry }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const checks = useFetch(() => proposalsApi.priceChecks(entry.id), [entry.id]);
  if ((checks.data ?? []).length === 0) return null;

  return (
    <section className="space-y-2">
      <h3 className="font-medium">{t('proposals.price.checks', 'Earlier checks')}</h3>
      <ul className="divide-y divide-border rounded-md border border-border" data-testid="price-checks">
        {(checks.data ?? []).map((check) => (
          <li key={check.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
            <span>
              {check.new_price_minor == null ? t('proposals.price.missing', 'No price yet') : <Money minor={check.new_price_minor} currency={check.currency} />}
              {check.checked_by_name && <span className="ms-2 text-muted-foreground">{check.checked_by_name}</span>}
            </span>
            <span className="text-muted-foreground">{dates.date(check.checked_on ?? check.created_at)}</span>
          </li>
        ))}
      </ul>
    </section>
  );
}
