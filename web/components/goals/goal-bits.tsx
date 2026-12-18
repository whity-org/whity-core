'use client';

/**
 * Pieces the goal screens and Home share (WHIT-1512, design section 48 §3,
 * §10): the verdict in words with an icon, so it reads without colour; the
 * progress against the time gone; and the tabs under Goals.
 */

import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { Badge } from '@whity/ui/badge';
import { Icon, type IconName } from '@whity/ui/icon';
import { Tabs, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { percentText, type Goal, type GoalVerdict } from '@/lib/goals/api';

const TONE = {
  just_started: 'outline',
  on_track: 'success',
  behind: 'warning',
  reached: 'success',
  missed: 'destructive',
  dropped: 'outline',
  no_progress: 'outline',
} as const;

const ICON: Record<GoalVerdict, IconName> = {
  just_started: 'clock',
  on_track: 'check',
  behind: 'alert',
  reached: 'flag',
  missed: 'close',
  dropped: 'ban',
  no_progress: 'minus',
};

export function useGoalVerdictLabel(): (verdict: GoalVerdict) => string {
  const t = useTranslation('admin');
  return (verdict) =>
    ({
      just_started: t('goals.goal.verdict.justStarted', 'Just started'),
      on_track: t('goals.goal.verdict.onTrack', 'On track'),
      behind: t('goals.goal.verdict.behind', 'Behind'),
      reached: t('goals.goal.verdict.reached', 'Reached'),
      missed: t('goals.goal.verdict.missed', 'Missed'),
      dropped: t('goals.goal.verdict.dropped', 'Dropped'),
      no_progress: t('goals.goal.verdict.noProgress', 'No progress yet'),
    })[verdict];
}

export function GoalVerdictBadge({ verdict }: { verdict: GoalVerdict }) {
  const label = useGoalVerdictLabel();
  return (
    <Badge variant={TONE[verdict]} data-testid="goal-verdict" data-verdict={verdict}>
      <Icon name={ICON[verdict]} size={12} />
      {label(verdict)}
    </Badge>
  );
}

export function usePersonViewLabel(): (view: 'on_track' | 'unsure' | 'off_track') => string {
  const t = useTranslation('admin');
  return (view) =>
    ({
      on_track: t('goals.view.onTrack', 'On track'),
      unsure: t('goals.view.unsure', 'Not sure'),
      off_track: t('goals.view.offTrack', 'Off track'),
    })[view];
}

export function useLevelLabel(): (goal: Pick<Goal, 'level' | 'branch' | 'person'>) => string {
  const t = useTranslation('admin');
  return (goal) => {
    if (goal.level === 'branch') return goal.branch?.name ?? t('goals.branchGone', 'a branch that was deleted');
    if (goal.level === 'person') return goal.person?.name ?? t('goals.goal.personal', 'Personal goal');
    return t('goals.form.company', 'The whole company');
  };
}

/** The percentage, or in words why there is none to show. */
export function GoalPercent({ goal, className }: { goal: Pick<Goal, 'progress' | 'progress_visible'>; className?: string }) {
  const t = useTranslation('admin');
  if (!goal.progress_visible) return <span className="text-sm text-muted-foreground">{t('goals.goal.hidden', 'Progress hidden')}</span>;
  if (goal.progress === null || goal.progress === undefined) return <span className="text-sm text-muted-foreground">{t('goals.goal.nothingYet', 'Nothing counted yet')}</span>;
  return (
    <bdi dir="ltr" className={`font-mono tabular-nums ${className ?? ''}`}>
      {percentText(goal.progress)}
    </bdi>
  );
}

/**
 * Progress against the time gone: the bar is how far it has come, the mark is
 * where it would be if it kept pace with the calendar. Without the percentage
 * only the mark is drawn. Runs right to left in Arabic.
 */
export function GoalProgressBar({ goal }: { goal: Pick<Goal, 'progress' | 'progress_visible' | 'time_gone' | 'verdict'> }) {
  const t = useTranslation('admin');
  const shown = goal.progress_visible && goal.progress !== null && goal.progress !== undefined;
  const width = shown ? Math.min(100, (goal.progress ?? 0) / 100) : 0;
  const gone = Math.min(100, goal.time_gone / 100);
  const fill = goal.verdict === 'behind' || goal.verdict === 'missed' ? 'bg-warning' : 'bg-primary';
  return (
    <div
      className="relative h-2 w-full rounded-full bg-muted"
      role="img"
      aria-label={
        shown
          ? t('goals.goal.barLabel', '{progress} of the way, {time} of the time gone', { progress: percentText(goal.progress ?? 0), time: percentText(goal.time_gone) })
          : t('goals.goal.barTime', '{time} of the time gone', { time: percentText(goal.time_gone) })
      }
      data-testid="goal-bar"
    >
      {shown && <div className={`absolute inset-y-0 start-0 rounded-full ${fill}`} style={{ inlineSize: `${width}%` }} />}
      <div className="absolute -inset-y-1 w-0.5 rounded-full bg-foreground/60" style={{ insetInlineStart: `calc(${gone}% - 1px)` }} />
    </div>
  );
}

/** "1 Dec – 31 Dec 2026" with Western digits. */
export function usePeriodText(): (goal: Pick<Goal, 'period_from' | 'period_to'>) => string {
  const dates = useDateDisplay();
  return (goal) => `${dates.date(goal.period_from) ?? goal.period_from} – ${dates.date(goal.period_to) ?? goal.period_to}`;
}

/** Overview, Goals and KPIs, under the Goals header. */
export function GoalsTabs() {
  const t = useTranslation('admin');
  const pathname = usePathname() ?? '';
  const value = pathname.startsWith('/goals/kpis') ? 'kpis' : pathname === '/goals' ? 'overview' : 'goals';
  return (
    <Tabs value={value} className="mb-6">
      <TabsList variant="line">
        <TabsTrigger value="overview" asChild>
          <Link href="/goals">{t('goals.tab.overview', 'Overview')}</Link>
        </TabsTrigger>
        <TabsTrigger value="goals" asChild>
          <Link href="/goals/list">{t('goals.tab.goals', 'Goals')}</Link>
        </TabsTrigger>
        <TabsTrigger value="kpis" asChild>
          <Link href="/goals/kpis">{t('goals.tab.kpis', 'KPIs')}</Link>
        </TabsTrigger>
      </TabsList>
    </Tabs>
  );
}
