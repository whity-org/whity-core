'use client';

/**
 * /goals, Work › Goals › Overview (WHIT-1512, design section 48 §10): the
 * first two of the five answers, for the branch or team chosen at the top.
 * "Are we getting there?" is the open goals by verdict; "What is the business
 * doing?" is the KPIs against their targets. Milestones, blockers and what to
 * do next arrive with G4 and G5. Section 21's page until the brand team's
 * card arrives; on a phone it is a list, one answer at a time. It prints.
 */

import { useMemo, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { GoalVerdictBadge, GoalsTabs } from '@/components/goals/goal-bits';
import { NewGoalDialog } from '@/components/goals/goal-dialogs';
import { GoalRows } from '@/components/goals/goal-list';
import { VerdictBadge } from '@/components/goals/kpi-bits';
import { Choice } from '@/components/goals/kpi-dialogs';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { GOALS_READ, goalsApi, kpisApi, type Goal, type GoalVerdict } from '@/lib/goals/api';
import { Button } from '@whity/ui/button';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';

const ALL = 'all';
/** The order the answers read in: what needs a look first. */
const ORDER: GoalVerdict[] = ['behind', 'no_progress', 'on_track', 'just_started', 'reached', 'missed'];

export default function GoalsOverviewPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const localName = useLocalName();
  const { has, loading: accessLoading } = useCapabilities();
  const [branch, setBranch] = useState(ALL);
  const [adding, setAdding] = useState(false);
  const goals = useFetch(() => goalsApi.list(), []);
  const kpis = useFetch(() => kpisApi.list(false), []);

  const all = useMemo(() => goals.data?.data ?? [], [goals.data]);
  const branches = useMemo(() => {
    const seen = new Map<number, string>();
    for (const g of all) if (g.branch?.id && g.branch.name) seen.set(g.branch.id, g.branch.name);
    return [...seen.entries()].map(([id, name]) => ({ id, name })).sort((a, b) => a.name.localeCompare(b.name));
  }, [all]);

  if (!accessLoading && !has(GOALS_READ)) {
    return <NoAccess area={t('goals.area', 'goals and KPIs')} permission={GOALS_READ} />;
  }

  // A branch's overview: its own goals and the whole company's, which it serves too.
  const chosen: Goal[] = branch === ALL ? all : all.filter((g) => g.level === 'workspace' || g.branch?.id === Number(branch));
  const sorted = [...chosen].sort((a, b) => ORDER.indexOf(a.verdict) - ORDER.indexOf(b.verdict));
  const counts = ORDER.map((v) => [v, chosen.filter((g) => g.verdict === v).length] as const).filter(([, n]) => n > 0);
  const watched = (kpis.data?.data ?? []).filter((k) => branch === ALL || !k.branch || k.branch.id === Number(branch));
  const canCreate = goals.data?.can.create ?? false;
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
        description={t('goals.overview.description', 'Whether the company is getting where it wants to be, and what its numbers say.')}
        action={
          <>
            <Button variant="outline" onClick={() => window.print()} className="print:hidden">
              <Icon name="print" />
              {t('goals.overview.print', 'Print')}
            </Button>
            {canCreate && all.length > 0 && add}
          </>
        }
      />
      <GoalsTabs />

      {branches.length > 0 && (
        <div className="max-w-xs">
          <Choice
            id="goals-branch"
            label={t('goals.overview.for', 'For')}
            value={branch}
            onChange={setBranch}
            options={[{ value: ALL, label: t('goals.form.company', 'The whole company') }, ...branches.map((b) => ({ value: String(b.id), label: b.name }))]}
          />
        </div>
      )}

      <section className="space-y-3" aria-labelledby="goals-getting-there">
        <h2 id="goals-getting-there" className="text-lg font-semibold">
          {t('goals.overview.q1', 'Are we getting there?')}
        </h2>
        {goals.error ? (
          <LoadProblem forbidden={goals.forbidden} message={t('goals.goal.error.list', 'The goals could not be loaded.')} onRetry={() => void goals.refetch()} area={t('goals.area', 'goals and KPIs')} />
        ) : goals.loading && goals.data === null ? (
          <div className="h-40 animate-pulse rounded-lg bg-muted" aria-busy="true" />
        ) : chosen.length === 0 ? (
          <EmptyState
            title={t('goals.goal.empty.title', 'No goals yet')}
            description={
              canCreate
                ? t('goals.goal.empty.manager', 'Write down one thing the company wants to reach, by when, and how you will know. Its progress is then set against the time gone.')
                : t('goals.goal.empty.reader', 'The people who run this workspace set its goals. They appear here.')
            }
            action={canCreate ? add : undefined}
          />
        ) : (
          <>
            <ul className="flex flex-wrap gap-2" data-testid="goals-counts">
              {counts.map(([verdict, n]) => (
                <li key={verdict} className="flex items-center gap-2 rounded-lg border px-3 py-2">
                  <GoalVerdictBadge verdict={verdict} />
                  <bdi dir="ltr" className="font-mono text-sm tabular-nums">
                    {n}
                  </bdi>
                </li>
              ))}
            </ul>
            <GoalRows goals={sorted} testId="goals-overview" />
          </>
        )}
      </section>

      <section className="space-y-3" aria-labelledby="goals-business">
        <div className="flex flex-wrap items-baseline justify-between gap-3">
          <h2 id="goals-business" className="text-lg font-semibold">
            {t('goals.overview.q2', 'What is the business doing?')}
          </h2>
          <Link href="/goals/kpis" className="text-sm underline-offset-4 hover:underline print:hidden">
            {t('goals.overview.allKpis', 'All KPIs')}
          </Link>
        </div>
        {kpis.error ? (
          <LoadProblem forbidden={kpis.forbidden} message={t('goals.error.list', 'The KPIs could not be loaded.')} onRetry={() => void kpis.refetch()} area={t('goals.area', 'goals and KPIs')} />
        ) : watched.length === 0 ? (
          <p className="text-sm text-muted-foreground">{t('goals.overview.noKpis', 'No numbers are watched here yet.')}</p>
        ) : (
          <ul className="divide-y rounded-lg border">
            {watched.map((k) => (
              <li key={k.id}>
                <button type="button" className="flex min-h-12 w-full items-center justify-between gap-3 px-4 py-2 text-start hover:bg-muted/40" onClick={() => router.push(`/goals/kpis/${k.id}`)}>
                  <UserText className="min-w-0 font-medium">{localName(k.names, k.name)}</UserText>
                  <VerdictBadge verdict={k.verdict} />
                </button>
              </li>
            ))}
          </ul>
        )}
      </section>

      {adding && <NewGoalDialog onOpenChange={setAdding} onSaved={(goal) => router.push(`/goals/${goal.id}`)} />}
    </div>
  );
}
