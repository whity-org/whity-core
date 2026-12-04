'use client';

/** The menu's form fields: words in two languages, and a price. */

import { Field } from './bits';
import { BilingualInput, type BilingualValue } from '@whity/ui/bilingual-input';
import { MoneyInput } from '@whity/ui/money/money-input';
import { currencyExponent, parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';

/** One line in Arabic and English. */
export function WordsInput(props: { id: string; label: string; hint?: string; value: BilingualValue; onChange: (v: BilingualValue) => void; disabled?: boolean }) {
  const tc = useTranslation('common');
  return (
    <BilingualInput
      id={props.id}
      label={props.label}
      description={props.hint}
      value={props.value}
      onChange={props.onChange}
      disabled={props.disabled}
      arLabel={tc('localizedName.arabic', 'Arabic')}
      enLabel={tc('localizedName.english', 'English')}
      presentLabel={tc('localizedName.set', 'Set')}
      emptyLabel={tc('localizedName.empty', 'Empty')}
    />
  );
}

/** A few lines in Arabic and English. */
export function WordsArea({ id, label, value, onChange, disabled }: { id: string; label: string; value: BilingualValue; onChange: (v: BilingualValue) => void; disabled?: boolean }) {
  const t = useTranslation('admin');
  const box = (code: 'ar' | 'en', title: string) => (
    <Field id={`${id}-${code}`} label={title}>
      <Textarea
        id={`${id}-${code}`}
        rows={3}
        maxLength={2000}
        lang={code}
        dir={code === 'ar' ? 'rtl' : 'ltr'}
        value={value[code] ?? ''}
        disabled={disabled}
        onChange={(e) => onChange({ ...value, [code]: e.target.value })}
        className="md:text-sm"
      />
    </Field>
  );
  return (
    <div className="grid gap-3 sm:grid-cols-2">
      {box('ar', t('catalogue.field.inArabic', '{field} in Arabic', { field: label }))}
      {box('en', t('catalogue.field.inEnglish', '{field} in English', { field: label }))}
    </div>
  );
}

/** A price: what is typed, in normal units; {@link minorOf} reads it. */
export function PriceInput({ id, label, hint, currency, value, onChange, disabled }: { id: string; label: string; hint?: string; currency: string; value: string; onChange: (v: string) => void; disabled?: boolean }) {
  const t = useTranslation('admin');
  return (
    <Field id={id} label={label} hint={hint}>
      <MoneyInput
        id={id}
        currency={currency}
        value={value}
        onValueChange={onChange}
        disabled={disabled}
        aria-describedby={hint ? `${id}-hint` : undefined}
        tooManyDecimalsLabel={(decimals, code) => t('catalogue.tooManyDecimals', '{currency} has {count} decimals. Use up to {count}.', { currency: code, count: decimals })}
      />
    </Field>
  );
}

/** The smallest units in what was typed; null when it is empty, undefined when it isn't a price. */
export function minorOf(value: string, currency: string): number | null | undefined {
  if (value.trim() === '') return null;
  if ((value.split('.')[1] ?? '').length > currencyExponent(currency)) return undefined;
  try {
    const minor = parseMoney(value, currency);
    return !Number.isSafeInteger(minor) || minor < 0 ? undefined : minor;
  } catch {
    return undefined;
  }
}

export const priceText = (minor: number | null | undefined, currency: string): string => (minor === null || minor === undefined ? '' : toDecimalString(minor, currency));

/** A whole number typed in a field: null when empty, undefined when it isn't one. */
export function wholeOf(value: string, min = 0): number | null | undefined {
  const text = value.trim();
  if (text === '') return null;
  const n = Number(text);
  return /^[0-9]{1,9}$/.test(text) && n >= min ? n : undefined;
}
