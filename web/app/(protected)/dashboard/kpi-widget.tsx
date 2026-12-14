'use client';

/**
 * A KPI on Home (WHIT-1511, design section 48 §10): the last full period's
 * number, the target and whether it was reached. Only KPIs whose number the
 * person sees are offered, and the server asks again each time.
 */

import { useEffect } from 'react';
import { KpiAmount, KpiNumber, VerdictBadge, usePeriodLabel } from '@/components/goals/kpi-bits';
import { useFetch } from '@/hooks/useFetch';
import { KpiRequestError, kpisApi } from '@/lib/goals/api';
import { isForbiddenError } from '@/lib/forbidden';
import { Skeleton } from '@whity/ui/skeleton';
import { useTranslation } from '@whity/features/i18n';
import { CalmEmpty } from './app-widget';

export function KpiWidgetBody({ id, onDenied }: { id: number; onDenied: () => void }) {
  const t = useTranslation('admin');
  const period = usePeriodLabel();
  const { data, loading, error, refetch } = useFetch(async () => {
    try {
      return { kpi: await kpisApi.get(id) };
    } catch (e) {
      if (isForbiddenError(e) || (e instanceof KpiRequestError && e.status === 404)) return { kpi: null };
      throw e;
    }
  }, [id]);
  const denied = data !== null && (data.kpi === null || !data.kpi.number_visible);
  useEffect(() => {
    if (denied) onDenied();
  }, [denied, onDenied]);

  if (denied) return null;
  if (loading && data === null) return <Skeleton className="h-16 w-full" />;
  if (error !== null || !data?.kpi) return <CalmEmpty onRetry={() => void refetch()} />;

  const kpi = data.kpi;
  const value = kpi.last_complete ?? kpi.latest;
  const label = value ? period(value, kpi.cadence) : null;
  return (
    <div className="grid gap-2" data-slot="kpi-widget">
      <p className="flex flex-wrap items-baseline gap-x-2">
        <KpiAmount value={value} kpi={kpi} className="text-2xl font-semibold" />
        {value && label && <span className="text-sm text-muted-foreground">{value.running ? t('goals.soFar', '{period}, so far', { period: label }) : label}</span>}
      </p>
      <p className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
        <VerdictBadge verdict={kpi.verdict} />
        {kpi.target?.value && (
          <span>
            {t('goals.col.target', 'Target')} <KpiNumber value={kpi.target.value} kpi={kpi} />
          </span>
        )}
      </p>
    </div>
  );
}
