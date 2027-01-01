'use client';

/**
 * /sales/proposals/calibration (WHIT-1485, design section 44 §8, PQ.14): what
 * finished projects really took, against each option's usual hours. An option
 * shows once three of its projects have finished in the last year. When they
 * keep missing, better hours are suggested, and a person makes them the usual
 * ones or leaves them for now. Proposals already made keep their hours.
 */

import { useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Hours } from '@/components/proposals/project-hours';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { PROPOSALS_READ, hoursText } from '@/lib/proposals/api';
import { PROPOSALS_RATES, proposalDocumentsApi, type ProposalCalibratedOption } from '@/lib/proposals/documents';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@whity/ui/collapsible';
import { Icon } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from '@/components/proposals/use-proposals-refusal';

export default function CalibrationPage() {
  const t = useTranslation('admin');
  const { has, loading: accessLoading } = useCapabilities();
  const options = useFetch(() => proposalDocumentsApi.calibration(), []);

  if (!accessLoading && !has(PROPOSALS_READ)) {
    return <NoAccess area={t('proposals.pageArea', 'proposals')} permission={PROPOSALS_READ} />;
  }

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[{ label: t('sales.tab.proposals', 'Proposals'), href: '/sales/proposals' }, { label: t('proposals.calibration.title', 'Calibration') }]}
          />
        }
        title={t('proposals.calibration.title', 'Calibration')}
        description={t('proposals.calibration.description', 'What finished projects took, against the hours you usually plan for each option.')}
      />
      <SalesTabs current="proposals" />

      {options.error ? (
        <LoadProblem
          forbidden={options.forbidden}
          message={t('proposals.calibration.error', 'The finished work could not be loaded.')}
          onRetry={options.refetch}
          area={t('proposals.pageArea', 'proposals')}
        />
      ) : options.data === null ? (
        <div className="h-48 animate-pulse rounded-lg bg-muted" aria-busy="true" />
      ) : options.data.length === 0 ? (
        <div className="rounded-lg border border-border p-8 text-center" data-testid="calibration-empty">
          <p className="font-medium">{t('proposals.calibration.empty', 'Not enough finished work yet')}</p>
          <p className="mt-1 text-sm text-muted-foreground">
            {t('proposals.calibration.emptyHint', 'An option shows here once three of its projects have finished in the last year. Log time to its code, and mark it as finished on the proposal.')}
          </p>
        </div>
      ) : (
        <ul className="space-y-4">
          {options.data.map((option) => (
            <CalibratedOption key={option.option_id} option={option} canDecide={has(PROPOSALS_RATES)} onDecided={options.refetchSilent} />
          ))}
        </ul>
      )}
    </div>
  );
}

function CalibratedOption({ option, canDecide, onDecided }: { option: ProposalCalibratedOption; canDecide: boolean; onDecided: () => Promise<unknown> }) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const name = useLocalName();
  const dates = useDateDisplay();
  const toast = useToast();
  const [busy, setBusy] = useState<'accept' | 'dismiss' | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const label = name(option.names as Record<string, string>, option.key);
  const suggested = option.suggested_minutes;

  const decide = async (what: 'accept' | 'dismiss', work: () => Promise<unknown>, done: string) => {
    setBusy(what);
    setProblem(null);
    try {
      await work();
      toast.addToast(done, 'success');
      await onDecided();
    } catch (e) {
      setProblem(proposalsErrorText(e));
    } finally {
      setBusy(null);
    }
  };

  return (
    <li className="space-y-4 rounded-lg border border-border p-5" data-testid={`calibration-${option.option_id}`}>
      <div>
        <h2 className="text-lg font-semibold">
          <UserText>{label}</UserText>
        </h2>
        <p className="text-sm text-muted-foreground">
          {option.overrun_bp === null || Math.abs(option.overrun_bp) < 100
            ? t('proposals.calibration.onTarget', 'It usually takes what was estimated.')
            : option.overrun_bp > 0
              ? t('proposals.calibration.over', 'It usually takes {percent}% more than estimated.', { percent: Math.round(option.overrun_bp / 100) })
              : t('proposals.calibration.under', 'It usually takes {percent}% less than estimated.', { percent: Math.round(-option.overrun_bp / 100) })}
        </p>
      </div>
      <dl className="grid grid-cols-2 gap-4 text-sm sm:grid-cols-3">
        <div>
          <dt className="text-muted-foreground">{t('proposals.calibration.usual', 'Usual hours now')}</dt>
          <dd className="text-base">
            <Hours minutes={option.default_minutes} />
          </dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t('proposals.calibration.middle', 'It usually took')}</dt>
          <dd className="text-base">
            <Hours minutes={option.median_minutes} />
          </dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t('proposals.calibration.range', 'Shortest to longest')}</dt>
          <dd className="text-base">
            <bdi dir="ltr" className="font-mono">
              {hoursText(option.lowest_minutes)} – {hoursText(option.highest_minutes)}
            </bdi>
          </dd>
        </div>
      </dl>

      {suggested !== null && (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-md border border-dashed border-input p-4" data-testid={`calibration-suggested-${option.option_id}`}>
          <p>{t('proposals.calibration.suggested', 'Suggested: {hours} hours for new proposals.', { hours: hoursText(suggested) })}</p>
          {canDecide && (
            <div className="flex flex-wrap gap-2">
              <Button
                variant="outline"
                size="sm"
                loading={busy === 'dismiss'}
                disabled={busy !== null}
                data-testid={`calibration-dismiss-${option.option_id}`}
                onClick={() =>
                  void decide(
                    'dismiss',
                    () => proposalDocumentsApi.dismissHours(option.option_id),
                    t('proposals.calibration.dismissed', 'Left as it is. It comes back once another project finishes.')
                  )
                }
              >
                {t('proposals.calibration.notNow', 'Not now')}
              </Button>
              <Button
                variant="outline"
                size="sm"
                loading={busy === 'accept'}
                disabled={busy !== null}
                data-testid={`calibration-accept-${option.option_id}`}
                onClick={() =>
                  void decide(
                    'accept',
                    () => proposalDocumentsApi.acceptHours(option.option_id, suggested),
                    t('proposals.calibration.accepted', '{name} now usually takes {hours} hours.', { name: label, hours: hoursText(suggested) })
                  )
                }
              >
                {t('proposals.calibration.accept', 'Make it the usual hours')}
              </Button>
            </div>
          )}
        </div>
      )}
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      <Collapsible>
        <CollapsibleTrigger asChild>
          <Button variant="ghost" size="sm">
            <Icon name="chevron-down" size={16} />
            {t('proposals.calibration.behind', 'The finished projects behind it: {count}', { count: option.finished_count })}
          </Button>
        </CollapsibleTrigger>
        <CollapsibleContent>
          <ul className="divide-y divide-border text-sm">
            {option.items.map((item) => (
              <li key={item.item_id} className="flex min-h-12 flex-wrap items-center justify-between gap-x-4 gap-y-1 py-2">
                <span className="min-w-0">
                  <Link href={`/sales/proposals/${item.proposal_id}`} className="font-medium text-link hover:underline">
                    <UserText>{item.title}</UserText>
                  </Link>
                  <span className="block text-muted-foreground">
                    <UserText>{item.contact_name}</UserText>
                    {dates.date(item.finished_at) !== null && ` · ${t('proposals.calibration.finishedOn', 'finished on {date}', { date: dates.date(item.finished_at) ?? '' })}`}
                  </span>
                </span>
                <span className="flex gap-x-4">
                  <span className="text-muted-foreground">
                    {t('proposals.logged.estimated', 'Estimated')} <Hours minutes={item.estimated_minutes} />
                  </span>
                  <span>
                    {t('proposals.logged.logged', 'Logged')} <Hours minutes={item.logged_minutes} />
                  </span>
                </span>
              </li>
            ))}
          </ul>
        </CollapsibleContent>
      </Collapsible>
    </li>
  );
}
