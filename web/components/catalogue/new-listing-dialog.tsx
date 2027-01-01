'use client';

/**
 * Adding something to the menu: an item the workspace already keeps in its
 * inventory, or a new one with a name and a price. Everything else is on the
 * item's own page, which opens next.
 */

import { useEffect, useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FieldSelect } from '@/components/field-select';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { catalogueApi, type Listing, type ListingRequest, type Section } from '@/lib/catalogue/api';
import { INVENTORY_READ, INVENTORY_WRITE, inventoryApi, nameIn, type InventoryItem } from '@/lib/inventory/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import type { BilingualValue } from '@whity/ui/bilingual-input';
import { Button } from '@whity/ui/button';
import { cleanLocalizedText } from '@whity/ui/localized-text';
import { Money } from '@whity/ui/money/money';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { SearchField } from '@whity/ui/search-field';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { Field, useText } from './bits';
import { PriceInput, WordsInput, minorOf, priceText } from './fields';
import { useCatalogueErrorText } from './use-catalogue-refusal';

const NO_SECTION = 'none';

export function NewListingDialog({
  sections,
  currency,
  section,
  onClose,
  onSaved,
}: {
  sections: Section[];
  currency: string;
  /** The section the list shows now, chosen already. */
  section: number | null;
  onClose: () => void;
  onSaved: (listing: Listing) => void;
}) {
  const t = useTranslation('admin');
  const catalogueErrorText = useCatalogueErrorText();
  const text = useText();
  const language = useLanguageCode();
  const { has } = useCapabilities();
  const canPick = has(INVENTORY_READ);
  const canMake = has(INVENTORY_WRITE);
  const [from, setFrom] = useState<'new' | 'inventory'>(canMake ? 'new' : 'inventory');
  const [name, setName] = useState<BilingualValue>({});
  const [price, setPrice] = useState('');
  const [chosenSection, setChosenSection] = useState(section === null ? NO_SECTION : String(section));
  const [search, setSearch] = useState('');
  const [query, setQuery] = useState('');
  const [item, setItem] = useState<InventoryItem | null>(null);
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  useEffect(() => {
    const id = setTimeout(() => setQuery(search.trim()), 300);
    return () => clearTimeout(id);
  }, [search]);
  const items = useFetch(() => (from === 'inventory' && canPick ? inventoryApi.items({ q: query, perPage: 8 }) : Promise.resolve(null)), [from, query, canPick]);

  const save = async () => {
    const minor = minorOf(price, currency);
    const body: ListingRequest = { category_id: chosenSection === NO_SECTION ? null : Number(chosenSection) };
    if (from === 'new') {
      const words = cleanLocalizedText(name);
      if (Object.keys(words).length === 0) return setProblem(t('catalogue.error.name', 'Give it a name.'));
      body.name = words;
    } else {
      if (item === null) return setProblem(t('catalogue.error.item', 'Choose an item.'));
      body.item_id = item.id;
    }
    if (minor === undefined || (minor === null && (from === 'new' || item?.sale_price_minor == null || item?.currency !== currency))) {
      return setProblem(t('catalogue.error.price', 'Give it a price, such as 3.50.'));
    }
    if (minor !== null) body.price_minor = minor;
    setSaving(true);
    setProblem(null);
    try {
      onSaved(await catalogueApi.createListing(body));
    } catch (e) {
      setProblem(catalogueErrorText(e));
      setSaving(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl" data-testid="listing-new-dialog">
        <DialogHeader>
          <DialogTitle>{t('catalogue.new.title', 'Add to the menu')}</DialogTitle>
          <DialogDescription>{t('catalogue.new.hint', 'It starts as a draft. Add photos and add-ons on the next page, then put it on sale.')}</DialogDescription>
        </DialogHeader>
        <form
          className="grid gap-4"
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          {canPick && canMake && (
            <RadioGroup value={from} onValueChange={(v) => setFrom(v as 'new' | 'inventory')} className="grid gap-1 sm:grid-cols-2" aria-label={t('catalogue.new.from', 'What to add')}>
              <label htmlFor="listing-from-new" className="flex min-h-10 cursor-pointer items-center gap-2 text-sm">
                <RadioGroupItem id="listing-from-new" value="new" />
                {t('catalogue.new.fromNew', 'Something new')}
              </label>
              <label htmlFor="listing-from-inventory" className="flex min-h-10 cursor-pointer items-center gap-2 text-sm">
                <RadioGroupItem id="listing-from-inventory" value="inventory" />
                {t('catalogue.new.fromInventory', 'From your inventory')}
              </label>
            </RadioGroup>
          )}
          {from === 'new' ? (
            <WordsInput id="listing-name" label={t('catalogue.field.name', 'Name')} value={name} onChange={setName} />
          ) : (
            <div className="grid gap-2">
              <SearchField
                value={search}
                onValueChange={setSearch}
                label={t('catalogue.new.search', 'Search your inventory')}
                clearLabel={t('catalogue.clearSearch', 'Clear the search')}
                placeholder={t('catalogue.new.search', 'Search your inventory')}
                onKeyDown={(e) => {
                  if (e.key === 'Enter') e.preventDefault();
                }}
              />
              <ul className="max-h-56 divide-y divide-divider overflow-y-auto rounded-control border border-border" aria-label={t('catalogue.new.items', 'Items')}>
                {(items.data?.data ?? []).map((row) => (
                  <li key={row.id}>
                    <button
                      type="button"
                      aria-pressed={item?.id === row.id}
                      onClick={() => {
                        setItem(row);
                        if (row.sale_price_minor != null && row.currency === currency) setPrice(priceText(row.sale_price_minor, currency));
                      }}
                      className="flex min-h-12 w-full items-center justify-between gap-3 px-3 py-2 text-start text-sm outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring/30 aria-pressed:bg-primary-tint aria-pressed:text-primary-tint-foreground"
                    >
                      <span className="min-w-0 truncate">{nameIn(row.names, row.name, language)}</span>
                      {row.sale_price_minor != null && row.currency && <Money minor={row.sale_price_minor} currency={row.currency} />}
                    </button>
                  </li>
                ))}
                {items.data && items.data.data.length === 0 && <li className="p-3 text-sm text-muted-foreground">{t('catalogue.new.none', 'Nothing like that in your inventory.')}</li>}
                {items.error && <li className="p-3 text-sm text-error-text">{t('catalogue.new.itemsFailed', 'Your inventory could not be loaded.')}</li>}
              </ul>
            </div>
          )}
          <div className="grid gap-4 sm:grid-cols-2">
            <PriceInput id="listing-price" label={t('catalogue.field.price', 'Price')} currency={currency} value={price} onChange={setPrice} />
            <Field id="listing-section" label={t('catalogue.field.section', 'Section')}>
              <FieldSelect
                id="listing-section"
                value={chosenSection}
                onChange={setChosenSection}
                options={[{ value: NO_SECTION, label: t('catalogue.noSection', 'No section') }, ...sections.map((s) => ({ value: String(s.id), label: text(s.name) }))]}
              />
            </Field>
          </div>
          {problem && (
            <Alert variant="destructive">
              <AlertDescription>{problem}</AlertDescription>
            </Alert>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose} disabled={saving}>
              {t('action.cancel', 'Cancel')}
            </Button>
            <Button type="submit" loading={saving} data-testid="listing-create">
              {t('catalogue.new.add', 'Add')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
