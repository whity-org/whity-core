'use client';

/**
 * /goals/[id] (WHIT-1512, design section 48 §3, §10): one goal. Its progress
 * against the time gone and the verdict, where the progress comes from, the
 * goals below it, its check-ins with the person's view beside the counted
 * verdict, and the history of its targets and dates. A percentage or amount
 * the person may not see is said in words; a closed goal stays as it was.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { GoalPercent, GoalProgressBar, GoalVerdictBadge, useGoalVerdictLabel, useLevelLabel, usePeriodText, usePersonViewLabel } from '@/components/goals/goal-bits';
import { CheckInDialog, CloseGoalDialog, EditGoalDialog, NewGoalDialog } from '@/components/goals/goal-dialogs';
import { GoalRows } from '@/components/goals/goal-list';
import { KpiNumber } from '@/components/goals/kpi-bits';
import { useLocalName } from '@/components/crm/deal-bits';
import { Chart } from '@/components/lazy-heavy';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { GOALS_READ, goalsApi, percentText, type GoalRecord, type GoalUpdate } from '@/lib/goals/api';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { Icon } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

type Open = 'check-in' | 'edit' | 'close' | 'below' | null;

export default function GoalPage({ params }: { params: Promise<{ id: string }> }) {
  const id = Number(use(params).id);
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const level = useLevelLabel();
  const period = usePeriodText();
  const { addToast } = useToast();
  const { has, loading: accessLoading } = useCapabilities();
  const [open, setOpen] = useState<Open>(null);
  const { data: goal, error, forbidden, refetch, refetchSilent } = useFetch(() => goalsApi.get(id), [id]);

  if (!accessLoading && !has(GOALS_READ)) {
    return <NoAccess area={t('goals.area', 'goals and KPIs')} permission={GOALS_READ} />;
  }
  if (error) {
    return <LoadProblem forbidden={forbidden} message={t('goals.goal.error.one', 'This goal could not be loaded. It may be a branch’s or a person’s goal you don’t see.')} onRetry={() => void refetch()} area={t('goals.area', 'goals and KPIs')} />;
  }
  if (goal === null) {
    return <div className="h-64 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  }

  const saved = async (message: string) => {
    setOpen(null);
    await refetchSilent();
    addToast(message, 'success');
  };
  const where = {
    kpi: t('goals.goal.from.kpi', 'From a KPI'),
    goals: t('goals.goal.from.goals', 'From the goals below it'),
    hand: t('goals.goal.from.hand', 'Typed at each check-in'),
    tasks: t('goals.goal.from.tasks', 'From linked work'),
  }[goal.progress_from];
  const daysLeft = Math.max(0, Math.round((Date.parse(goal.period_to) - Date.parse(new Date().toISOString().slice(0, 10))) / 86400000));
  const snapshots = goal.snapshots.filter((s) => s.progress !== null).map((s) => ({ label: dates.calendarLabel(s.on_date, 'dayMonth') ?? s.on_date, progress: (s.progress ?? 0) / 100 }));
  const open_ = goal.state === 'open';

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={<Breadcrumb linkComponent={Link} items={[{ label: t('goals.title', 'Goals'), href: '/goals' }, { label: t('goals.tab.goals', 'Goals'), href: '/goals/list' }, { label: goal.title }]} />}
        title={goal.title}
        description={[level(goal), period(goal), where].join(' · ')}
        action={
          <>
            {goal.can.edit && (
              <Button variant="outline" onClick={() => setOpen('edit')} data-testid="goal-edit-open">
                <Icon name="edit" />
                {t('goals.edit.open', 'Change')}
              </Button>
            )}
            {goal.can.check_in && (
              <Button onClick={() => setOpen('check-in')} data-testid="goal-check-in-open">
                <Icon name="comment-add" />
                {t('goals.checkIn.title', 'Check in')}
              </Button>
            )}
            {goal.can.close && (
              <DropdownMenu>
                <DropdownMenuTrigger asChild>
                  <Button variant="ghost" size="icon" aria-label={t('goals.goal.more', 'More for this goal')} title={t('goals.goal.more', 'More for this goal')} data-testid="goal-more">
                    <Icon name="more" />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                  <DropdownMenuItem onClick={() => setOpen('close')}>{t('goals.close.title', 'Close the goal')}</DropdownMenuItem>
                </DropdownMenuContent>
              </DropdownMenu>
            )}
          </>
        }
      />

      {!open_ && (
        <Alert data-testid="goal-closed">
          <AlertDescription>
            {t('goals.goal.closedNotice', 'Closed by {name} on {date}. Its numbers no longer change.', { name: goal.closed?.by?.name ?? '', date: goal.closed?.at ? (dates.date(goal.closed.at) ?? '') : '' })}
            {goal.lesson && (
              <>
                {' '}
                <UserText>{goal.lesson}</UserText>
              </>
            )}
          </AlertDescription>
        </Alert>
      )}
      {!goal.progress_visible && (
        <Alert data-testid="goal-hidden">
          <AlertDescription>{t('goals.goal.hiddenNotice', 'You can see whether it is on track. How far it has come is for people who may see the numbers behind it.')}</AlertDescription>
        </Alert>
      )}

      <dl className="grid gap-3 sm:grid-cols-3">
        <div className="grid content-start gap-2 rounded-card border bg-card px-4 py-3.5 sm:col-span-2">
          <dt className="text-sm text-muted-foreground">{t('goals.goal.col.progress', 'Progress against time')}</dt>
          <dd className="flex flex-wrap items-center gap-3">
            <GoalPercent goal={goal} className="text-2xl font-medium" />
            <GoalVerdictBadge verdict={goal.verdict} />
          </dd>
          <dd>
            <GoalProgressBar goal={goal} />
          </dd>
          <dd className="text-sm text-muted-foreground">
            {t('goals.goal.timeGone', '{time} of the time gone', { time: percentText(goal.time_gone) })}
            {open_ && ` · ${t('goals.goal.daysLeft', '{n} days left', { n: daysLeft })}`}
          </dd>
          {goal.typed && (
            <dd className="text-sm text-muted-foreground" data-testid="goal-typed">
              {t('goals.goal.typedBy', 'Typed by {name} on {date}', { name: goal.typed.by?.name ?? '', date: goal.typed.at ? (dates.date(goal.typed.at) ?? '') : '' })}
            </dd>
          )}
        </div>
        <div className="grid content-start gap-1 rounded-card border bg-card px-4 py-3.5">
          <dt className="text-sm text-muted-foreground">{t('goals.col.owner', 'Owner')}</dt>
          <dd className="font-medium">{goal.owner ? <UserText>{goal.owner.name}</UserText> : t('goals.form.noOwner', 'No owner')}</dd>
          {goal.parent && (
            <dd className="text-sm text-muted-foreground">
              {t('goals.goal.supports', 'Supports')}{' '}
              <Link href={`/goals/${goal.parent.id}`} className="underline-offset-4 hover:underline">
                <UserText>{goal.parent.title}</UserText>
              </Link>
            </dd>
          )}
          <dd className="text-sm text-muted-foreground">{goal.check_in_every === 'month' ? t('goals.goal.everyMonth', 'Every month') : t('goals.goal.everyWeek', 'Every week')}</dd>
        </div>
      </dl>

      {goal.reason && (
        <p className="text-sm">
          <UserText>{goal.reason}</UserText>
        </p>
      )}

      {goal.kpi && <KpiPart goal={goal} />}

      {goal.progress_visible && snapshots.length > 1 && (
        <section className="space-y-3 rounded-lg border p-4" aria-labelledby="goal-over-time">
          <h2 id="goal-over-time" className="text-lg font-semibold">
            {t('goals.trend', 'Over time')}
          </h2>
          <Chart type="line" data={snapshots} xKey="label" series={[{ key: 'progress', label: t('goals.goal.col.progress', 'Progress against time'), color: 1 }]} legend={false} formatTooltip={(v) => `${v}%`} />
        </section>
      )}

      {(goal.progress_from === 'goals' || goal.children.length > 0) && (
        <section className="space-y-3" aria-labelledby="goal-below">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <h2 id="goal-below" className="text-lg font-semibold">
              {t('goals.goal.below', 'Goals below it')}
            </h2>
            {open_ && goal.can.edit && (
              <Button variant="outline" size="sm" onClick={() => setOpen('below')} data-testid="goal-add-below">
                {t('goals.goal.addBelow', 'Add a goal below')}
              </Button>
            )}
          </div>
          {goal.children.length === 0 ? <p className="text-sm text-muted-foreground">{t('goals.goal.noneBelow', 'No goal supports this one yet, so it has nothing to count.')}</p> : <GoalRows goals={goal.children} testId="goal-children" />}
        </section>
      )}

      <section className="space-y-3" aria-labelledby="goal-updates">
        <h2 id="goal-updates" className="text-lg font-semibold">
          {t('goals.goal.updates', 'Check-ins and changes')}
        </h2>
        {goal.updates.length === 0 ? (
          <p className="text-sm text-muted-foreground">{t('goals.goal.noUpdates', 'No check-in yet.')}</p>
        ) : (
          <ul className="divide-y rounded-lg border" data-testid="goal-updates-list">
            {goal.updates.map((u) => (
              <UpdateRow key={u.id} update={u} goal={goal} />
            ))}
          </ul>
        )}
      </section>

      {open === 'check-in' && <CheckInDialog goal={goal} onOpenChange={() => setOpen(null)} onSaved={() => void saved(t('goals.checkIn.done', 'Check-in saved.'))} />}
      {open === 'edit' && <EditGoalDialog goal={goal} onOpenChange={() => setOpen(null)} onSaved={() => void saved(t('goals.goal.savedEdit', 'Saved.'))} />}
      {open === 'close' && <CloseGoalDialog goal={goal} onOpenChange={() => setOpen(null)} onSaved={() => void saved(t('goals.close.done', 'The goal is closed.'))} />}
      {open === 'below' && <NewGoalDialog parentId={goal.id} onOpenChange={() => setOpen(null)} onSaved={() => void saved(t('goals.goal.added', 'Goal added.'))} />}
    </div>
  );
}

function KpiPart({ goal }: { goal: GoalRecord }) {
  const t = useTranslation('admin');
  const localName = useLocalName();
  const kpi = goal.kpi;
  if (!kpi) return null;
  const number = (value: string | null | undefined) => (value ? <KpiNumber value={value} kpi={kpi} /> : <span className="text-sm text-muted-foreground">{t('goals.hidden', 'Number hidden')}</span>);
  return (
    <section className="space-y-3 rounded-lg border p-4" aria-labelledby="goal-kpi">
      <h2 id="goal-kpi" className="text-lg font-semibold">
        <Link href={`/goals/kpis/${kpi.id}`} className="underline-offset-4 hover:underline">
          <UserText>{localName(kpi.names, kpi.name)}</UserText>
        </Link>
      </h2>
      <dl className="grid gap-3 sm:grid-cols-3">
        <div>
          <dt className="text-sm text-muted-foreground">{t('goals.goal.startedAt', 'Started at')}</dt>
          <dd className="text-lg font-medium">{number(kpi.start)}</dd>
        </div>
        <div>
          <dt className="text-sm text-muted-foreground">{t('goals.goal.now', 'Now')}</dt>
          <dd className="text-lg font-medium">{kpi.number_visible && !kpi.latest ? <span className="text-sm text-muted-foreground">{t('goals.notCounted', 'Not counted yet')}</span> : number(kpi.latest)}</dd>
        </div>
        <div>
          <dt className="text-sm text-muted-foreground">{t('goals.goal.target', 'Should reach')}</dt>
          <dd className="text-lg font-medium">{number(kpi.target)}</dd>
        </div>
      </dl>
    </section>
  );
}

function UpdateRow({ update, goal }: { update: GoalUpdate; goal: GoalRecord }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const view = usePersonViewLabel();
  const verdict = useGoalVerdictLabel();
  const who = update.by?.name ?? t('goals.goal.someone', 'Someone');
  const when = update.at ? (dates.dateTime(update.at) ?? '') : '';

  if (update.kind === 'change') {
    const field = {
      period_from: t('goals.goal.field.from', 'the start'),
      period_to: t('goals.goal.field.to', 'the end date'),
      start_value: t('goals.goal.field.start', 'the starting value'),
      target_value: t('goals.goal.field.target', 'the target'),
    }[update.field ?? 'period_to'] ?? update.field ?? '';
    const shown = (value: string | null | undefined) => {
      if (!value) return t('goals.hidden', 'Number hidden');
      if (update.field === 'period_from' || update.field === 'period_to') return dates.date(value) ?? value;
      return goal.kpi ? <KpiNumber value={value} kpi={goal.kpi} /> : value;
    };
    return (
      <li className="grid gap-1 px-4 py-3 text-sm" data-testid="goal-change">
        <span>
          {t('goals.goal.changed', '{name} changed {field}', { name: who, field })}: <span className="text-muted-foreground">{shown(update.old_value)}</span> → {shown(update.new_value)}
        </span>
        <span className="text-muted-foreground">{when}</span>
      </li>
    );
  }
  return (
    <li className="grid gap-2 px-4 py-3" data-testid="goal-check-in-row">
      <span className="flex flex-wrap items-center gap-2 text-sm">
        <span className="font-medium">
          <UserText>{who}</UserText>
        </span>
        {update.view && <span className="rounded-full border px-2 text-xs">{t('goals.goal.theirView', 'Their view: {view}', { view: view(update.view) })}</span>}
        {update.counted_verdict && <span className="text-xs text-muted-foreground">{t('goals.goal.countedThen', 'Counted: {verdict}', { verdict: verdict(update.counted_verdict) })}</span>}
        {update.progress !== null && update.progress !== undefined && <bdi dir="ltr" className="font-mono text-xs tabular-nums">{percentText(update.progress)}</bdi>}
        <span className="text-xs text-muted-foreground">{when}</span>
      </span>
      <UserText className="text-sm">{update.body}</UserText>
    </li>
  );
}
