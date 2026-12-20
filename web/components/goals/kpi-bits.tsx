'use client';

/**
 * Small pieces the KPI screens and Home share (WHIT-1511, design section 48
 * §4, §10): a period in words, the verdict, and a number or why there is none.
 */

import { Badge } from '@whity/ui/badge';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useLocalName } from '@/components/crm/deal-bits';
import { kpiText, type Kpi, type KpiValue } from '@/lib/goals/api';

type PeriodValue = Pick<KpiValue, 'period_from' | 'period_to'> & { period_names?: KpiValue['period_names'] };

/** "November 2026", "Q4 2026", "7 Dec – 13 Dec" for a week, or a calendar period's own name ("2026/27 Term 1"). */
export function usePeriodLabel(): (value: PeriodValue, cadence: Kpi['cadence'], short?: boolean) => string {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const localName = useLocalName();
  return (value, cadence, short = false) => {
    if (cadence === 'period' && value.period_names) {
      const name = localName(value.period_names);
      if (name !== '') return name;
    }
    if (cadence === 'quarter') {
      return t('goals.quarter', 'Q{n} {year}', { n: Math.ceil(Number(value.period_from.slice(5, 7)) / 3), year: value.period_from.slice(0, 4) });
    }
    if (cadence === 'month') {
      return dates.calendarLabel(value.period_from, short ? 'month' : 'monthYear') ?? value.period_from;
    }
    const from = dates.calendarLabel(value.period_from, 'dayMonth') ?? value.period_from;
    return short ? from : `${from} – ${dates.calendarLabel(value.period_to, 'dayMonth') ?? value.period_to}`;
  };
}

export function useCadenceLabel(): (cadence: Kpi['cadence'], calendar?: Kpi['period_calendar']) => string {
  const t = useTranslation('admin');
  const localName = useLocalName();
  return (cadence, calendar) => {
    if (cadence === 'period') {
      const name = calendar ? localName(calendar.names, calendar.name ?? '') : '';
      return name !== '' ? t('goals.cadence.periodOf', 'Each period of {calendar}', { calendar: name }) : t('goals.cadence.period', 'Each period');
    }
    return cadence === 'week' ? t('goals.cadence.week', 'Every week') : cadence === 'quarter' ? t('goals.cadence.quarter', 'Every quarter') : t('goals.cadence.month', 'Every month');
  };
}

/** Who a KPI is about: a branch, a unit with the units beneath it, or the whole company; null for the whole company. */
export function useScopeLabel(): (kpi: Pick<Kpi, 'branch' | 'ou'>) => string | null {
  const t = useTranslation('admin');
  return (kpi) => {
    if (kpi.ou) return kpi.ou.name ? t('goals.ouAndBelow', '{unit} and the units in it', { unit: kpi.ou.name }) : t('goals.ouGone', 'a unit that was deleted');
    if (kpi.branch) return kpi.branch.name ?? t('goals.branchGone', 'a branch that was deleted');
    return null;
  };
}

const VERDICT_TONE = { reached: 'success', missed: 'destructive', not_yet: 'info', not_counted: 'outline', no_target: 'outline' } as const;

export function VerdictBadge({ verdict }: { verdict: Kpi['verdict'] }) {
  const t = useTranslation('admin');
  const label = {
    reached: t('goals.verdict.reached', 'Target reached'),
    missed: t('goals.verdict.missed', 'Target missed'),
    not_yet: t('goals.verdict.notYet', 'Not there yet'),
    not_counted: t('goals.verdict.notCounted', 'Not counted yet'),
    no_target: t('goals.verdict.noTarget', 'No target'),
  }[verdict];
  return (
    <Badge variant={VERDICT_TONE[verdict]} data-testid="kpi-verdict" data-verdict={verdict}>
      {label}
    </Badge>
  );
}

/** The amount itself, isolated so it never flips in Arabic. */
export function KpiNumber({ value, kpi, className }: { value: string; kpi: Pick<Kpi, 'unit' | 'currency'>; className?: string }) {
  return (
    <bdi dir="ltr" className={`font-mono tabular-nums whitespace-nowrap ${className ?? ''}`}>
      {kpiText(value, kpi.unit, kpi.currency)}
    </bdi>
  );
}

/** A period's number, or in words why there is none to show. */
export function KpiAmount({ value, kpi, className }: { value: KpiValue | null | undefined; kpi: Kpi; className?: string }) {
  const t = useTranslation('admin');
  if (!value) return <span className="text-sm text-muted-foreground">{t('goals.notCounted', 'Not counted yet')}</span>;
  if (value.value === null || value.value === undefined) return <span className="text-sm text-muted-foreground">{t('goals.hidden', 'Number hidden')}</span>;
  return <KpiNumber value={value.value} kpi={kpi} className={className} />;
}
