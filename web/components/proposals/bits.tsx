'use client';

/**
 * Small pieces the proposal settings share (WHIT-1476, design section 44 §4,
 * §9): the bilingual field, the settings' own tabs, and what an option costs
 * in words.
 */

import Link from 'next/link';
import { Input } from '@/components/ui/input';
import { useCapabilities } from '@/hooks/useCapabilities';
import { DEALS_MANAGE } from '@/lib/crm/api';
import { PROPOSALS_READ, hoursText, type Bilingual, type PriceUnit, type ProposalOptionVersion } from '@/lib/proposals/api';
import { Money } from '@whity/ui/money/money';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';

/** One text in English and Arabic, side by side, each in its own direction. */
export function BilingualField({
  id,
  label,
  hint,
  value,
  onChange,
  rows,
  maxLength,
  disabled = false,
}: {
  id: string;
  label: string;
  hint?: string;
  value: Bilingual;
  onChange: (value: Bilingual) => void;
  /** A text area of this many rows; one line when left out. */
  rows?: number;
  maxLength: number;
  disabled?: boolean;
}) {
  const t = useTranslation('admin');
  const languages = [
    { code: 'en', dir: 'ltr', name: t('proposals.field.english', 'English') },
    { code: 'ar', dir: 'rtl', name: t('proposals.field.arabic', 'Arabic') },
  ] as const;

  return (
    <fieldset className="space-y-1.5" disabled={disabled}>
      <legend className="text-xs font-semibold">{label}</legend>
      {hint && <p className="text-sm text-muted-foreground">{hint}</p>}
      <div className="grid gap-3 sm:grid-cols-2">
        {languages.map(({ code, dir, name }) => {
          const field = {
            id: `${id}-${code}`,
            dir,
            lang: code,
            maxLength,
            disabled,
            value: value[code] ?? '',
            'aria-label': `${label}, ${name}`,
            placeholder: name,
            onChange: (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => onChange({ ...value, [code]: e.target.value }),
          };
          return rows ? <Textarea key={code} rows={rows} {...field} /> : <Input key={code} {...field} />;
        })}
      </div>
    </fieldset>
  );
}

export type SalesSettingsPart = 'pipelines' | 'catalog' | 'prices';

/** Sales › Settings' parts: pipelines, the proposal catalog and the price book, each by its own permission. */
export function SalesSettingsNav({ current }: { current: SalesSettingsPart }) {
  const t = useTranslation('admin');
  const { has } = useCapabilities();
  const parts = [
    { id: 'pipelines', href: '/sales/settings', permission: DEALS_MANAGE, label: t('sales.settings.pipelines', 'Pipelines') },
    { id: 'catalog', href: '/sales/settings/catalog', permission: PROPOSALS_READ, label: t('sales.settings.catalog', 'Proposal catalog') },
    { id: 'prices', href: '/sales/settings/prices', permission: PROPOSALS_READ, label: t('sales.settings.prices', 'Price book') },
  ].filter((part) => has(part.permission) || part.id === current);
  if (parts.length < 2) return null;

  return (
    <nav aria-label={t('sales.settings.parts', 'Sales settings')} className="flex flex-wrap gap-2" data-testid="sales-settings-nav">
      {parts.map((part) => (
        <Link
          key={part.id}
          href={part.href}
          aria-current={part.id === current ? 'page' : undefined}
          className={`inline-flex min-h-10 items-center rounded-md border px-4 text-sm font-medium ${
            part.id === current ? 'border-primary text-primary' : 'border-border text-muted-foreground hover:text-foreground'
          }`}
        >
          {part.label}
        </Link>
      ))}
    </nav>
  );
}

/** "30 hours", or its fixed price. */
export function OptionCost({ version, currency }: { version: ProposalOptionVersion; currency: string }) {
  const t = useTranslation('admin');
  if (version.pricing === 'fixed') {
    return version.fixed_price_minor == null ? (
      <span className="text-muted-foreground">{t('proposals.option.noPrice', 'No price yet')}</span>
    ) : (
      <Money minor={version.fixed_price_minor} currency={currency} />
    );
  }
  return version.default_minutes > 0 ? (
    <span>
      <bdi dir="ltr" className="font-mono">
        {hoursText(version.default_minutes)}
      </bdi>{' '}
      {t('proposals.option.hours', 'hours')}
    </span>
  ) : (
    <span className="text-muted-foreground">{t('proposals.option.noHours', 'No hours yet')}</span>
  );
}

/** What a price is for, in words: "a month", "for 1,000". */
export function useUnitLabel(): (unit: string) => string {
  const t = useTranslation('admin');
  const labels: Record<PriceUnit, string> = {
    month: t('proposals.unit.month', 'a month'),
    year: t('proposals.unit.year', 'a year'),
    once: t('proposals.unit.once', 'once'),
    per_1000: t('proposals.unit.per1000', 'for 1,000'),
    per_unit: t('proposals.unit.perUnit', 'each'),
  };
  return (unit) => labels[unit as PriceUnit] ?? unit;
}
