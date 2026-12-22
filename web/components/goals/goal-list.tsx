'use client';

/**
 * Goals as rows (WHIT-1512, section 21's list page): a table on a computer,
 * a row to tap on a phone (PW.1). Each says whose it is, its progress against
 * the time gone, and the verdict; a percentage the person may not see is said
 * in words.
 */

import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { UserText } from '@/components/ui/user-text';
import type { Goal } from '@/lib/goals/api';
import { useTranslation } from '@whity/features/i18n';
import { GoalPercent, GoalProgressBar, GoalVerdictBadge, useLevelLabel, usePeriodText } from './goal-bits';

export function GoalRows({ goals, testId = 'goal-table' }: { goals: Goal[]; testId?: string }) {
  const t = useTranslation('admin');
  const router = useRouter();
  const level = useLevelLabel();
  const period = usePeriodText();

  return (
    <>
      <div className="hidden overflow-x-auto rounded-lg border sm:block">
        <table className="w-full text-sm" data-testid={testId}>
          <thead>
            <tr className="border-b bg-muted/40 [&>th]:h-12 [&>th]:px-3 [&>th]:font-medium">
              <th className="text-start">{t('goals.goal.col.goal', 'Goal')}</th>
              <th className="w-56 text-start">{t('goals.goal.col.progress', 'Progress against time')}</th>
              <th className="text-start">{t('goals.col.verdict', 'Result')}</th>
              <th className="text-start">{t('goals.col.owner', 'Owner')}</th>
            </tr>
          </thead>
          <tbody>
            {goals.map((g) => (
              <tr key={g.id} className="h-12 cursor-pointer border-b last:border-b-0 hover:bg-muted/40 [&>td]:px-3 [&>td]:py-2" onClick={() => router.push(`/goals/${g.id}`)} data-testid={`goal-row-${g.id}`}>
                <td>
                  <Link href={`/goals/${g.id}`} className="font-medium underline-offset-4 hover:underline" onClick={(e) => e.stopPropagation()}>
                    <UserText>{g.title}</UserText>
                  </Link>
                  <span className="block text-muted-foreground">
                    <UserText>{level(g)}</UserText>
                    {' · '}
                    {period(g)}
                  </span>
                </td>
                <td>
                  <div className="grid gap-1.5">
                    <GoalPercent goal={g} />
                    <GoalProgressBar goal={g} />
                  </div>
                </td>
                <td>
                  <GoalVerdictBadge verdict={g.verdict} />
                </td>
                <td>{g.owner ? <UserText>{g.owner.name}</UserText> : <span className="text-muted-foreground">{t('goals.form.noOwner', 'No owner')}</span>}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <ul className="divide-y rounded-lg border sm:hidden" data-testid={`${testId}-rows`}>
        {goals.map((g) => (
          <li key={g.id}>
            <Link href={`/goals/${g.id}`} className="grid min-h-16 gap-2 px-4 py-3">
              <span className="flex items-baseline justify-between gap-3">
                <UserText className="min-w-0 font-medium">{g.title}</UserText>
                <GoalPercent goal={g} className="font-medium" />
              </span>
              <GoalProgressBar goal={g} />
              <span className="flex items-center justify-between gap-3">
                <span className="text-sm text-muted-foreground">
                  <UserText>{level(g)}</UserText>
                </span>
                <GoalVerdictBadge verdict={g.verdict} />
              </span>
            </Link>
          </li>
        ))}
      </ul>
    </>
  );
}
