'use client';

/**
 * What the customer pays the providers over the first two years (WHIT-1487,
 * design section 44 §9.2, PQ.17): the sum, a year after that, a bar for each
 * month, and the months something moves to a larger size. The same numbers are
 * in a list, for people who don't read the bars.
 *
 * Shared by the builder, the proposal's own page and the customer's, so its
 * words are the customer's. One plan for each currency: they are never added.
 */

import { useState } from 'react';
import { Chart } from '@/components/lazy-heavy';
import { usePublicText } from '@/components/proposals/public-proposal';
import { UserText } from '@/components/ui/user-text';
import type { components } from '@whity/api-client';
import { Button } from '@whity/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@whity/ui/collapsible';
import { Icon } from '@whity/ui/icon';
import { currencyExponent, moneyText } from '@whity/ui/money/currency';
import { Money } from '@whity/ui/money/money';
import { useTranslation } from '@whity/features/i18n';

type Plan = components['schemas']['PublicProposal']['cost_plan'][number];

interface Cost {
  provider: string;
  moves: { month: number; items: Record<string, string> }[];
}

export function CostPlan({ plan, costs }: { plan: Plan[]; costs: Cost[] }) {
  const t = useTranslation('auth');
  const text = usePublicText();
  const moves = costs.flatMap((cost) => cost.moves.map((move) => ({ ...move, provider: cost.provider }))).sort((a, b) => a.month - b.month);
  if (plan.length === 0) return null;

  return (
    <div className="space-y-5 border-t border-border pt-4" data-testid="cost-plan">
      {plan.map((total) => (
        <PlanOf key={total.currency} total={total} />
      ))}
      {moves.length > 0 && (
        <ul className="space-y-1 text-sm text-muted-foreground" data-testid="cost-moves">
          {moves.map((move, i) => (
            <li key={i}>
              {t('proposal.plan.move', 'Month {month}: moves to a larger size,', { month: String(move.month) })} <UserText>{text(move.items)}</UserText> · <bdi>{move.provider}</bdi>
            </li>
          ))}
        </ul>
      )}
      {plan.some((total) => !total.complete) && (
        <p className="text-sm text-muted-foreground">{t('proposal.plan.partial', 'Without the prices that are not known yet: the provider quotes those.')}</p>
      )}
    </div>
  );
}

function PlanOf({ total }: { total: Plan }) {
  const t = useTranslation('auth');
  const [open, setOpen] = useState(false);
  const major = 10 ** currencyExponent(total.currency);
  const label = t('proposal.plan.months', 'What the providers charge each month, {currency}', { currency: total.currency });

  return (
    <div className="space-y-3">
      <dl className="grid gap-3 text-sm sm:grid-cols-2">
        <div>
          <dt className="text-muted-foreground">{t('proposal.plan.first', 'First 24 months')}</dt>
          <dd className="text-base font-semibold" data-testid={`plan-first-${total.currency}`}>
            <Money minor={total.first_24_minor} currency={total.currency} />
          </dd>
        </div>
        <div>
          <dt className="text-muted-foreground">{t('proposal.plan.after', 'A year after that')}</dt>
          <dd className="text-base font-semibold">
            <Money minor={total.yearly_after_minor} currency={total.currency} />
          </dd>
        </div>
      </dl>
      {total.first_24_minor > 0 && (
        <>
          <p className="text-sm text-muted-foreground">{label}</p>
          {/* Time runs from the left in both languages, as the amounts do. */}
          <div dir="ltr">
            <Chart
              type="bar"
              data={total.months.map((minor, i) => ({ month: String(i + 1), value: minor / major }))}
              xKey="month"
              series={[{ key: 'value', label, color: 1 }]}
              formatTooltip={(value) => moneyText(Math.round(value * major), total.currency)}
              height={180}
              legend={false}
              aria-label={label}
            />
          </div>
          <Collapsible open={open} onOpenChange={setOpen}>
            <CollapsibleTrigger asChild>
              <Button variant="ghost" size="sm" className="-ms-3">
                <Icon name={open ? 'chevron-up' : 'chevron-down'} />
                {t('proposal.plan.list', 'Month by month')}
              </Button>
            </CollapsibleTrigger>
            <CollapsibleContent>
              <ol className="grid gap-x-6 pt-2 text-sm sm:grid-cols-2" data-testid={`plan-months-${total.currency}`}>
                {total.months.map((minor, i) => (
                  <li key={i} className="flex items-baseline justify-between gap-4 border-b border-border py-2">
                    <span className="text-muted-foreground">{t('proposal.plan.month', 'Month {month}', { month: String(i + 1) })}</span>
                    <Money minor={minor} currency={total.currency} />
                  </li>
                ))}
              </ol>
            </CollapsibleContent>
          </Collapsible>
        </>
      )}
    </div>
  );
}
