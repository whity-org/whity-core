'use client';

/**
 * What an accepted proposal's options really took (WHIT-1485, design section
 * 44 §8): estimated, logged and the difference, each against its own time
 * code. Marking an option finished closes its code and lets it count in
 * Calibration; opening it again undoes that.
 */

import { useState } from 'react';
import { useLocalName } from '@/components/crm/deal-bits';
import { UserText } from '@/components/ui/user-text';
import { TaskaatState, type ProposalWork } from '@/components/proposals/phase-work';
import { hoursText } from '@/lib/proposals/api';
import { proposalDocumentsApi } from '@/lib/proposals/documents';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { AreaError } from '@whity/ui/page-states';
import { useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from './use-proposals-refusal';

/** Hours in digits, kept left to right inside Arabic. */
export function Hours({ minutes }: { minutes: number }) {
  return (
    <bdi dir="ltr" className="font-mono">
      {hoursText(minutes)}
    </bdi>
  );
}

/** "4 over", "2:30 under", or "as estimated". */
function Difference({ minutes }: { minutes: number }) {
  const t = useTranslation('admin');
  if (minutes === 0) return <>{t('proposals.logged.same', 'as estimated')}</>;
  const [before = '', after = ''] = (minutes > 0 ? t('proposals.logged.over', '{hours} over') : t('proposals.logged.under', '{hours} under')).split('{hours}');
  return (
    <span>
      {before}
      <Hours minutes={Math.abs(minutes)} />
      {after}
    </span>
  );
}

export function ProjectHours({ proposalId, work, canWrite }: { proposalId: number; work: ProposalWork; canWrite: boolean }) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const name = useLocalName();
  const [busy, setBusy] = useState<number | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const hours = work.data;

  const finish = async (itemId: number, finished: boolean) => {
    setBusy(itemId);
    setProblem(null);
    try {
      work.replace(await proposalDocumentsApi.finish(proposalId, itemId, finished));
    } catch (e) {
      setProblem(proposalsErrorText(e));
    } finally {
      setBusy(null);
    }
  };

  if (hours !== null && hours.items.length === 0) return null;

  return (
    <section className="space-y-3 rounded-lg border border-border p-5" data-testid="project-hours">
      <div>
        <h2 className="text-lg font-semibold">{t('proposals.logged.title', 'Hours')}</h2>
        <p className="text-sm text-muted-foreground">{t('proposals.logged.hint', 'Log time to each option’s code. Mark an option as finished when its work is done, so its hours help the next estimate.')}</p>
      </div>
      <TaskaatState proposalId={proposalId} work={work} canWrite={canWrite} />
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      {hours === null ? (
        work.error ? (
          <AreaError message={t('proposals.logged.error', 'The hours could not be loaded.')} retryLabel={t('proposals.tryAgain', 'Try again')} onRetry={work.retry} />
        ) : (
          <div className="h-12 animate-pulse rounded-md bg-muted" aria-busy="true" />
        )
      ) : (
        <ul className="divide-y divide-border">
          {hours.items.map((item) => (
            <li key={item.item_id} className="flex min-h-12 flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3" data-testid={`project-hours-${item.item_id}`}>
              <div className="min-w-0">
                <span className="flex flex-wrap items-center gap-2 font-medium">
                  <UserText>{name(item.names as Record<string, string>)}</UserText>
                  {item.finished_at !== null && <Badge variant="success">{t('proposals.logged.finished', 'Finished')}</Badge>}
                </span>
                <bdi dir="ltr" className="font-mono text-sm text-muted-foreground">
                  {item.code}
                </bdi>
              </div>
              <div className="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
                <span className="text-muted-foreground">
                  {t('proposals.logged.estimated', 'Estimated')} <Hours minutes={item.estimated_minutes} />
                </span>
                <span>
                  {t('proposals.logged.logged', 'Logged')} <Hours minutes={item.logged_minutes} />
                </span>
                {item.finished_at !== null && item.estimated_minutes > 0 && (
                  <span className="text-muted-foreground">
                    <Difference minutes={item.difference_minutes} />
                  </span>
                )}
                {canWrite && (
                  <Button
                    variant="outline"
                    size="sm"
                    loading={busy === item.item_id}
                    disabled={busy !== null}
                    onClick={() => void finish(item.item_id, item.finished_at === null)}
                    data-testid={`finish-${item.item_id}`}
                  >
                    {item.finished_at === null ? t('proposals.logged.finish', 'Mark as finished') : t('proposals.logged.reopen', 'Open again')}
                  </Button>
                )}
              </div>
            </li>
          ))}
          {hours.items.length > 1 && (
            <li className="flex min-h-12 flex-wrap items-center justify-between gap-4 py-3 text-sm font-semibold" data-testid="project-hours-total">
              {t('proposals.logged.total', 'All together')}
              <span className="flex flex-wrap gap-x-4">
                <span>
                  {t('proposals.logged.estimated', 'Estimated')} <Hours minutes={hours.estimated_minutes} />
                </span>
                <span>
                  {t('proposals.logged.logged', 'Logged')} <Hours minutes={hours.logged_minutes} />
                </span>
              </span>
            </li>
          )}
        </ul>
      )}
    </section>
  );
}
