'use client';

/**
 * Your goals on Home (WHIT-1512, design section 48 §10): the open goals the
 * person owns or that are theirs, with the verdict, and which wait for a
 * check-in. Left out when they have none, and on any failure: Home never
 * opens on an error for it. The next milestone and what waits for them arrive
 * with G4 and G5.
 */

import Link from 'next/link';
import { GoalVerdictBadge } from '@/components/goals/goal-bits';
import { UserText } from '@/components/ui/user-text';
import { useFetch } from '@/hooks/useFetch';
import { goalsApi, type Goal } from '@/lib/goals/api';
import { Card } from '@whity/ui/card';
import { useTranslation } from '@whity/features/i18n';

const DAY = 86400000;

/** Whether the owner's check-in is due: a week, or a month, since the last one. */
function due(goal: Goal, today: string): boolean {
  const since = goal.last_check_in_at ? goal.last_check_in_at.slice(0, 10) : goal.period_from;
  const days = (Date.parse(today) - Date.parse(since)) / DAY;
  return goal.can.check_in && days >= (goal.check_in_every === 'month' ? 28 : 7);
}

export function MyGoals() {
  const t = useTranslation('admin');
  const mine = useFetch(async () => {
    try {
      return await goalsApi.list({ mine: true });
    } catch {
      return null;
    }
  }, []);
  const goals = (mine.data?.data ?? []).slice(0, 5);
  if (goals.length === 0) return null;
  const today = mine.data?.today ?? new Date().toISOString().slice(0, 10);

  return (
    <Card className="gap-3 p-4" data-testid="home-my-goals">
      <div className="flex items-baseline justify-between gap-3">
        <h2 className="text-lg font-semibold">{t('goals.home.title', 'Your goals')}</h2>
        <Link href="/goals/list" className="text-sm underline-offset-4 hover:underline">
          {t('goals.home.all', 'All goals')}
        </Link>
      </div>
      <ul className="divide-y">
        {goals.map((g) => (
          <li key={g.id}>
            <Link href={`/goals/${g.id}`} className="flex min-h-12 items-center justify-between gap-3 py-2">
              <span className="min-w-0">
                <UserText className="block font-medium">{g.title}</UserText>
                {due(g, today) && <span className="block text-sm text-muted-foreground">{t('goals.home.due', 'Time for a check-in')}</span>}
              </span>
              <GoalVerdictBadge verdict={g.verdict} />
            </Link>
          </li>
        ))}
      </ul>
    </Card>
  );
}
