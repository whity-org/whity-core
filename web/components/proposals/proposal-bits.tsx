'use client';

/**
 * Small pieces a proposal's pages share (WHIT-1481, design section 44 §5.3,
 * §9.2): its state as a badge, the totals in their fixed order, what the
 * providers charge, and text a person wrote in both languages.
 */

import { useUnitLabel } from '@/components/proposals/bits';
import { CostPlan } from '@/components/proposals/cost-plan';
import { useLocalName } from '@/components/crm/deal-bits';
import type { ReactNode } from 'react';
import { UserText } from '@/components/ui/user-text';
import { percentText } from '@/lib/proposals/api';
import { totalRows, type Proposal, type ProposalRunningCost, type ProposalStatus, type ProposalTotals, type TotalKey } from '@/lib/proposals/documents';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

export function useProposalStatusLabel(): (status: string) => string {
  const t = useTranslation('admin');
  return (status) => {
    switch (status) {
      case 'draft':
        return t('sales.status.draft', 'Draft');
      case 'waiting_approval':
        return t('sales.status.waiting', 'Waiting for approval');
      case 'ready':
        return t('sales.status.ready', 'Ready to send');
      case 'sent':
        return t('sales.status.sent', 'Sent');
      case 'partly_accepted':
        return t('proposals.status.partly', 'Partly accepted');
      case 'accepted':
        return t('sales.status.accepted', 'Accepted');
      case 'declined':
        return t('sales.status.declined', 'Declined');
      case 'expired':
        return t('sales.status.expired', 'Expired');
      default:
        return t('sales.status.cancelled', 'Withdrawn');
    }
  };
}

export function ProposalStatusBadge({ status }: { status: ProposalStatus | string }) {
  const label = useProposalStatusLabel()(status);
  const variant =
    status === 'accepted'
      ? 'success'
      : status === 'declined'
        ? 'destructive'
        : status === 'waiting_approval' || status === 'expired'
          ? 'warning'
          : status === 'sent' || status === 'ready' || status === 'partly_accepted'
            ? 'info'
            : 'outline';
  return (
    <Badge variant={variant} className={status === 'draft' ? 'border-dashed' : undefined} data-testid="proposal-status">
      {label}
    </Badge>
  );
}

/** What stops a draft from going out, in the reader's language, each once. */
export function useProposalProblems(): (proposal: Proposal) => string[] {
  const t = useTranslation('admin');
  return (proposal) => {
    const lines = proposal.problems.flatMap((problem) => {
      switch (problem.code) {
        case 'no_items':
          return [t('proposals.problem.noItems', 'Pick at least one option.')];
        case 'no_rate':
          return [t('proposals.problem.noRate', 'Set the hourly rate in the catalog, then use it here.')];
        case 'tax_over':
          return [t('proposals.problem.taxOver', 'Its sales tax can’t be used any more. Choose another tax in Details.')];
        case 'not_a_customer':
          return [t('proposals.problem.notCustomer', 'Mark {name} as a customer on their contact page.', { name: proposal.contact_name })];
        case 'valid_until':
          return [t('proposals.problem.validUntil', 'Its last day has passed. Choose a later one in Details.')];
        case 'price_missing':
          return proposal.running_costs
            .filter((cost) => cost.missing_price && !cost.provider_quoted)
            .map((cost) => t('proposals.problem.price', 'Fill in the price of {provider} under Running costs, or let the provider quote it.', { provider: cost.provider }));
        case 'no_size':
          return proposal.running_costs
            .filter((cost) => cost.too_small && !cost.provider_quoted)
            .map((cost) => t('proposals.problem.noSize', 'No size of {provider} in the price book is large enough. Add a larger one, or let the provider quote it.', { provider: cost.provider }));
        case 'terms_language':
          return [t('proposals.problem.terms', 'Write the terms in the customer’s language too, in Details.')];
        default:
          return [problem.message];
      }
    });
    return [...new Set(lines)];
  };
}

/** `taxOver`: the draft's tax can't be used any more, so there is no total with tax to show. */
export function ProposalTotalsList({ totals, taxBp, currency, taxOver = false }: { totals: ProposalTotals; taxBp: number; currency: string; taxOver?: boolean }) {
  const t = useTranslation('admin');
  const label: Record<TotalKey, string> = {
    built_alone: t('proposals.total.alone', 'Each option built on its own'),
    reuse: t('proposals.total.shared', 'Shared work, charged once'),
    credit: t('proposals.total.credit', 'Credit for earlier work'),
    care: t('proposals.total.care', 'First year of care'),
    net: t('proposals.total.net', 'Price before tax'),
    tax: t('proposals.total.tax', 'Sales tax {percent}%', { percent: percentText(taxBp) }),
    total: taxOver ? t('proposals.total.withoutTax', 'Total without tax') : t('proposals.total.total', 'Total with tax'),
  };
  return (
    <dl className="space-y-2 text-sm" data-testid="proposal-totals">
      {totalRows(totals, taxBp).map((row) => (
        <div
          key={row.key}
          className={`flex items-baseline justify-between gap-4 ${row.key === 'total' ? 'border-t border-border pt-2 text-base font-semibold' : ''}`}
          data-testid={`total-${row.key}`}
        >
          <dt className={row.key === 'total' ? undefined : 'text-muted-foreground'}>{label[row.key]}</dt>
          <dd>
            <Money minor={row.minor} currency={currency} />
          </dd>
        </div>
      ))}
      {taxOver && (
        <p className="text-destructive" role="status" data-testid="proposal-tax-over">
          {t('proposals.total.taxOver', 'No tax is counted here. The tax this proposal had can’t be used any more; choose another in Details.')}
        </p>
      )}
    </dl>
  );
}

/** Paid by the customer to the providers; never in the total. */
export function RunningCosts({
  costs,
  plan,
  inputs,
  onFill,
  onProviderQuoted,
  busy = false,
}: {
  costs: ProposalRunningCost[];
  /** The months together, for each currency. */
  plan: Proposal['cost_plan'];
  /** What they are worked out from, where it can be changed. */
  inputs?: ReactNode;
  /** Opens the price to fill in; only for people who may. */
  onFill?: (priceEntryId: number) => void;
  /** Marks a price as quoted by the provider, or not. */
  onProviderQuoted?: (priceEntryId: number, quoted: boolean) => void;
  busy?: boolean;
}) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const unit = useUnitLabel();
  const dates = useDateDisplay();

  return (
    <section className="space-y-3 rounded-lg border border-border p-5" data-testid="running-costs">
      <div>
        <h2 className="text-lg font-semibold">{t('proposals.costs.title', 'Running costs')}</h2>
        <p className="text-sm text-muted-foreground">{t('proposals.costs.hint', 'The customer pays these to the providers. They are not in our total.')}</p>
      </div>
      {costs.length === 0 ? (
        <p className="text-sm">{t('proposals.costs.none', 'No outside services are needed.')}</p>
      ) : (
        <ul className="divide-y divide-border">
          {costs.map((cost) => (
            <li key={cost.price_entry_id} className="flex min-h-12 flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3" data-testid={`cost-${cost.price_entry_id}`}>
              <div className="min-w-0">
                <UserText className="block font-medium">
                  {name(cost.items as Record<string, string>)} · {cost.provider}
                </UserText>
                <span className="text-sm text-muted-foreground">
                  {cost.provider_quoted
                    ? t('proposals.costs.quoted', 'Printed as “Quoted by the provider”')
                    : cost.checked_on
                      ? t('proposals.costs.checked', 'Price checked on {date}', { date: dates.date(cost.checked_on) ?? '' })
                      : t('proposals.costs.notChecked', 'Never checked')}
                </span>
                {cost.stale && !cost.provider_quoted && (
                  <Badge variant="warning" className="ms-2">
                    {t('proposals.costs.stale', 'Check it again')}
                  </Badge>
                )}
              </div>
              <div className="flex flex-wrap items-center gap-3 text-sm">
                {cost.too_small && !cost.provider_quoted && <Badge variant="warning">{t('proposals.costs.tooSmall', 'No size is large enough')}</Badge>}
                {cost.missing_price && !cost.provider_quoted ? (
                  <Badge variant="warning">{t('proposals.costs.missing', 'Price to fill in')}</Badge>
                ) : (
                  cost.price_minor !== null &&
                  !cost.provider_quoted && (
                    <span>
                      {cost.quantity > 1 && (
                        <bdi dir="ltr" className="font-mono">
                          {cost.quantity} ×{' '}
                        </bdi>
                      )}
                      <Money minor={cost.price_minor} currency={cost.currency} /> {unit(cost.unit)}
                    </span>
                  )
                )}
                {onFill && (cost.missing_price || cost.stale) && !cost.provider_quoted && (
                  <Button variant="outline" size="sm" disabled={busy} onClick={() => onFill(cost.price_entry_id)}>
                    {cost.missing_price ? t('proposals.costs.fill', 'Fill it in') : t('proposals.costs.check', 'Check the price')}
                  </Button>
                )}
                {onProviderQuoted && (cost.missing_price || cost.too_small || cost.provider_quoted) && (
                  <Button variant="outline" size="sm" disabled={busy} onClick={() => onProviderQuoted(cost.price_entry_id, !cost.provider_quoted)}>
                    {cost.provider_quoted ? t('proposals.costs.useBook', 'Use our price book') : t('proposals.costs.providerQuotes', 'The provider quotes it')}
                  </Button>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}
      {costs.length > 0 && inputs}
      <CostPlan plan={plan} costs={costs} />
    </section>
  );
}

/** What an option covers: includes, not included and accepted limits, in the reader's language. */
export function OptionScope({ version }: { version: { includes?: unknown; excludes?: unknown; limits?: unknown } }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const parts = [
    { key: 'includes', label: t('proposals.scope.includes', 'Includes'), text: name(version.includes as Record<string, string>) },
    { key: 'excludes', label: t('proposals.scope.excludes', 'Not included'), text: name(version.excludes as Record<string, string>) },
    { key: 'limits', label: t('proposals.scope.limits', 'Accepted limits'), text: name(version.limits as Record<string, string>) },
  ].filter((part) => part.text !== '');
  if (parts.length === 0) return <p className="text-sm text-muted-foreground">{t('proposals.scope.none', 'Nothing more is written about it.')}</p>;

  return (
    <dl className="space-y-3 text-sm">
      {parts.map((part) => (
        <div key={part.key}>
          <dt className="font-medium">{part.label}</dt>
          <dd>
            <UserText className="block whitespace-pre-line text-muted-foreground">{part.text}</UserText>
          </dd>
        </div>
      ))}
    </dl>
  );
}
