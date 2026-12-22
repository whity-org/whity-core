'use client';

/**
 * /goals/list, Work › Goals › Goals (WHIT-1512, design section 48 §10): every
 * goal the person can see, open or closed, with progress against the time
 * gone. Section 21's list page.
 */

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { GoalsTabs } from '@/components/goals/goal-bits';
import { NewGoalDialog } from '@/components/goals/goal-dialogs';
import { GoalRows } from '@/components/goals/goal-list';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { GOALS_READ, goalsApi } from '@/lib/goals/api';
import { Button } from '@whity/ui/button';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';

export default function GoalsListPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const { has, loading: accessLoading } = useCapabilities();
  const [closed, setClosed] = useState(false);
  const [mine, setMine] = useState(false);
  const [adding, setAdding] = useState(false);
  const { data, loading, error, forbidden, refetch } = useFetch(() => goalsApi.list({ state: closed ? 'closed' : 'open', mine }), [closed, mine]);

  if (!accessLoading && !has(GOALS_READ)) {
    return <NoAccess area={t('goals.area', 'goals and KPIs')} permission={GOALS_READ} />;
  }

  const goals = data?.data ?? [];
  const canCreate = data?.can.create ?? false;
  const add = (
    <Button onClick={() => setAdding(true)} data-testid="goal-add">
      <Icon name="plus" />
      {t('goals.goal.new', 'Add a goal')}
    </Button>
  );

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('goals.title', 'Goals')}
        description={t('goals.goal.listDescription', 'What the company, its branches and its people are trying to reach, and by when.')}
        action={
          <>
            <Button variant="outline" onClick={() => setMine((m) => !m)} aria-pressed={mine} data-testid="goals-mine">
              {mine ? t('goals.goal.showAll', 'Show all') : t('goals.goal.showMine', 'Only mine')}
            </Button>
            <Button variant="outline" onClick={() => setClosed((c) => !c)} aria-pressed={closed} data-testid="goals-closed">
              {closed ? t('goals.goal.showOpen', 'Show open') : t('goals.goal.showClosed', 'Show closed')}
            </Button>
            {canCreate && !closed && goals.length > 0 && add}
          </>
        }
      />
      <GoalsTabs />

      {error ? (
        <LoadProblem forbidden={forbidden} message={t('goals.goal.error.list', 'The goals could not be loaded.')} onRetry={() => void refetch()} area={t('goals.area', 'goals and KPIs')} />
      ) : loading && data === null ? (
        <div className="h-64 animate-pulse rounded-lg bg-muted" aria-busy="true" />
      ) : goals.length === 0 ? (
        closed ? (
          <EmptyState title={t('goals.goal.empty.closed', 'No goal is closed yet')} />
        ) : (
          <EmptyState
            title={t('goals.goal.empty.title', 'No goals yet')}
            description={
              canCreate
                ? t('goals.goal.empty.manager', 'Write down one thing the company wants to reach, by when, and how you will know. Its progress is then set against the time gone.')
                : t('goals.goal.empty.reader', 'The people who run this workspace set its goals. They appear here.')
            }
            action={canCreate ? add : undefined}
          />
        )
      ) : (
        <GoalRows goals={goals} />
      )}

      {adding && <NewGoalDialog onOpenChange={setAdding} onSaved={(goal) => router.push(`/goals/${goal.id}`)} />}
    </div>
  );
}
