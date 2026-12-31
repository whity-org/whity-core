'use client';

/**
 * Making or changing a coupon or an offer (design section 45 §6.2). What comes
 * off and who types what is first; limits are below and may all stay empty.
 * Days are the workspace's: it counts from the start of the first day to the
 * end of the last. The kind and the currency never change after it is made.
 */

import { useEffect, useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useFetch } from '@/hooks/useFetch';
import { addDays, dateInZone, dateKey, parseDateKey, zonedIsoFor } from '@/lib/calendar/layout';
import { catalogueApi, type Promotion, type PromotionCondition, type PromotionRequest, type PromotionUpdate } from '@/lib/catalogue/api';
import type { MenuBasics } from '@/lib/catalogue/use-menu-basics';
import { percentText, percentToBp } from '@/lib/sales/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import type { BilingualValue } from '@whity/ui/bilingual-input';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Icon } from '@whity/ui/icon';
import { cleanLocalizedText } from '@whity/ui/localized-text';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { SearchField } from '@whity/ui/search-field';
import { useTranslation } from '@whity/features/i18n';
import { useText } from './bits';
import { PriceInput, WordsInput, minorOf, priceText, wholeOf } from './fields';
import { SwitchRow } from './switch-row';
import { useCatalogueErrorText } from './use-catalogue-refusal';

type Kind = Promotion['kind'];

export function useKindLabel(): (kind: Kind) => string {
  const t = useTranslation('admin');
  return (kind) =>
    kind === 'code' ? t('catalogue.coupon.kind.code', 'A code people type') : kind === 'automatic' ? t('catalogue.coupon.kind.automatic', 'An offer everybody gets') : t('catalogue.coupon.kind.delivery', 'Free delivery');
}

export function PromotionDialog({
  promotion,
  basics,
  conditions,
  onClose,
  onSaved,
}: {
  promotion: Promotion | null;
  basics: MenuBasics;
  /** Plugins' conditions, when there are any. */
  conditions: PromotionCondition[];
  onClose: () => void;
  onSaved: () => Promise<void>;
}) {
  const t = useTranslation('admin');
  const catalogueErrorText = useCatalogueErrorText();
  const text = useText();
  const kindLabel = useKindLabel();
  const currency = promotion?.currency ?? basics.settings.currency;
  const zone = basics.timeZone;
  const day = (at: string | null, before = 0) => (at === null ? '' : dateKey(dateInZone(new Date(new Date(at).getTime() - before), zone)));

  const [kind, setKind] = useState<Kind>(promotion?.kind ?? 'code');
  const [name, setName] = useState<BilingualValue>({ ...(promotion?.name ?? {}) });
  const [code, setCode] = useState(promotion?.code ?? '');
  const [off, setOff] = useState<'percent' | 'amount'>(promotion?.amount_minor ? 'amount' : 'percent');
  const [percent, setPercent] = useState(promotion?.percent_bp ? percentText(promotion.percent_bp) : '');
  const [amount, setAmount] = useState(priceText(promotion?.amount_minor, currency));
  const [only, setOnly] = useState((promotion?.listing_ids.length ?? 0) + (promotion?.category_ids.length ?? 0) > 0);
  const [sections, setSections] = useState<number[]>(promotion?.category_ids ?? []);
  const [listings, setListings] = useState<number[]>(promotion?.listing_ids ?? []);
  const [minimum, setMinimum] = useState(priceText(promotion?.min_subtotal_minor, currency));
  const [from, setFrom] = useState(day(promotion?.starts_at ?? null));
  // `ends_at` is the first moment it no longer counts, so the last day is the one before it.
  const [until, setUntil] = useState(day(promotion?.ends_at ?? null, 1));
  const [maxUses, setMaxUses] = useState(promotion?.max_uses ? String(promotion.max_uses) : '');
  const [maxEach, setMaxEach] = useState(promotion?.max_per_customer ? String(promotion.max_per_customer) : '');
  const [firstOrder, setFirstOrder] = useState(promotion?.first_order ?? false);
  const [ticked, setTicked] = useState<string[]>(promotion?.conditions ?? []);
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    const words = cleanLocalizedText(name);
    if (Object.keys(words).length === 0) return setProblem(t('catalogue.coupon.needsName', 'Give it a name, such as Welcome.'));
    if (kind === 'code' && code.trim() === '') return setProblem(t('catalogue.coupon.needsCode', 'Type the code people will use.'));
    const bp = kind !== 'free_delivery' && off === 'percent' ? percentToBp(percent) : null;
    const minor = kind !== 'free_delivery' && off === 'amount' ? minorOf(amount, currency) : null;
    if (kind !== 'free_delivery' && !(off === 'percent' ? bp && bp <= 10000 : minor)) {
      return setProblem(off === 'percent' ? t('catalogue.coupon.badPercent', 'Say how much comes off: more than 0% and up to 100%.') : t('catalogue.coupon.badAmount', 'Say how much comes off, such as 5.00.'));
    }
    if (only && sections.length + listings.length === 0) return setProblem(t('catalogue.coupon.needsTarget', 'Choose at least one section or item, or everything.'));
    const least = minorOf(minimum, currency);
    const uses = wholeOf(maxUses, 1);
    const each = wholeOf(maxEach, 1);
    if (least === undefined) return setProblem(t('catalogue.coupon.badMinimum', 'Check the least the order comes to.'));
    if (uses === undefined || each === undefined) return setProblem(t('catalogue.coupon.badLimit', 'A limit is a whole number, or empty.'));
    const first = parseDateKey(from);
    const last = parseDateKey(until);
    if (from !== '' && until !== '' && until < from) return setProblem(t('catalogue.coupon.badDays', 'The last day comes before the first.'));
    const keptAt = (before: string, now: string, had: string | null | undefined, next: string | null) => (before === now ? (had ?? null) : next);
    const body: PromotionUpdate = {
      name: words,
      code: kind === 'automatic' || code.trim() === '' ? null : code.trim(),
      percent_bp: bp,
      amount_minor: minor ?? null,
      listing_ids: only ? listings : [],
      category_ids: only ? sections : [],
      first_order: firstOrder,
      conditions: ticked,
      min_subtotal_minor: least || null,
      starts_at: keptAt(day(promotion?.starts_at ?? null), from, promotion?.starts_at, first && zonedIsoFor(first, '00:00', zone)),
      ends_at: keptAt(day(promotion?.ends_at ?? null, 1), until, promotion?.ends_at, last && zonedIsoFor(addDays(last, 1), '00:00', zone)),
      max_uses: uses,
      max_per_customer: each,
    };
    setSaving(true);
    setProblem(null);
    try {
      await (promotion ? catalogueApi.updatePromotion(promotion.id, body) : catalogueApi.createPromotion({ ...body, kind } as PromotionRequest));
      await onSaved();
    } catch (e) {
      setProblem(catalogueErrorText(e));
      setSaving(false);
    }
  };

  const tick = <T,>(all: T[], value: T, on: boolean): T[] => (on ? [...all, value] : all.filter((v) => v !== value));

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl" data-testid="promotion-dialog">
        <DialogHeader>
          <DialogTitle>{promotion ? t('catalogue.coupon.change', 'Change {name}', { name: text(promotion.name) }) : t('catalogue.coupon.new', 'New coupon or offer')}</DialogTitle>
          <DialogDescription>
            {promotion && promotion.used_count > 0 ? t('catalogue.coupon.changeHint', 'What it already took off stays as it was.') : t('catalogue.coupon.oneHint', 'On one order, the one that takes most off counts.')}
          </DialogDescription>
        </DialogHeader>
        <form
          className="grid gap-5"
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          {promotion === null && (
            <RadioGroup value={kind} onValueChange={(v) => setKind(v as Kind)} className="grid gap-1 sm:grid-cols-3" aria-label={t('catalogue.coupon.kind', 'Kind')}>
              {(['code', 'automatic', 'free_delivery'] as const).map((k) => (
                <label key={k} htmlFor={`coupon-kind-${k}`} className="flex min-h-10 cursor-pointer items-center gap-2 text-sm">
                  <RadioGroupItem id={`coupon-kind-${k}`} value={k} />
                  {kindLabel(k)}
                </label>
              ))}
            </RadioGroup>
          )}
          <WordsInput id="coupon-name" label={t('catalogue.field.name', 'Name')} hint={t('catalogue.coupon.nameHint', 'Customers see it beside what comes off.')} value={name} onChange={setName} />
          {kind !== 'automatic' && (
            <Input
              id="coupon-code"
              dir="ltr"
              autoComplete="off"
              autoCapitalize="characters"
              maxLength={32}
              label={kind === 'code' ? t('catalogue.coupon.code', 'Code') : t('catalogue.coupon.codeOptional', 'Code (optional)')}
              helperText={kind === 'code' ? t('catalogue.coupon.codeHint', 'Letters and digits, such as WELCOME10. Capitals or not, it is the same.') : t('catalogue.coupon.codeNone', 'Without one, every order gets it.')}
              value={code}
              onChange={(e) => setCode(e.target.value.toUpperCase())}
            />
          )}
          {kind !== 'free_delivery' && (
            <fieldset className="grid gap-2">
              <legend className="mb-1 text-sm font-semibold text-foreground">{t('catalogue.coupon.off', 'What comes off')}</legend>
              <RadioGroup value={off} onValueChange={(v) => setOff(v as 'percent' | 'amount')} className="flex flex-wrap gap-x-6" aria-label={t('catalogue.coupon.off', 'What comes off')}>
                <label htmlFor="coupon-off-percent" className="flex min-h-10 cursor-pointer items-center gap-2 text-sm">
                  <RadioGroupItem id="coupon-off-percent" value="percent" />
                  {t('catalogue.coupon.percent', 'A percentage')}
                </label>
                <label htmlFor="coupon-off-amount" className="flex min-h-10 cursor-pointer items-center gap-2 text-sm">
                  <RadioGroupItem id="coupon-off-amount" value="amount" />
                  {t('catalogue.coupon.amount', 'An amount')}
                </label>
              </RadioGroup>
              <div className="w-full sm:w-56">
                {off === 'percent' ? (
                  <Input id="coupon-percent" dir="ltr" inputMode="decimal" label={t('catalogue.coupon.percentOff', 'Percent off')} value={percent} onChange={(e) => setPercent(e.target.value)} />
                ) : (
                  <PriceInput id="coupon-amount" label={t('catalogue.coupon.amountOff', 'Amount off')} currency={currency} value={amount} onChange={setAmount} />
                )}
              </div>
            </fieldset>
          )}
          <fieldset className="grid gap-2">
            <legend className="mb-1 text-sm font-semibold text-foreground">{t('catalogue.coupon.for', 'What it is for')}</legend>
            <RadioGroup value={only ? 'only' : 'all'} onValueChange={(v) => setOnly(v === 'only')} className="flex flex-wrap gap-x-6" aria-label={t('catalogue.coupon.for', 'What it is for')}>
              <label htmlFor="coupon-for-all" className="flex min-h-10 cursor-pointer items-center gap-2 text-sm">
                <RadioGroupItem id="coupon-for-all" value="all" />
                {t('catalogue.coupon.everything', 'Everything on the menu')}
              </label>
              <label htmlFor="coupon-for-only" className="flex min-h-10 cursor-pointer items-center gap-2 text-sm">
                <RadioGroupItem id="coupon-for-only" value="only" />
                {t('catalogue.coupon.some', 'Only some')}
              </label>
            </RadioGroup>
            {only && (
              <div className="grid gap-3 rounded-card border border-border p-3">
                {basics.sections.length > 0 && (
                  <div className="grid gap-x-4 sm:grid-cols-2">
                    {basics.sections.map((s) => (
                      <label key={s.id} className="flex min-h-10 cursor-pointer items-center gap-2 text-sm">
                        <Checkbox checked={sections.includes(s.id)} onCheckedChange={(on) => setSections((all) => tick(all, s.id, on === true))} />
                        {t('catalogue.coupon.section', 'All of {name}', { name: text(s.name) })}
                      </label>
                    ))}
                  </div>
                )}
                <ListingPicker chosen={listings} onChange={setListings} />
              </div>
            )}
          </fieldset>
          <fieldset className="grid gap-4">
            <legend className="mb-1 text-sm font-semibold text-foreground">{t('catalogue.coupon.limits', 'Limits')}</legend>
            <div className="grid gap-4 sm:grid-cols-2">
              <Input id="coupon-from" type="date" label={t('catalogue.coupon.firstDay', 'First day')} value={from} onChange={(e) => setFrom(e.target.value)} />
              <Input id="coupon-until" type="date" label={t('catalogue.coupon.lastDay', 'Last day')} value={until} onChange={(e) => setUntil(e.target.value)} />
              <Input id="coupon-uses" inputMode="numeric" label={t('catalogue.coupon.maxUses', 'Uses by everybody together')} helperText={t('catalogue.emptyNoLimit', 'Empty: no limit')} value={maxUses} onChange={(e) => setMaxUses(e.target.value)} />
              <Input id="coupon-each" inputMode="numeric" label={t('catalogue.coupon.maxEach', 'Uses by each customer')} helperText={t('catalogue.emptyNoLimit', 'Empty: no limit')} value={maxEach} onChange={(e) => setMaxEach(e.target.value)} />
              <PriceInput id="coupon-minimum" label={t('catalogue.coupon.minimum', 'Only from a total of')} currency={currency} value={minimum} onChange={setMinimum} />
            </div>
            <SwitchRow label={t('catalogue.coupon.firstOrder', 'Only for a customer’s first order')} checked={firstOrder} onChange={setFirstOrder} />
            {[...conditions, ...ticked.filter((key) => !conditions.some((c) => c.key === key)).map((key) => ({ key, label: {} as Record<string, string> }))].map((c) => (
              <SwitchRow
                key={c.key}
                label={text(c.label, t('catalogue.coupon.conditionOff', 'A condition from a plugin that is off'))}
                hint={Object.keys(c.label).length === 0 ? t('catalogue.coupon.conditionOffHint', 'Nobody gets this until the plugin is on again, or you turn this off.') : undefined}
                checked={ticked.includes(c.key)}
                onChange={(on) => setTicked((all) => tick(all, c.key, on))}
              />
            ))}
          </fieldset>
          {problem && (
            <Alert variant="destructive">
              <AlertDescription>{problem}</AlertDescription>
            </Alert>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose} disabled={saving}>
              {t('action.cancel', 'Cancel')}
            </Button>
            <Button type="submit" loading={saving} data-testid="promotion-save">
              {promotion ? t('action.save', 'Save') : t('catalogue.coupon.make', 'Make it')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

/** Choose items of the menu by searching; what is chosen stays listed above. */
function ListingPicker({ chosen, onChange }: { chosen: number[]; onChange: (ids: number[]) => void }) {
  const t = useTranslation('admin');
  const text = useText();
  const [search, setSearch] = useState('');
  const [q, setQ] = useState('');
  const [names, setNames] = useState<Record<number, string>>({});
  useEffect(() => {
    const id = setTimeout(() => setQ(search.trim()), 300);
    return () => clearTimeout(id);
  }, [search]);
  const found = useFetch(() => catalogueApi.listings({ q, perPage: 6 }), [q]);
  // The names of the ones chosen before, which the search may not show.
  const before = useFetch(async () => {
    const rows = await Promise.all(chosen.slice(0, 20).map((id) => catalogueApi.listing(id).catch(() => null)));
    return Object.fromEntries(rows.flatMap((r) => (r ? [[r.id, r.name]] : [])));
  }, []);
  const nameOf = (id: number) => names[id] ?? text(before.data?.[id], t('catalogue.coupon.oneItem', 'An item'));

  return (
    <div className="grid gap-2">
      {chosen.length > 0 && (
        <ul className="flex flex-wrap gap-2">
          {chosen.map((id) => (
            <li key={id} className="inline-flex items-center rounded-control border border-border bg-card ps-3 text-sm">
              {nameOf(id)}
              <Button type="button" variant="ghost" size="icon" aria-label={t('catalogue.remove', 'Remove {name}', { name: nameOf(id) })} onClick={() => onChange(chosen.filter((x) => x !== id))}>
                <Icon name="close" size={16} />
              </Button>
            </li>
          ))}
        </ul>
      )}
      <SearchField
        value={search}
        onValueChange={setSearch}
        label={t('catalogue.coupon.pick', 'Find an item to add')}
        placeholder={t('catalogue.coupon.pick', 'Find an item to add')}
        clearLabel={t('catalogue.clearSearch', 'Clear the search')}
        onKeyDown={(e) => {
          if (e.key === 'Enter') e.preventDefault();
        }}
      />
      <ul className="divide-y divide-divider">
        {(found.data?.data ?? [])
          .filter((row) => !chosen.includes(row.id))
          .map((row) => (
            <li key={row.id}>
              <button
                type="button"
                className="flex min-h-10 w-full items-center rounded-sm px-1 text-start text-sm outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring/30"
                onClick={() => {
                  setNames((all) => ({ ...all, [row.id]: text(row.name) }));
                  onChange([...chosen, row.id]);
                }}
              >
                {text(row.name)}
              </button>
            </li>
          ))}
      </ul>
    </div>
  );
}
