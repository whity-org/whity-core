'use client';

/**
 * /goals/kpis, Work › Goals › KPIs (WHIT-1511, design section 48 §10): the
 * numbers the company watches. Moved under Goals' tabs with WHIT-1512. Each row says the last full period's number, this period so
 * far, the target and the verdict; a number the person may not see says so in
 * words and keeps its verdict. Section 21's list page until the brand team's
 * card arrives; on a phone each KPI is a row to tap.
 */

import { useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { KpiAmount, KpiNumber, VerdictBadge, useCadenceLabel, usePeriodLabel, useScopeLabel } from '@/components/goals/kpi-bits';
import { GoalsTabs } from '@/components/goals/goal-bits';
import { NewKpiDialog } from '@/components/goals/kpi-dialogs';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { GOALS_READ, kpisApi, type Kpi } from '@/lib/goals/api';
import { Button } from '@whity/ui/button';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

export default function KpisPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const localName = useLocalName();
  const { has, loading: accessLoading } = useCapabilities();
  const [archived, setArchived] = useState(false);
  const [adding, setAdding] = useState(false);
  const { data, loading, error, forbidden, refetch } = useFetch(() => kpisApi.list(archived), [archived]);

  if (!accessLoading && !has(GOALS_READ)) {
    return <NoAccess area={t('goals.area', 'goals and KPIs')} permission={GOALS_READ} />;
  }

  const kpis = data?.data ?? [];
  const canCreate = data?.can.create ?? false;
  const add = (
    <Button onClick={() => setAdding(true)} data-testid="kpi-add">
      <Icon name="plus" />
      {t('goals.new', 'Add KPI')}
    </Button>
  );

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('goals.title', 'Goals')}
        description={t('goals.kpis.description', 'The numbers the company watches, what they should reach, and whether they did.')}
        action={
          <>
            {(canCreate || archived) && (
              <Button variant="outline" onClick={() => setArchived((a) => !a)} aria-pressed={archived}>
                {archived ? t('goals.showCurrent', 'Show current') : t('goals.showArchived', 'Show archived')}
              </Button>
            )}
            {canCreate && !archived && kpis.length > 0 && add}
          </>
        }
      />
      <GoalsTabs />

      {error ? (
        <LoadProblem forbidden={forbidden} message={t('goals.error.list', 'The KPIs could not be loaded.')} onRetry={() => void refetch()} area={t('goals.area', 'goals and KPIs')} />
      ) : loading && data === null ? (
        <div className="h-64 animate-pulse rounded-lg bg-muted" aria-busy="true" />
      ) : kpis.length === 0 ? (
        archived ? (
          <EmptyState title={t('goals.empty.archived', 'Nothing is archived')} />
        ) : (
          <EmptyState
            title={t('goals.empty.title', 'No KPIs yet')}
            description={
              canCreate
                ? t('goals.empty.manager', 'Start with one number that matters, such as what you invoiced each month. {product} can count it from your own records.')
                : t('goals.empty.reader', 'The people who run this workspace add the numbers to watch. They appear here.')
            }
            action={canCreate ? add : undefined}
          />
        )
      ) : (
        <>
          <div className="hidden overflow-x-auto rounded-lg border sm:block">
            <table className="w-full text-sm" data-testid="kpi-table">
              <thead>
                <tr className="border-b bg-muted/40 [&>th]:h-12 [&>th]:px-3 [&>th]:font-medium">
                  <th className="text-start">{t('goals.col.name', 'KPI')}</th>
                  <th className="text-end">{t('goals.col.last', 'Last full period')}</th>
                  <th className="text-end">{t('goals.col.running', 'So far')}</th>
                  <th className="text-end">{t('goals.col.target', 'Target')}</th>
                  <th className="text-start">{t('goals.col.verdict', 'Result')}</th>
                  <th className="text-start">{t('goals.col.owner', 'Owner')}</th>
                </tr>
              </thead>
              <tbody>
                {kpis.map((k) => (
                  <KpiRow key={k.id} kpi={k} name={localName(k.names, k.name)} onOpen={() => router.push(`/goals/kpis/${k.id}`)} />
                ))}
              </tbody>
            </table>
          </div>
          <ul className="divide-y rounded-lg border sm:hidden" data-testid="kpi-rows">
            {kpis.map((k) => (
              <li key={k.id}>
                <Link href={`/goals/kpis/${k.id}`} className="grid min-h-16 gap-1 px-4 py-3">
                  <span className="flex items-baseline justify-between gap-3">
                    <UserText className="min-w-0 font-medium">{localName(k.names, k.name)}</UserText>
                    {(k.last_complete ?? k.latest) && <KpiAmount value={k.last_complete ?? k.latest} kpi={k} className="font-medium" />}
                  </span>
                  <span className="flex items-center justify-between gap-3">
                    <PeriodLine kpi={k} />
                    <VerdictBadge verdict={k.verdict} />
                  </span>
                </Link>
              </li>
            ))}
          </ul>
        </>
      )}

      {adding && <NewKpiDialog onOpenChange={setAdding} onSaved={(kpi) => router.push(`/goals/kpis/${kpi.id}`)} />}
    </div>
  );
}

function PeriodLine({ kpi }: { kpi: Kpi }) {
  const t = useTranslation('admin');
  const period = usePeriodLabel();
  const cadence = useCadenceLabel();
  const value = kpi.last_complete ?? kpi.latest;
  if (!value) return <span className="text-sm text-muted-foreground">{cadence(kpi.cadence, kpi.period_calendar)}</span>;
  const label = period(value, kpi.cadence);
  return <span className="text-sm text-muted-foreground">{value.running ? t('goals.soFar', '{period}, so far', { period: label }) : label}</span>;
}

function KpiRow({ kpi, name, onOpen }: { kpi: Kpi; name: string; onOpen: () => void }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const cadence = useCadenceLabel();
  const scope = useScopeLabel();
  const period = usePeriodLabel();
  const running = kpi.latest?.running ? kpi.latest : null;

  return (
    <tr className="h-12 cursor-pointer border-b last:border-b-0 hover:bg-muted/40 [&>td]:px-3 [&>td]:py-2" onClick={onOpen} data-testid={`kpi-row-${kpi.id}`}>
      <td>
        <Link href={`/goals/kpis/${kpi.id}`} className="font-medium underline-offset-4 hover:underline" onClick={(e) => e.stopPropagation()}>
          <UserText>{name}</UserText>
        </Link>
        <span className="block text-muted-foreground">
          {cadence(kpi.cadence, kpi.period_calendar)}
          {scope(kpi) !== null && (
            <>
              {' · '}
              <UserText>{scope(kpi)}</UserText>
            </>
          )}
          {kpi.count_failed && ` · ${t('goals.stale', 'the last count didn’t work')}`}
        </span>
      </td>
      <td className="text-end">
        {kpi.last_complete ? (
          <>
            <KpiAmount value={kpi.last_complete} kpi={kpi} className="font-medium" />
            <span className="block text-muted-foreground">{period(kpi.last_complete, kpi.cadence)}</span>
          </>
        ) : (
          <span className="text-muted-foreground">{t('goals.notCounted', 'Not counted yet')}</span>
        )}
      </td>
      <td className="text-end">{running ? <KpiAmount value={running} kpi={kpi} /> : null}</td>
      <td className="text-end">
        {kpi.target && (
          <>
            {kpi.target.value ? <KpiNumber value={kpi.target.value} kpi={kpi} /> : <span className="text-muted-foreground">{t('goals.hidden', 'Number hidden')}</span>}
            <span className="block text-muted-foreground">{t('goals.by', 'by {date}', { date: dates.date(kpi.target.by_date) ?? '' })}</span>
          </>
        )}
      </td>
      <td>
        <VerdictBadge verdict={kpi.verdict} />
      </td>
      <td>{kpi.owner ? <UserText>{kpi.owner.name}</UserText> : <span className="text-muted-foreground">{t('goals.form.noOwner', 'No owner')}</span>}</td>
    </tr>
  );
}
