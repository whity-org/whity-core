'use client';

/**
 * Money in and out by month (WHIT-2146): two columns a month and what they
 * stand for in words. From 640px each column has its amount above it, and the
 * full amounts open as a list; a phone shows that list under the columns,
 * because six months of figures do not fit above them. A screen reader always
 * reads the list and never the columns. Time runs left to right in both
 * languages (2.1b); the title, legend and list follow the page.
 */

import { useId, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Card } from '@whity/ui/card';
import { currencyExponent, moneyText } from '@whity/ui/money/currency';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import type { Overview } from '@/lib/accounting/api';

/** "4.9K" above a column; the exact amount is in the list. */
export function shortAmount(minor: number, currency: string): string {
  const major = Math.abs(minor) / 10 ** currencyExponent(currency);
  // One digit before the K or M leaves room for one after it.
  const lead = major < 1 ? 0 : Math.floor(Math.log10(major)) % 3;
  return new Intl.NumberFormat('en', major < 1000 ? { maximumFractionDigits: 0 } : { notation: 'compact', maximumSignificantDigits: lead === 0 ? 2 : 3 }).format(major);
}

const IN = 'bg-primary';
const OUT = 'bg-muted-foreground';

export function CashColumns({ months, currency }: { months: Overview['cash_flow']; currency: string }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const [open, setOpen] = useState(false);
  const listId = useId();
  const peak = Math.max(1, ...months.map((m) => Math.max(m.in_minor, m.out_minor)));
  const name = (from: string, style: 'month' | 'monthShort') => dates.calendarLabel(`${from}T12:00:00Z`, style) ?? '';
  const last = months.length - 1;

  return (
    <Card className="gap-4 p-5 text-sm" data-testid="cash-chart">
      <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
        <h2 className="text-base font-semibold">{t('money.overview.inOut', 'Money in and out')}</h2>
        <p className="m-0 flex gap-4 text-sm text-muted-foreground">
          <Key fill={IN} label={t('money.overview.in', 'In')} />
          <Key fill={OUT} label={t('money.overview.out', 'Out')} />
        </p>
      </div>

      <div dir="ltr" aria-hidden className="mt-auto" data-testid="cash-columns">
        <div className="flex h-40 items-end border-b border-input sm:h-56">
          {months.map((m) => (
            <div key={m.month} className="flex h-full min-w-0 flex-1 items-end justify-center gap-1 sm:gap-0">
              <Column minor={m.in_minor} peak={peak} fill={IN} currency={currency} />
              <Column minor={m.out_minor} peak={peak} fill={OUT} currency={currency} />
            </div>
          ))}
        </div>
        <div className="flex pt-2">
          {months.map((m, i) => (
            <span key={m.month} className={`min-w-0 flex-1 px-0.5 text-center text-xs sm:text-sm ${i === last ? 'font-semibold text-foreground' : 'text-muted-foreground'}`}>
              {name(m.from, 'monthShort')}
            </span>
          ))}
        </div>
      </div>

      <Button variant="ghost" size="sm" className="-ms-3 self-start max-sm:hidden" aria-expanded={open} aria-controls={listId} onClick={() => setOpen(!open)} data-testid="cash-amounts-toggle">
        {open ? t('money.overview.hideAmounts', 'Hide the full amounts') : t('money.overview.showAmounts', 'Show the full amounts')}
      </Button>
      <ul id={listId} className={`m-0 list-none divide-y divide-divider border-t border-divider p-0 ${open ? '' : 'sm:sr-only'}`} data-testid="cash-amounts">
        {months.map((m) => (
          <li key={m.month} className="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 py-2.5">
            <span className="w-28 font-medium max-sm:w-full">{name(m.from, 'month')}</span>
            <span>
              <span className="me-1.5 text-muted-foreground">{t('money.overview.in', 'In')}</span>
              <Money minor={m.in_minor} currency={currency} />
            </span>
            <span>
              <span className="me-1.5 text-muted-foreground">{t('money.overview.out', 'Out')}</span>
              <Money minor={m.out_minor} currency={currency} />
            </span>
          </li>
        ))}
      </ul>
    </Card>
  );
}

function Key({ fill, label }: { fill: string; label: string }) {
  return (
    <span className="inline-flex items-center gap-1.5">
      <span className={`size-3 rounded-sm ${fill}`} aria-hidden />
      {label}
    </span>
  );
}

function Column({ minor, peak, fill, currency }: { minor: number; peak: number; fill: string; currency: string }) {
  const share = Math.max(0, Math.min(1, minor / peak));
  return (
    <span className="flex h-full min-w-0 max-w-11 flex-col items-center justify-end sm:flex-1" title={moneyText(minor, currency)}>
      <span className="pb-1 text-xs whitespace-nowrap tabular-nums text-foreground max-sm:hidden">{shortAmount(minor, currency)}</span>
      {/* A month with a little money still shows; one with none has no column. */}
      <span className={`block w-3.5 shrink-0 rounded-t-sm sm:w-6 ${fill}`} style={{ height: minor > 0 ? `max(2px, ${(share * 85).toFixed(1)}%)` : 0 }} />
    </span>
  );
}
