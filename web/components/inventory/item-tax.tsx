/**
 * The sales tax of an item (WHIT-2334): one of the workspace's own rates, No tax
 * (zero-rated, which a tax return counts apart from exempt) or Not set. An item
 * can hold a category no rate has any more: it stays until somebody chooses another.
 */

import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { nameIn, type InventoryTaxRate } from '@/lib/inventory/api';
import { percentText } from '@/lib/sales/api';

/** What the server keeps for No tax. */
export const NO_TAX = 'zero';

// A category is letters, digits and underscores, so these can't be one.
const NOT_SET = ':not-set';
const AS_STORED = ':as-stored';

const rateOf = (rates: InventoryTaxRate[] | null, category: string) => rates?.find((r) => r.category === category.trim().toLowerCase());
const isNoTax = (rates: InventoryTaxRate[] | null, category: string) =>
  category.trim().toLowerCase() === NO_TAX && (rateOf(rates, NO_TAX)?.rate_bp ?? 0) === 0;

function RateText({ rate }: { rate: InventoryTaxRate }) {
  const language = useLanguageCode();
  const name = nameIn(rate.names, rate.name, language);
  const percent = `${percentText(rate.rate_bp)}%`;
  return (
    <span>
      <bdi>{name}</bdi>
      {!name.includes(percent) && (
        <>
          {' · '}
          <bdi dir="ltr">{percent}</bdi>
        </>
      )}
    </span>
  );
}

/** An item's tax in words; `rates` is null while they are not known. */
export function ItemTaxText({ category, rates }: { category: string; rates: InventoryTaxRate[] | null }) {
  const t = useTranslation('admin');
  if (category.trim() === '') return <>{t('inventory.tax.notSet', 'Not set')}</>;
  if (isNoTax(rates, category)) return <>{t('inventory.tax.none', 'No tax')}</>;
  const rate = rateOf(rates, category);
  if (rate) return <RateText rate={rate} />;
  if (rates === null || rates.length === 0) return <bdi>{category}</bdi>;
  return (
    <span>
      <bdi>{category}</bdi> ({t('inventory.tax.notHere', 'not one of your rates')})
    </span>
  );
}

export function ItemTaxField({
  stored,
  value,
  onChange,
  rates,
  failed,
}: {
  /** What the item holds now, offered as long as the form is open. */
  stored: string;
  value: string;
  onChange: (category: string) => void;
  rates: InventoryTaxRate[] | null;
  failed: boolean;
}) {
  const t = useTranslation('admin');
  const choices = (rates ?? []).filter((r) => !isNoTax(rates, r.category));
  const choiceOf = (category: string): string => {
    if (category.trim() === '') return NOT_SET;
    if (isNoTax(rates, category)) return NO_TAX;
    return rateOf(rates, category)?.category ?? AS_STORED;
  };
  const standard = rateOf(rates, 'standard');

  const hint = () => {
    if (failed) return t('inventory.tax.failed', 'The tax rates could not be loaded. The item keeps its tax unless you choose another.');
    if (rates === null) return null;
    if (rates.length === 0) return t('inventory.tax.noRates', 'There are no sales tax rates here yet. They appear once the books are set up under Money.');
    if (value.trim() === '' && standard) {
      return t('inventory.tax.notSetHint', 'Quotes and orders get no tax, but an invoice you write directly uses the standard rate, {rate}%.', { rate: percentText(standard.rate_bp) });
    }
    return rateOf(rates, value) ? null : t('inventory.tax.noMatch', 'Quotes and orders get no tax, and an invoice you write directly asks you to choose one.');
  };
  const about = hint();

  return (
    <div className="space-y-1.5">
      <label className="text-sm font-medium" htmlFor="item-tax">
        {t('inventory.field.tax', 'Tax')}
      </label>
      <Select value={choiceOf(value)} onValueChange={(v) => onChange(v === NOT_SET ? '' : v === AS_STORED ? stored : v)}>
        <SelectTrigger id="item-tax" className="w-full" aria-describedby="item-tax-hint">
          <SelectValue />
        </SelectTrigger>
        <SelectContent>
          <SelectItem value={NOT_SET}>{t('inventory.tax.notSet', 'Not set')}</SelectItem>
          {choices.map((rate) => (
            <SelectItem key={rate.category} value={rate.category}>
              <RateText rate={rate} />
            </SelectItem>
          ))}
          {(rateOf(rates, NO_TAX)?.rate_bp ?? 0) === 0 && <SelectItem value={NO_TAX}>{t('inventory.tax.none', 'No tax')}</SelectItem>}
          {choiceOf(stored) === AS_STORED && (
            <SelectItem value={AS_STORED}>
              <ItemTaxText category={stored} rates={rates} />
            </SelectItem>
          )}
        </SelectContent>
      </Select>
      <div id="item-tax-hint" className="space-y-1 text-xs text-muted-foreground">
        {about && <p data-testid="item-tax-about">{about}</p>}
        <p>{t('inventory.tax.savedStay', 'Changing it never touches quotes, orders or invoices already saved.')}</p>
      </div>
    </div>
  );
}
