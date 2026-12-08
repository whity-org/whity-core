'use client';

/**
 * How an hourly rate was made, line by line (WHIT-1485, design section 44
 * §7.2, PQ.11): costs ÷ hours, then the margin, then the rounding. The same
 * steps serve the rate being worked out, one that waits, and an earlier one.
 */

import type { ReactNode } from 'react';
import { useLocalName } from '@/components/crm/deal-bits';
import { Hours } from '@/components/proposals/project-hours';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { UserText } from '@/components/ui/user-text';
import { useFetch } from '@/hooks/useFetch';
import { percentText } from '@/lib/proposals/api';
import { proposalDocumentsApi, type ProposalCapacityEstimate, type ProposalRate, type ProposalRateMade } from '@/lib/proposals/documents';
import { AreaError } from '@whity/ui/page-states';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

/** "June 2026 to November 2026"; the months in digits where this workspace hides dates. */
export function usePeriodText(): (from: string, to: string) => string {
  const t = useTranslation('admin');
  const month = useMonthText();
  return (from, to) => (from.slice(0, 7) === to.slice(0, 7) ? month(from) : t('proposals.rate.period', '{from} to {to}', { from: month(from), to: month(to) }));
}

/** A month or a day in it → "June 2026". */
export function useMonthText(): (value: string) => string {
  const dates = useDateDisplay();
  return (value) => dates.calendarLabel(`${value.slice(0, 7)}-15T12:00:00Z`, 'monthYear') ?? value.slice(0, 7);
}

export interface RateSteps {
  costs_minor: number;
  billable_minutes: number;
  estimate: ProposalCapacityEstimate | null;
  cost_per_hour_minor: number | null;
  margin_bp: number | null;
  markup_bp: number | null;
  before_rounding_minor: number | null;
  step_minor: number;
  rate_minor: number | null;
}

/** Each step with its figure; what isn't known yet shows a dash. */
export function RateStepsList({ steps, currency }: { steps: RateSteps; currency: string }) {
  const t = useTranslation('admin');
  const money = (minor: number | null): ReactNode => (minor === null ? '–' : <Money minor={minor} currency={currency} />);
  return (
    <dl className="space-y-2 text-sm" data-testid="rate-steps">
      <Step label={t('proposals.rate.step.costs', 'Costs')}>{money(steps.costs_minor)}</Step>
      <Step label={steps.estimate === null ? t('proposals.rate.step.hours', 'Divided by billable hours') : t('proposals.rate.step.estimatedHours', 'Divided by estimated hours')}>
        <Hours minutes={steps.billable_minutes} />
      </Step>
      <Step label={t('proposals.rate.step.cost', 'An hour costs you')}>{money(steps.cost_per_hour_minor)}</Step>
      <Step label={steps.margin_bp === null ? t('proposals.rate.step.noMargin', 'With your margin') : t('proposals.rate.step.margin', 'With a {percent}% margin', { percent: percentText(steps.margin_bp) })}>
        {money(steps.before_rounding_minor)}
      </Step>
      <Step label={t('proposals.rate.step.rounded', 'Rounded up to the next')}>{money(steps.step_minor)}</Step>
      <Step label={t('proposals.rate.step.rate', 'An hour costs the customer')} total>
        {money(steps.rate_minor)}
      </Step>
    </dl>
  );
}

function Step({ label, total = false, children }: { label: string; total?: boolean; children: ReactNode }) {
  return (
    <div className={`flex items-baseline justify-between gap-4 ${total ? 'border-t border-border pt-2 text-base font-semibold' : ''}`}>
      <dt className={total ? undefined : 'text-muted-foreground'}>{label}</dt>
      <dd>{children}</dd>
    </div>
  );
}

/** The billable hours each person logged. */
export function PeopleHours({ people }: { people: ProposalRateMade['people'] }) {
  const t = useTranslation('admin');
  if (people.length === 0) return <p className="text-sm text-muted-foreground">{t('proposals.rate.nobodyLogged', 'Nobody logged billable time in these months.')}</p>;
  return (
    <ul className="divide-y divide-border text-sm" data-testid="rate-people">
      {people.map((person) => (
        <li key={person.profile_id} className="flex min-h-10 items-center justify-between gap-4 py-2">
          <UserText>{person.name ?? t('proposals.rate.formerMember', 'Former member')}</UserText>
          <Hours minutes={person.billable_minutes} />
        </li>
      ))}
    </ul>
  );
}

/** "2 people, 40 hours a week, 26 weeks, 60% billable". */
export function EstimateText({ estimate }: { estimate: ProposalCapacityEstimate }) {
  const t = useTranslation('admin');
  return (
    <>
      {t('proposals.rate.estimateLine', 'People: {people}. Hours a week: {hours}. Weeks: {weeks}. Paid for by customers: {percent}%.', {
        people: estimate.people,
        hours: estimate.hours_a_week,
        weeks: estimate.weeks,
        percent: percentText(estimate.billable_share_bp),
      })}
    </>
  );
}

/** A kept working: what an earlier or waiting rate was made from. */
export function RateMade({ rate }: { rate: ProposalRate }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const made = useFetch(() => proposalDocumentsApi.rateMade(rate.id), [rate.id]);
  if (made.error) {
    return <AreaError message={t('proposals.rate.madeError', 'How it was made could not be loaded.')} retryLabel={t('proposals.tryAgain', 'Try again')} onRetry={made.refetch} />;
  }
  if (made.data === null) return <div className="h-32 animate-pulse rounded-md bg-muted" aria-busy="true" />;
  return (
    <div className="space-y-5" data-testid="rate-made">
      <RateStepsList steps={made.data} currency={rate.currency} />
      <div>
        <h3 className="font-medium">{t('proposals.rate.costs', 'Costs counted')}</h3>
        <ul className="divide-y divide-border text-sm">
          {made.data.accounts.map((account) => (
            <li key={account.account_id} className="flex min-h-10 items-center justify-between gap-4 py-2">
              <UserText>{name(account.names as Record<string, string>, account.name)}</UserText>
              <Money minor={account.amount_minor} currency={rate.currency} />
            </li>
          ))}
        </ul>
      </div>
      <div>
        <h3 className="font-medium">{t('proposals.rate.hours', 'Billable hours')}</h3>
        {made.data.estimate === null ? (
          <PeopleHours people={made.data.people} />
        ) : (
          <p className="text-sm text-muted-foreground">
            <EstimateText estimate={made.data.estimate} />
          </p>
        )}
      </div>
    </div>
  );
}

export function RateMadeDialog({ rate, onClose }: { rate: ProposalRate; onClose: () => void }) {
  const t = useTranslation('admin');
  const period = usePeriodText();
  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent data-testid="rate-made-dialog">
        <DialogHeader>
          <DialogTitle>{t('proposals.rate.made', 'How it was made')}</DialogTitle>
          <DialogDescription>{rate.period_from !== null && rate.period_to !== null ? period(rate.period_from, rate.period_to) : ''}</DialogDescription>
        </DialogHeader>
        <RateMade rate={rate} />
      </DialogContent>
    </Dialog>
  );
}
