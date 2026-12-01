'use client';

/**
 * Pieces Sales › Reports and the dashboard card share (WHIT-1460, design
 * section 42 §9): amounts one line per currency (never added across
 * currencies, CU.1), a figure tile with its trend in words, and an inline bar
 * drawn from the tokens. Bars measure counts, rates or days, never money, so
 * two currencies are never put on one scale.
 */

import type { ReactNode } from 'react';
import { Card, CardContent } from '@whity/ui/card';
import { Money } from '@whity/ui/money/money';
import { useTranslation } from '@whity/features/i18n';
import type { MoneyLine } from '@/lib/crm/reports';

/** Amounts, one per currency; "–" when there are none. */
export function MoneyLines({ lines, field = 'value_minor' }: { lines: MoneyLine[] | undefined; field?: keyof MoneyLine }) {
  const shown = (lines ?? []).filter((l) => typeof l[field] === 'number');
  if (shown.length === 0) {
    return <span className="text-muted-foreground">–</span>;
  }
  return (
    <span className="flex flex-col gap-0.5">
      {shown.map((l) => (
        <Money key={l.currency} minor={l[field] as number} currency={l.currency} />
      ))}
    </span>
  );
}

/** One figure, with a line under it (usually the trend). */
export function Tile({ id, label, children, hint }: { id: string; label: string; children: ReactNode; hint?: string }) {
  return (
    <Card data-testid={`report-tile-${id}`}>
      <CardContent className="space-y-1 pt-6">
        <p className="text-sm text-muted-foreground">{label}</p>
        <div className="text-2xl font-semibold tabular-nums text-foreground">{children}</div>
        {hint && <p className="text-sm text-muted-foreground">{hint}</p>}
      </CardContent>
    </Card>
  );
}

/** A number with its bar: `share` from 0 to 1 of the widest in the table. */
export function BarCell({ text, share }: { text: string; share: number }) {
  return (
    <div className="flex min-w-40 items-center gap-2">
      <span className="w-14 shrink-0 text-end tabular-nums" dir="ltr">
        {text}
      </span>
      <span className="h-2 flex-1 rounded-full bg-muted" aria-hidden>
        <span className="block h-2 rounded-full bg-primary" style={{ width: `${Math.round(Math.max(0, Math.min(1, share)) * 100)}%` }} />
      </span>
    </div>
  );
}

/** The trend against the period before, in words. */
export function useReportTrend() {
  const t = useTranslation('admin');
  return {
    /** A count: "Up 3 on the period before". */
    count: (now: number | null | undefined, before: number | null | undefined): string => {
      if (now === null || now === undefined || before === null || before === undefined) return t('reports.trend.none', 'Nothing to compare with yet');
      const d = now - before;
      if (d === 0) return t('reports.trend.same', 'Same as the period before');
      return d > 0 ? t('reports.trend.upBy', 'Up {n} on the period before', { n: d }) : t('reports.trend.downBy', 'Down {n} on the period before', { n: -d });
    },
    /** A rate from 0 to 1: "Up 4.5 points on the period before". */
    rate: (now: number | null | undefined, before: number | null | undefined): string => {
      if (now === null || now === undefined || before === null || before === undefined) return t('reports.trend.none', 'Nothing to compare with yet');
      const points = Math.round((now - before) * 1000) / 10;
      if (points === 0) return t('reports.trend.same', 'Same as the period before');
      return points > 0
        ? t('reports.trend.upPoints', 'Up {points} points on the period before', { points: points.toFixed(1) })
        : t('reports.trend.downPoints', 'Down {points} points on the period before', { points: Math.abs(points).toFixed(1) });
    },
    /** Days: "2.5 days faster than the period before". */
    days: (now: number | null | undefined, before: number | null | undefined): string => {
      if (now === null || now === undefined || before === null || before === undefined) return t('reports.trend.none', 'Nothing to compare with yet');
      const d = Math.round((now - before) * 10) / 10;
      if (d === 0) return t('reports.trend.same', 'Same as the period before');
      return d < 0
        ? t('reports.trend.faster', '{days} days faster than the period before', { days: Math.abs(d).toFixed(1) })
        : t('reports.trend.slower', '{days} days slower than the period before', { days: d.toFixed(1) });
    },
  };
}
