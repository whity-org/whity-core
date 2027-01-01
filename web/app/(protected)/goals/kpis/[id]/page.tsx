'use client';

/**
 * /goals/kpis/[id] (WHIT-1511, design section 48 §4, §10): one KPI. The last
 * full period against its target, this period so far, the trend, the targets,
 * and every number with who or what made it and when. Nothing here judges a
 * running period, and a number the person may not see is said in words.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { KpiAmount, KpiNumber, VerdictBadge, useCadenceLabel, usePeriodLabel, useScopeLabel } from '@/components/goals/kpi-bits';
import { EditKpiDialog, EnterValueDialog, TargetsDialog } from '@/components/goals/kpi-dialogs';
import { Chart } from '@/components/lazy-heavy';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { GOALS_READ, kpiText, kpisApi, type KpiHistoryValue, type KpiRecord } from '@/lib/goals/api';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { Icon } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useGoalErrorText } from '@/components/goals/use-goal-refusal';

type Open = 'edit' | 'targets' | 'enter' | 'show' | null;

export default function KpiPage({ params }: { params: Promise<{ id: string }> }) {
  const id = Number(use(params).id);
  const t = useTranslation('admin');
  const whyRefused = useGoalErrorText();
  const localName = useLocalName();
  const dates = useDateDisplay();
  const cadence = useCadenceLabel();
  const scope = useScopeLabel();
  const period = usePeriodLabel();
  const { addToast } = useToast();
  const { has, loading: accessLoading } = useCapabilities();
  const [open, setOpen] = useState<Open>(null);
  const [busy, setBusy] = useState(false);
  const { data: kpi, error, forbidden, refetch, refetchSilent } = useFetch(() => kpisApi.get(id), [id]);
  const visible = kpi?.number_visible ?? false;
  const history = useFetch<KpiHistoryValue[]>(async () => (visible ? kpisApi.history(id) : []), [id, visible]);

  if (!accessLoading && !has(GOALS_READ)) {
    return <NoAccess area={t('goals.area', 'goals and KPIs')} permission={GOALS_READ} />;
  }
  if (error) {
    return <LoadProblem forbidden={forbidden} message={t('goals.error.one', 'This KPI could not be loaded. It may have been about a branch you don’t work in.')} onRetry={() => void refetch()} area={t('goals.area', 'goals and KPIs')} />;
  }
  if (kpi === null) {
    return <div className="h-64 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  }

  const name = localName(kpi.names, kpi.name);
  const refresh = async () => {
    await refetchSilent();
    await history.refetchSilent();
  };
  const saved = async (message: string) => {
    setOpen(null);
    await refresh();
    addToast(message, 'success');
  };
  const change = async (work: () => Promise<KpiRecord>, message: (after: KpiRecord) => [string, 'success' | 'error']) => {
    setBusy(true);
    try {
      const after = await work();
      await refresh();
      addToast(...message(after));
    } catch (e) {
      addToast(whyRefused(e), 'error', 6000);
    } finally {
      setBusy(false);
    }
  };
  const countNow = () =>
    change(
      () => kpisApi.count(id),
      (after) => (after.count_failed ? [t('goals.count.failed', 'It can’t be counted now. The last number stays.'), 'error'] : [t('goals.count.done', 'Counted.'), 'success'])
    );
  const setShown = (shown: boolean) =>
    change(
      () => kpisApi.update(id, { shown_to_all: shown }),
      () => [shown ? t('goals.show.done', 'Everyone who sees KPIs now sees this number.') : t('goals.hide.done', 'The number is hidden again.'), 'success']
    );
  const setArchived = (archived: boolean) =>
    change(
      () => kpisApi.update(id, { archived }),
      () => [archived ? t('goals.archive.done', 'Archived. Its numbers are kept.') : t('goals.restore.done', 'It is back in the list.'), 'success']
    );
  // "Hide" is for whoever manages the KPIs; "Show" only for someone who sees the number on their own right.
  const toggleShown = kpi.shown_to_all ? kpi.can.edit : kpi.can.show_to_all;
  const menu = kpi.can.edit;

  const running = kpi.latest?.running ? kpi.latest : null;
  const trend = kpi.trend.map((v) => ({ label: period(v, kpi.cadence, true), [v.running ? 'running' : 'full']: Number(v.value) }) as Record<string, string | number>);
  const lastFull = kpi.trend.filter((v) => !v.running).length - 1;
  const where = { counted: t('goals.from.counted', '{product} counts it every night'), typed: t('goals.from.typed', 'Its owner types it'), sent: t('goals.from.sent', 'Another system sends it') }[kpi.source];

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={<Breadcrumb linkComponent={Link} items={[{ label: t('goals.title', 'Goals'), href: '/goals' }, { label: t('goals.tab.kpis', 'KPIs'), href: '/goals/kpis' }, { label: name }]} />}
        title={name}
        description={[cadence(kpi.cadence, kpi.period_calendar), scope(kpi) ?? t('goals.form.company', 'The whole company'), where].join(' · ')}
        action={
          <>
            {kpi.can.count && (
              <Button variant="outline" onClick={() => void countNow()} loading={busy} data-testid="kpi-count">
                <Icon name="sync" />
                {t('goals.count.now', 'Count now')}
              </Button>
            )}
            {kpi.can.edit && (
              <Button variant="outline" onClick={() => setOpen('edit')} data-testid="kpi-edit-open">
                <Icon name="edit" />
                {t('goals.edit.open', 'Change')}
              </Button>
            )}
            {kpi.can.enter && (
              <Button onClick={() => setOpen('enter')} data-testid="kpi-enter-open">
                <Icon name="plus" />
                {t('goals.enter.title', 'Add a number')}
              </Button>
            )}
            {menu && (
              <DropdownMenu>
                <DropdownMenuTrigger asChild>
                  <Button variant="ghost" size="icon" aria-label={t('goals.more', 'More for this KPI')} title={t('goals.more', 'More for this KPI')} data-testid="kpi-more">
                    <Icon name="more" />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                  {toggleShown && (
                    <DropdownMenuItem onClick={() => (kpi.shown_to_all ? void setShown(false) : setOpen('show'))}>
                      {kpi.shown_to_all ? t('goals.hide.action', 'Hide the number again') : t('goals.show.action', 'Show the number to everyone')}
                    </DropdownMenuItem>
                  )}
                  <DropdownMenuItem onClick={() => void setArchived(!kpi.archived)}>{kpi.archived ? t('goals.restore.action', 'Bring it back') : t('goals.archive.action', 'Archive')}</DropdownMenuItem>
                </DropdownMenuContent>
              </DropdownMenu>
            )}
          </>
        }
      />

      {kpi.archived && (
        <Alert>
          <AlertDescription>{t('goals.archived', 'This KPI is archived: it isn’t counted and isn’t in the list.')}</AlertDescription>
        </Alert>
      )}
      {!visible && (
        <Alert data-testid="kpi-hidden">
          <AlertDescription>{t('goals.hiddenNotice', 'You can see whether the target was reached. The number itself is for people who may open this data.')}</AlertDescription>
        </Alert>
      )}
      {kpi.count_failed && (
        <Alert data-testid="kpi-stale">
          <AlertDescription>
            {kpi.metric && !kpi.metric.available
              ? t('goals.staleApp', 'The app behind this number is off, so it isn’t counted. The numbers below are from before.')
              : t('goals.staleNotice', 'The last count didn’t work, so the numbers below are from before. {product} tries again tonight.')}
          </AlertDescription>
        </Alert>
      )}

      <dl className="grid gap-3 sm:grid-cols-3">
        <div className="grid content-start gap-1 rounded-card border bg-card px-4 py-3.5">
          <dt className="text-sm text-muted-foreground">{kpi.last_complete ? period(kpi.last_complete, kpi.cadence) : t('goals.col.last', 'Last full period')}</dt>
          <dd className="text-2xl font-medium">
            <KpiAmount value={kpi.last_complete} kpi={kpi} />
          </dd>
          <dd>
            <VerdictBadge verdict={kpi.verdict} />
          </dd>
        </div>
        <div className="grid content-start gap-1 rounded-card border bg-card px-4 py-3.5">
          <dt className="text-sm text-muted-foreground">{running ? t('goals.soFar', '{period}, so far', { period: period(running, kpi.cadence) }) : t('goals.thisPeriod', 'This period so far')}</dt>
          <dd className="text-2xl font-medium">
            <KpiAmount value={running} kpi={kpi} />
          </dd>
          {running && kpi.target && <dd className="text-sm text-muted-foreground">{t('goals.runningNote', 'Compared with the target when the period ends')}</dd>}
        </div>
        <div className="grid content-start gap-1 rounded-card border bg-card px-4 py-3.5">
          <dt className="text-sm text-muted-foreground">{t('goals.col.target', 'Target')}</dt>
          <dd className="text-2xl font-medium">
            {kpi.target ? (
              kpi.target.value ? (
                <KpiNumber value={kpi.target.value} kpi={kpi} />
              ) : (
                <span className="text-sm text-muted-foreground">{t('goals.hidden', 'Number hidden')}</span>
              )
            ) : (
              <span className="text-sm text-muted-foreground">{t('goals.verdict.noTarget', 'No target')}</span>
            )}
          </dd>
          {kpi.target && (
            <dd className="text-sm text-muted-foreground">
              {kpi.direction === 'down'
                ? t('goals.atMostBy', 'or less, by {date}', { date: dates.date(kpi.target.by_date) ?? '' })
                : t('goals.atLeastBy', 'or more, by {date}', { date: dates.date(kpi.target.by_date) ?? '' })}
            </dd>
          )}
        </div>
      </dl>

      {(kpi.latest?.other_currencies.length ?? 0) > 0 && (
        <p className="text-sm text-muted-foreground">
          {t('goals.otherCurrencies', 'Only {currency} is counted. There are also amounts in {others}, which are never added to it.', { currency: kpi.currency ?? '', others: kpi.latest?.other_currencies.join(', ') ?? '' })}
        </p>
      )}

      {visible && trend.length > 1 && (
        <section className="space-y-3 rounded-lg border p-4" aria-labelledby="kpi-trend">
          <h2 id="kpi-trend" className="text-lg font-semibold">
            {t('goals.trend', 'Over time')}
          </h2>
          <Chart
            type="bar"
            data={trend}
            xKey="label"
            stacked
            series={[
              { key: 'full', label: t('goals.trendFull', 'Full periods'), color: 1 },
              ...(running ? [{ key: 'running', label: t('goals.trendRunning', 'So far'), color: 3 as const }] : []),
            ]}
            highlight={lastFull}
            formatValue={(v) => kpiText(String(v), kpi.unit === 'money' ? 'number' : kpi.unit)}
            formatTooltip={(v) => kpiText(String(v), kpi.unit === 'money' ? 'number' : kpi.unit)}
            legend={running !== null}
          />
        </section>
      )}

      <section className="space-y-3 rounded-lg border p-4" aria-labelledby="kpi-targets">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h2 id="kpi-targets" className="text-lg font-semibold">
            {t('goals.targets.title', 'Targets')}
          </h2>
          {kpi.can.edit_targets && (
            <Button variant="outline" size="sm" onClick={() => setOpen('targets')} data-testid="kpi-targets-open">
              {kpi.targets.length > 0 ? t('goals.targets.change', 'Change targets') : t('goals.targets.set', 'Set a target')}
            </Button>
          )}
        </div>
        {kpi.targets.length === 0 ? (
          <p className="text-sm text-muted-foreground">{t('goals.targets.none', 'No target, so this number is only watched.')}</p>
        ) : (
          <ul className="divide-y">
            {kpi.targets.map((x) => (
              <li key={x.by_date} className="flex items-center justify-between gap-3 py-2 text-sm">
                <span>{t('goals.by', 'by {date}', { date: dates.date(x.by_date) ?? '' })}</span>
                {x.value ? <KpiNumber value={x.value} kpi={kpi} className="font-medium" /> : <span className="text-muted-foreground">{t('goals.hidden', 'Number hidden')}</span>}
              </li>
            ))}
          </ul>
        )}
      </section>

      <section className="space-y-2 rounded-lg border p-4" aria-labelledby="kpi-about">
        <h2 id="kpi-about" className="text-lg font-semibold">
          {t('goals.about', 'About this KPI')}
        </h2>
        {kpi.description && (
          <p className="text-sm">
            <UserText>{kpi.description}</UserText>
          </p>
        )}
        <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[auto_1fr]">
          <dt className="text-muted-foreground">{t('goals.form.owner', 'Owner')}</dt>
          <dd>{kpi.owner ? <UserText>{kpi.owner.name}</UserText> : t('goals.form.noOwner', 'No owner')}</dd>
          {kpi.metric && (
            <>
              <dt className="text-muted-foreground">{t('goals.form.metric', 'What to count')}</dt>
              <dd>{kpi.metric.label ? localName(kpi.metric.label) : t('goals.metricGone', 'Something an app counts, which is off now')}</dd>
            </>
          )}
          <dt className="text-muted-foreground">{t('goals.whoSees', 'Who sees the number')}</dt>
          <dd>
            {kpi.shown_to_all
              ? t('goals.seesAll', 'Everyone who sees KPIs')
              : kpi.source === 'counted'
                ? t('goals.seesData', 'People who may open the data it is counted from')
                : t('goals.seesOwner', 'Its owner and the people who manage KPIs')}
          </dd>
        </dl>
      </section>

      {visible && (
        <section className="space-y-3 rounded-lg border p-4" aria-labelledby="kpi-history">
          <h2 id="kpi-history" className="text-lg font-semibold">
            {t('goals.history', 'Every number')}
          </h2>
          {history.error ? (
            <LoadProblem forbidden={history.forbidden} message={t('goals.error.history', 'The numbers could not be loaded.')} onRetry={() => void history.refetch()} area={t('goals.area', 'goals and KPIs')} />
          ) : (history.data ?? []).length === 0 ? (
            <p className="text-sm text-muted-foreground">{t('goals.notCounted', 'Not counted yet')}</p>
          ) : (
            <ul className="divide-y" data-testid="kpi-history-list">
              {(history.data ?? []).map((v) => (
                <li key={v.id} className={`flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3 text-sm ${v.replaced_at ? 'text-muted-foreground' : ''}`}>
                  <span className="min-w-0">
                    <span className="font-medium">{v.running ? t('goals.soFar', '{period}, so far', { period: period(v, kpi.cadence) }) : period(v, kpi.cadence)}</span>
                    <span className="block text-muted-foreground">
                      <HowItCame value={v} />
                      {v.replaced_at && ` · ${t('goals.replaced', 'replaced by a later number')}`}
                    </span>
                    {v.note && (
                      <span className="block">
                        <UserText>{v.note}</UserText>
                      </span>
                    )}
                  </span>
                  <KpiAmount value={v} kpi={kpi} className={v.replaced_at ? 'line-through' : 'font-medium'} />
                </li>
              ))}
            </ul>
          )}
        </section>
      )}

      {open === 'edit' && <EditKpiDialog kpi={kpi} onOpenChange={() => setOpen(null)} onSaved={() => void saved(t('goals.saved', 'KPI saved.'))} />}
      {open === 'targets' && <TargetsDialog kpi={kpi} onOpenChange={() => setOpen(null)} onSaved={() => void saved(t('goals.targets.saved', 'Targets saved.'))} />}
      {open === 'enter' && <EnterValueDialog kpi={kpi} onOpenChange={() => setOpen(null)} onSaved={() => void saved(t('goals.enter.saved', 'Number saved.'))} />}
      <ConfirmAction
        open={open === 'show'}
        onOpenChange={(o) => !o && setOpen(null)}
        variant="default"
        title={t('goals.show.title', 'Show this number to everyone?')}
        description={t('goals.show.description', 'Everyone who sees KPIs will see the number, its target and its history, also people who can’t open the data behind it. The audit log keeps that you did this. You can hide it again.')}
        confirmLabel={t('goals.show.confirm', 'Show the number')}
        cancelLabel={t('action.cancel', 'Cancel')}
        onConfirm={() => setShown(true)}
      />
    </div>
  );
}

/** "Counted on 14 Dec 2026, 09:00", "Typed by Ahmad Khalil on …", "Sent on …". */
function HowItCame({ value }: { value: KpiHistoryValue }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const at = dates.dateTime(value.at ?? null) ?? '';
  if (value.source === 'typed') {
    return value.by ? t('goals.how.typedBy', 'Typed by {name}, {at}', { name: value.by.name, at }) : t('goals.how.typed', 'Typed, {at}', { at });
  }
  return value.source === 'sent' ? t('goals.how.sent', 'Sent by another system, {at}', { at }) : t('goals.how.counted', 'Counted by {product}, {at}', { at });
}
