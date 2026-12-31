'use client';

/**
 * An item's words, price, section, limits and add-ons, edited in place (P.3):
 * changes collect in the save bar and only what changed is sent.
 */

import { useState } from 'react';
import Link from 'next/link';
import { FieldSelect } from '@/components/field-select';
import { Input } from '@/components/ui/input';
import { useCapabilities } from '@/hooks/useCapabilities';
import { catalogueApi, quantityText, type Listing, type ListingUpdate } from '@/lib/catalogue/api';
import type { MenuBasics } from '@/lib/catalogue/use-menu-basics';
import { INVENTORY_READ } from '@/lib/inventory/api';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import type { BilingualValue } from '@whity/ui/bilingual-input';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Checkbox } from '@whity/ui/checkbox';
import { Icon } from '@whity/ui/icon';
import { cleanLocalizedText } from '@whity/ui/localized-text';
import { ChangedField, SaveBar } from '@whity/ui/save-bar';
import { useTranslation } from '@whity/features/i18n';
import { useChoiceRule } from './addons-tab';
import { Field, useText } from './bits';
import { PriceInput, WordsArea, WordsInput, minorOf, priceText } from './fields';
import { useCatalogueErrorText } from './use-catalogue-refusal';

const NONE = 'none';

interface Draft {
  name: BilingualValue;
  description: BilingualValue;
  price: string;
  section: string;
  sellBy: Listing['sell_by'];
  min: string;
  max: string;
  whenOut: Listing['when_out'];
  rule: string;
  addons: number[];
}

const draftOf = (row: Listing): Draft => ({
  name: { ...row.name },
  description: { ...(row.description ?? {}) },
  price: priceText(row.price_minor, row.currency),
  section: row.category_id === null ? NONE : String(row.category_id),
  sellBy: row.sell_by,
  min: row.min_quantity === null ? '' : quantityText(row.min_quantity),
  max: row.max_quantity === null ? '' : quantityText(row.max_quantity),
  whenOut: row.when_out,
  rule: row.pricing_key ?? NONE,
  addons: row.addon_groups.map((g) => g.id),
});

const words = (value: BilingualValue) => {
  const clean = cleanLocalizedText(value);
  return Object.keys(clean).length === 0 ? null : clean;
};
const sameWords = (a: BilingualValue, b: BilingualValue) => (['ar', 'en'] as const).every((code) => (a[code] ?? '').trim() === (b[code] ?? '').trim());

export function ListingDetails({ listing, basics, canWrite, onSaved }: { listing: Listing; basics: MenuBasics; canWrite: boolean; onSaved: () => Promise<void> }) {
  const t = useTranslation('admin');
  const catalogueErrorText = useCatalogueErrorText();
  const text = useText();
  const choiceRule = useChoiceRule();
  const { has } = useCapabilities();
  const { addToast } = useToast();
  const [saved, setSaved] = useState(() => draftOf(listing));
  const [draft, setDraft] = useState(saved);
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const set = (patch: Partial<Draft>) => setDraft((d) => ({ ...d, ...patch }));
  const changed = (key: keyof Draft) =>
    key === 'name' || key === 'description' ? !sameWords(draft[key], saved[key]) : key === 'addons' ? draft.addons.join() !== saved.addons.join() : draft[key] !== saved[key];
  const unit = text(listing.unit.name, listing.unit.code);
  const sectionName = (id: string) => (id === NONE ? t('catalogue.noSection', 'No section') : text(basics.sections.find((s) => String(s.id) === id)?.name));
  const labels: Record<keyof Draft, string> = {
    name: t('catalogue.field.name', 'Name'),
    description: t('catalogue.field.description', 'Description'),
    price: t('catalogue.field.price', 'Price'),
    section: t('catalogue.field.section', 'Section'),
    sellBy: t('catalogue.field.sellBy', 'How it is sold'),
    min: t('catalogue.field.min', 'Least to buy'),
    max: t('catalogue.field.max', 'Most to buy'),
    whenOut: t('catalogue.field.whenOut', 'If it runs out after it was ordered'),
    rule: t('catalogue.field.rule', 'How it is priced'),
    addons: t('catalogue.tab.addons', 'Add-ons'),
  };
  const changes = (Object.keys(labels) as (keyof Draft)[]).filter(changed);
  const was = (value: string) => t('catalogue.was', 'Was {value}', { value: value === '' ? t('catalogue.wasEmpty', 'empty') : value });

  const save = async () => {
    const price = minorOf(draft.price, listing.currency);
    if (price === null || price === undefined) return setProblem(t('catalogue.needsPrice', 'Give it a price, such as 3.50.'));
    const body: ListingUpdate = {
      ...(changed('name') ? { name: words(draft.name) } : {}),
      ...(changed('description') ? { description: words(draft.description) } : {}),
      ...(changed('price') ? { price_minor: price } : {}),
      ...(changed('section') ? { category_id: draft.section === NONE ? null : Number(draft.section) } : {}),
      ...(changed('sellBy') ? { sell_by: draft.sellBy } : {}),
      ...(changed('min') ? { min_quantity: draft.min.trim() || null } : {}),
      ...(changed('max') ? { max_quantity: draft.max.trim() || null } : {}),
      ...(changed('whenOut') ? { when_out: draft.whenOut } : {}),
      ...(changed('rule') ? { pricing_key: draft.rule === NONE ? null : draft.rule } : {}),
      ...(changed('addons') ? { addon_group_ids: draft.addons } : {}),
    };
    setSaving(true);
    setProblem(null);
    try {
      const next = draftOf(await catalogueApi.updateListing(listing.id, body));
      setSaved(next);
      setDraft(next);
      await onSaved();
      addToast(t('catalogue.saved', 'Saved'), 'success');
    } catch (e) {
      setProblem(catalogueErrorText(e));
    } finally {
      setSaving(false);
    }
  };

  // The ones it offers first, in their order, then the rest.
  const groups = [...draft.addons.flatMap((id) => basics.addons.filter((g) => g.id === id)), ...basics.addons.filter((g) => !draft.addons.includes(g.id))];
  const moveAddon = (id: number, by: number) => {
    const next = draft.addons.filter((x) => x !== id);
    next.splice(draft.addons.indexOf(id) + by, 0, id);
    set({ addons: next });
  };
  const rules = basics.settings.pricing_rules;
  const noLimit = t('catalogue.emptyNoLimitIn', 'In {unit}. Empty: no limit', { unit });

  return (
    <div className="min-w-0 space-y-6">
      <Card>
        <CardHeader>
          <CardTitle>{t('catalogue.details.title', 'What customers see')}</CardTitle>
          {(listing.on_hand !== null || has(INVENTORY_READ)) && (
            <CardDescription className="flex flex-wrap gap-x-2">
              {listing.on_hand !== null && <span>{t('catalogue.details.stock', 'In stock: {quantity} {unit}', { quantity: quantityText(listing.on_hand), unit })}</span>}
              {has(INVENTORY_READ) && (
                <Link href={`/inventory/items/${listing.item_id}`} className="font-medium text-link hover:underline">
                  {t('catalogue.details.inventory', 'Stock, units and costs')}
                </Link>
              )}
            </CardDescription>
          )}
        </CardHeader>
        <CardContent className="grid gap-5">
          <ChangedField changed={changed('name')} wasLabel={was(text(saved.name))}>
            <WordsInput id="listing-name" label={labels.name} value={draft.name} onChange={(name) => set({ name })} disabled={!canWrite} />
          </ChangedField>
          <ChangedField changed={changed('description')}>
            <WordsArea id="listing-description" label={labels.description} value={draft.description} onChange={(description) => set({ description })} disabled={!canWrite} />
          </ChangedField>
          <div className="grid gap-5 sm:grid-cols-2">
            <ChangedField changed={changed('price')} wasLabel={was(saved.price)}>
              <PriceInput
                id="listing-price"
                label={draft.sellBy === 'weight' ? t('catalogue.field.priceFor', 'Price for one {unit}', { unit }) : labels.price}
                currency={listing.currency}
                value={draft.price}
                onChange={(price) => set({ price })}
                disabled={!canWrite}
              />
            </ChangedField>
            <ChangedField changed={changed('section')} wasLabel={was(sectionName(saved.section))}>
              <Field id="listing-section" label={labels.section}>
                <FieldSelect
                  id="listing-section"
                  value={draft.section}
                  disabled={!canWrite}
                  onChange={(section) => set({ section })}
                  options={[{ value: NONE, label: sectionName(NONE) }, ...basics.sections.map((s) => ({ value: String(s.id), label: text(s.name) }))]}
                />
              </Field>
            </ChangedField>
            {listing.unit.decimals > 0 && (
              <ChangedField changed={changed('sellBy')}>
                <Field id="listing-sell-by" label={labels.sellBy}>
                  <FieldSelect
                    id="listing-sell-by"
                    value={draft.sellBy}
                    disabled={!canWrite}
                    onChange={(sellBy) => set({ sellBy: sellBy as Draft['sellBy'] })}
                    options={[
                      { value: 'unit', label: t('catalogue.sellBy.unit', 'In whole ones') },
                      { value: 'weight', label: t('catalogue.sellBy.weight', 'By weight or size') },
                    ]}
                  />
                </Field>
              </ChangedField>
            )}
            {(rules.length > 0 || draft.rule !== NONE) && (
              <ChangedField changed={changed('rule')}>
                <Field id="listing-rule" label={labels.rule}>
                  <FieldSelect
                    id="listing-rule"
                    value={draft.rule}
                    disabled={!canWrite}
                    onChange={(rule) => set({ rule })}
                    options={[
                      { value: NONE, label: t('catalogue.priced.plain', 'Price times how many') },
                      ...rules.map((r) => ({ value: r.key, label: text(r.label) })),
                      ...(draft.rule !== NONE && !rules.some((r) => r.key === draft.rule) ? [{ value: draft.rule, label: t('catalogue.priced.off', 'By a plugin that is off') }] : []),
                    ]}
                  />
                </Field>
              </ChangedField>
            )}
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{labels.addons}</CardTitle>
          <CardDescription>{t('catalogue.details.addonsHint', 'What customers choose with it, in this order.')}</CardDescription>
        </CardHeader>
        <CardContent>
          {groups.length === 0 ? (
            <p className="m-0 flex flex-wrap gap-x-2 text-sm text-muted-foreground">
              <span>{t('catalogue.addons.empty', 'No add-ons yet')}</span>
              {canWrite && (
                <Link href="/catalogue?tab=addons" className="font-medium text-link hover:underline">
                  {t('catalogue.addons.first', 'Make the first group')}
                </Link>
              )}
            </p>
          ) : (
            <ul className="divide-y divide-divider" data-testid="listing-addons">
              {groups.map((group) => {
                const at = draft.addons.indexOf(group.id);
                const name = text(group.name);
                return (
                  <li key={group.id} className="flex min-h-12 items-center gap-3 text-sm">
                    <label className="flex min-h-10 min-w-0 flex-1 cursor-pointer items-center gap-3">
                      <Checkbox
                        checked={at >= 0}
                        disabled={!canWrite}
                        onCheckedChange={(on) => set({ addons: on === true ? [...draft.addons, group.id] : draft.addons.filter((x) => x !== group.id) })}
                      />
                      <span className="min-w-0">
                        <span className="text-foreground">{name}</span> <span className="text-muted-foreground">· {choiceRule(group)}</span>
                      </span>
                    </label>
                    {canWrite && at >= 0 && draft.addons.length > 1 && (
                      <span className="flex">
                        <Button variant="ghost" size="icon" disabled={at === 0} aria-label={t('catalogue.moveUp', 'Move {name} up', { name })} onClick={() => moveAddon(group.id, -1)}>
                          <Icon name="arrow-up" />
                        </Button>
                        <Button
                          variant="ghost"
                          size="icon"
                          disabled={at === draft.addons.length - 1}
                          aria-label={t('catalogue.moveDown', 'Move {name} down', { name })}
                          onClick={() => moveAddon(group.id, 1)}
                        >
                          <Icon name="arrow-down" />
                        </Button>
                      </span>
                    )}
                  </li>
                );
              })}
            </ul>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{t('catalogue.details.orders', 'When it is ordered')}</CardTitle>
        </CardHeader>
        <CardContent className="grid gap-5 sm:grid-cols-2">
          <ChangedField changed={changed('min')} wasLabel={was(saved.min)}>
            <Input id="listing-min" dir="ltr" inputMode="decimal" label={labels.min} helperText={noLimit} value={draft.min} disabled={!canWrite} onChange={(e) => set({ min: e.target.value })} />
          </ChangedField>
          <ChangedField changed={changed('max')} wasLabel={was(saved.max)}>
            <Input id="listing-max" dir="ltr" inputMode="decimal" label={labels.max} helperText={noLimit} value={draft.max} disabled={!canWrite} onChange={(e) => set({ max: e.target.value })} />
          </ChangedField>
          <ChangedField changed={changed('whenOut')}>
            <Field id="listing-when-out" label={labels.whenOut}>
              <FieldSelect
                id="listing-when-out"
                value={draft.whenOut}
                disabled={!canWrite}
                onChange={(whenOut) => set({ whenOut: whenOut as Draft['whenOut'] })}
                options={[
                  { value: 'ask', label: t('catalogue.whenOut.ask', 'Ask the customer') },
                  { value: 'similar', label: t('catalogue.whenOut.similar', 'Give something similar') },
                  { value: 'refund', label: t('catalogue.whenOut.refund', 'Give the money back') },
                ]}
              />
            </Field>
          </ChangedField>
        </CardContent>
      </Card>

      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      <SaveBar
        dirty={changes.length > 0}
        summary={t('catalogue.changed', 'Changed: {what}', { what: changes.map((key) => labels[key]).join(t('catalogue.listSeparator', ', ')) })}
        discardLabel={t('catalogue.discard', 'Discard')}
        saveLabel={t('catalogue.save', 'Save changes')}
        saving={saving}
        onDiscard={() => {
          setDraft(saved);
          setProblem(null);
        }}
        onSave={() => void save()}
      />
    </div>
  );
}
