'use client';

/**
 * A proposal as its customer reads and answers it (WHIT-1482, WHIT-1487,
 * design section 44 §10.3): on the page its link opens, and in their own area.
 *
 * Each phase with its options, what each covers and its price, the total, what
 * the providers charge month by month, the terms and the PDF. Each phase is
 * accepted or declined on its own (PQ.16): their name, a tick, and a drawn
 * signature when the workspace asks for one.
 *
 * The words ticked are the ones the server keeps as the record, so they are
 * written here exactly as `ProposalAnswers::consent()` has them.
 */

import { useState, type ReactNode } from 'react';
import { OutcomeIcon, type OutcomeTone } from '@/components/auth/public-outcome';
import { SignaturePad, pointCount, type SignatureAppearance } from '@/components/documents/signature-drawing';
import { CostPlan } from '@/components/proposals/cost-plan';
import { ProposalHeading, ScopeToggle, usePublicText } from '@/components/proposals/public-proposal';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import type { components } from '@whity/api-client';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Card, CardContent } from '@whity/ui/card';
import { Checkbox } from '@whity/ui/checkbox';
import { Icon, type IconName } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Textarea } from '@whity/ui/textarea';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';

type Schemas = components['schemas'];
export type CustomerProposal = Omit<Schemas['PublicProposal'], 'workspace'>;
type Phase = CustomerProposal['phases'][number];
type Total = CustomerProposal['totals'][number];
type Answered = Promise<{ data?: unknown; response: Response }>;

/** How an answer is sent, and where the PDF is: by the link, or in the customer's own area. */
interface Answering {
  proposal: CustomerProposal;
  business: string;
  pdfHref: string;
  /** Their name, when we know it. */
  customerName?: string;
  accept: (phaseId: number, body: { name: string; agreed: true; language: 'en' | 'ar'; signature?: Record<string, unknown> }) => Answered;
  decline: (phaseId: number, body: { name: string; reason: string }) => Answered;
  onAnswered: (next: CustomerProposal) => void;
}

export function ProposalView(props: Answering) {
  const { proposal, pdfHref } = props;
  const t = useTranslation('auth');
  const text = usePublicText();
  const dates = useDateDisplay();
  const business = props.business || t('quote.theBusiness', 'the business');
  const firstOpen = proposal.phases.find((phase) => phase.status === 'sent');
  const several = proposal.phases.length > 1;

  return (
    <div className="space-y-6">
      <ProposalHeading business={business} number={proposal.number} title={proposal.title}>
        <p className="text-muted-foreground">
          {t('quote.for', 'For {customer} · valid until {date}', { customer: proposal.customer, date: dates.date(proposal.valid_until) ?? '' })}
        </p>
      </ProposalHeading>

      {proposal.has_pdf && (
        <div className="flex justify-center">
          <Button variant="outline" asChild>
            <a href={pdfHref} target="_blank" rel="noreferrer" data-testid="proposal-pdf">
              <Icon name="download" />
              {t('proposal.pdf', 'Open the PDF')}
            </a>
          </Button>
        </div>
      )}

      {firstOpen && several && (
        <p className="text-center text-muted-foreground">
          {t('proposal.eachPhase', 'You can accept each phase on its own. Accepting one doesn’t commit you to the next.')}
        </p>
      )}

      {proposal.phases.map((phase) => (
        <PhaseCard key={phase.id} {...props} business={business} phase={phase} main={phase === firstOpen} />
      ))}

      {several && (
        <Card>
          <CardContent className="space-y-3 py-5">
            <h2 className="text-lg font-semibold">{t('proposal.allPhases', 'All phases together')}</h2>
            <Totals rows={proposal.totals} currency={proposal.currency} testId="proposal-public-totals" />
          </CardContent>
        </Card>
      )}

      {proposal.running_costs.length > 0 && (
        <Card>
          <CardContent className="space-y-3 py-5" data-testid="proposal-public-costs">
            <div>
              <h2 className="text-lg font-semibold">{t('proposal.costs', 'Running costs')}</h2>
              <p className="text-sm text-muted-foreground">{t('proposal.costsHint', 'You pay these to the providers. They are not in our total.')}</p>
            </div>
            <ul className="divide-y divide-border">
              {proposal.running_costs.map((cost, i) => (
                <li key={i} className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3 text-sm">
                  <span>
                    <UserText className="font-medium">{text(cost.items)}</UserText>
                    {' · '}
                    {cost.source_url ? (
                      <a href={cost.source_url} target="_blank" rel="noreferrer" className="text-primary underline-offset-4 hover:underline">
                        <bdi>{cost.provider}</bdi>
                      </a>
                    ) : (
                      <bdi>{cost.provider}</bdi>
                    )}
                  </span>
                  <span className="sm:text-end">
                    <bdi>{text(cost.price)}</bdi>
                    {cost.checked_on && (
                      <span className="block text-muted-foreground">{t('proposal.costChecked', 'Checked on {date}', { date: dates.date(cost.checked_on) ?? '' })}</span>
                    )}
                  </span>
                </li>
              ))}
            </ul>
            <CostPlan plan={proposal.cost_plan} costs={proposal.running_costs} />
          </CardContent>
        </Card>
      )}

      <Card>
        <CardContent className="space-y-3 py-5">
          <h2 className="text-lg font-semibold">{t('quote.terms', 'Terms')}</h2>
          <ol className="list-decimal space-y-2 ps-5 text-sm text-muted-foreground" data-testid="proposal-public-terms">
            {proposal.terms.map((term, i) => (
              <li key={i}>
                <UserText className="whitespace-pre-line">{text(term)}</UserText>
              </li>
            ))}
          </ol>
        </CardContent>
      </Card>
    </div>
  );
}

function Totals({ rows, currency, testId }: { rows: Total[]; currency: string; testId?: string }) {
  const text = usePublicText();
  return (
    <dl className="space-y-2 text-sm" data-testid={testId}>
      {rows.map((row) => (
        <div key={row.key} className={`flex items-baseline justify-between gap-4 ${row.key === 'total' ? 'border-t border-border pt-2 text-base font-semibold' : ''}`}>
          <dt className={row.key === 'total' ? undefined : 'text-muted-foreground'}>{text({ en: row.en, ar: row.ar })}</dt>
          <dd>
            <Money minor={row.minor} currency={currency} />
          </dd>
        </div>
      ))}
    </dl>
  );
}

/** `main`: the first phase still waiting, where the page's one filled button is. */
function PhaseCard({ phase, main, ...props }: Answering & { phase: Phase; main: boolean }) {
  const { proposal, business } = props;
  const t = useTranslation('auth');
  const text = usePublicText();
  const [answer, setAnswer] = useState<'accept' | 'decline' | null>(null);
  const name = text(phase.names);

  return (
    <Card>
      <CardContent className="p-0" data-testid={`phase-${phase.id}`}>
        {name !== '' && (
          <h2 className="px-5 pt-5 text-lg font-semibold">
            <UserText>{name}</UserText>
          </h2>
        )}
        <ul className="divide-y divide-border">
          {phase.options.map((option, i) => (
            <li key={i} className="px-5 py-4">
              <div className="flex items-start justify-between gap-4">
                <div className="min-w-0">
                  <h3 className="font-medium">
                    <UserText>{text(option.names)}</UserText>
                  </h3>
                  <UserText className="block text-sm text-muted-foreground">{text(option.summary)}</UserText>
                </div>
                <span className="shrink-0 text-end">
                  <Money minor={option.price_minor} currency={proposal.currency} />
                  {option.price_minor !== option.list_price_minor && (
                    <span className="block text-sm text-muted-foreground">
                      <span className="sr-only">{t('proposal.before', 'Before')} </span>
                      <s>
                        <Money minor={option.list_price_minor} currency={proposal.currency} />
                      </s>
                    </span>
                  )}
                </span>
              </div>
              {(option.reuse_minor > 0 || option.credit_minor > 0) && (
                <p className="text-sm text-muted-foreground">
                  {option.reuse_minor > 0 && t('proposal.shared', 'Less, because it shares work with another option.')}{' '}
                  {option.credit_minor > 0 && t('proposal.credit', 'Less, because you already paid for part of it.')}
                </p>
              )}
              <ScopeToggle option={option} />
            </li>
          ))}
        </ul>
        <div className="space-y-4 border-t border-border px-5 py-4">
          <Totals rows={phase.totals} currency={proposal.currency} />
          <PhaseState phase={phase} business={business} proposal={proposal} />
          {phase.status === 'sent' &&
            (answer === null ? (
              <div className="flex flex-col gap-2 sm:flex-row-reverse">
                <Button size="lg" variant={main ? 'default' : 'outline'} onClick={() => setAnswer('accept')} data-testid={`accept-${phase.id}`}>
                  {name === '' ? t('proposal.accept', 'Accept the proposal') : t('proposal.acceptPhase', 'Accept this phase')}
                </Button>
                <Button size="lg" variant="outline" onClick={() => setAnswer('decline')} data-testid={`decline-${phase.id}`}>
                  {t('quote.decline', 'Decline')}
                </Button>
              </div>
            ) : (
              <AnswerForm {...props} phase={phase} answer={answer} onBack={() => setAnswer(null)} />
            ))}
        </div>
      </CardContent>
    </Card>
  );
}

function PhaseState({ phase, business, proposal }: { phase: Phase; business: string; proposal: CustomerProposal }) {
  const t = useTranslation('auth');
  const dates = useDateDisplay();
  const date = dates.date(phase.decided_at ?? '') ?? '';
  switch (phase.status) {
    case 'accepted':
    case 'converted':
      return (
        <StateLine tone="ok" icon="check">
          {phase.decided_by_name
            ? t('quote.accepted', 'Accepted by {name} on {date}. {business} will be in touch.', { name: phase.decided_by_name, date, business })
            : t('quote.acceptedNoName', 'Accepted. {business} will be in touch.', { business })}
        </StateLine>
      );
    case 'declined':
      return (
        <StateLine tone="muted" icon="close">
          {t('quote.declined', 'Declined on {date}. Thank you for letting {business} know.', { date, business })}
        </StateLine>
      );
    case 'expired':
      return (
        <StateLine tone="warn" icon="clock">
          {t('proposal.expired', 'This was valid until {date}. Ask {business} for a new proposal.', { date: dates.date(proposal.valid_until) ?? '', business })}
        </StateLine>
      );
    case 'cancelled':
      return (
        <StateLine tone="muted" icon="close">
          {t('proposal.withdrawn', '{business} has withdrawn this. Ask them if you still need it.', { business })}
        </StateLine>
      );
    default:
      return null;
  }
}

function StateLine({ tone, icon, children }: { tone: OutcomeTone; icon: IconName; children: ReactNode }) {
  return (
    <div className="flex items-center gap-3" role="status">
      <OutcomeIcon name={icon} tone={tone} className="size-10 shrink-0" />
      <p>{children}</p>
    </div>
  );
}

function AnswerForm({
  proposal,
  phase,
  business,
  customerName = '',
  answer,
  accept,
  decline,
  onBack,
  onAnswered,
}: Answering & { phase: Phase; answer: 'accept' | 'decline'; onBack: () => void }) {
  const t = useTranslation('auth');
  const text = usePublicText();
  const arabic = useLanguageCode() === 'ar';
  const [name, setName] = useState(customerName);
  const [agreed, setAgreed] = useState(false);
  const [signature, setSignature] = useState<SignatureAppearance | null>(null);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const phaseName = text(phase.names);

  const missing = (): string | null => {
    if (answer === 'decline') return null;
    if (name.trim() === '') return t('proposal.needName', 'Type your name to accept.');
    if (!agreed) return t('proposal.needTick', 'Tick the box to accept.');
    if (proposal.ask_signature && pointCount(signature) < 5) return t('proposal.needSignature', 'Draw your signature in the box.');
    return null;
  };

  const send = async () => {
    const what = missing();
    setProblem(what);
    if (what !== null) return;
    setBusy(true);
    try {
      const result =
        answer === 'accept'
          ? await accept(phase.id, { name: name.trim(), agreed: true, language: arabic ? 'ar' : 'en', ...(proposal.ask_signature && signature ? { signature: { ...signature } } : {}) })
          : await decline(phase.id, { name: name.trim(), reason: reason.trim() });
      if (result.response.ok && result.data) {
        onAnswered((result.data as { data: CustomerProposal }).data);
        return;
      }
      if (result.response.status === 429) setProblem(t('proposal.busy', 'Too many tries from here. Wait a minute and try again.'));
      else if (result.response.status === 404) setProblem(t('quote.gone.body', 'It may have been replaced by a newer link. Ask the business that sent it for a new one.'));
      else if (result.response.status === 409) setProblem(t('proposal.changed', 'This phase can’t be answered any more. Open the link again to see where it stands.'));
      else setProblem(t('quote.sendFailed', 'Your answer didn’t reach {business}. Try again.', { business }));
    } catch {
      setProblem(t('quote.sendFailed', 'Your answer didn’t reach {business}. Try again.', { business }));
    }
    setBusy(false);
  };

  return (
    <form
      className="space-y-4"
      data-testid={`answer-form-${phase.id}`}
      onSubmit={(e) => {
        e.preventDefault();
        void send();
      }}
    >
      <Input
        id={`name-${phase.id}`}
        dir="auto"
        autoComplete="name"
        maxLength={200}
        label={answer === 'accept' ? t('quote.name', 'Your name') : t('proposal.nameOptional', 'Your name (optional)')}
        value={name}
        onChange={(e) => setName(e.target.value)}
      />
      {answer === 'accept' ? (
        <>
          {proposal.ask_signature && (
            <div className="space-y-1.5">
              <p className="text-sm font-medium">{t('proposal.signature', 'Your signature')}</p>
              <SignaturePad value={signature} onChange={setSignature} disabled={busy} />
            </div>
          )}
          <label className="flex min-h-12 items-center gap-3">
            <Checkbox checked={agreed} onCheckedChange={(v) => setAgreed(v === true)} data-testid={`agree-${phase.id}`} />
            <span>
              {phaseName === ''
                ? t('proposal.agree', 'I accept this proposal, its scope in Annex A and its terms.')
                : t('proposal.agreePhase', 'I accept "{phase}", its scope in Annex A and its terms.', { phase: phaseName })}
            </span>
          </label>
        </>
      ) : (
        <div className="space-y-1.5">
          <label htmlFor={`reason-${phase.id}`} className="text-sm font-medium">
            {t('quote.reason', 'Why, if you’d like to say (optional)')}
          </label>
          <Textarea id={`reason-${phase.id}`} dir="auto" rows={3} maxLength={1000} value={reason} onChange={(e) => setReason(e.target.value)} />
        </div>
      )}
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      <div className="flex flex-col gap-2 sm:flex-row-reverse">
        <Button type="submit" size="lg" loading={busy} data-testid={`answer-send-${phase.id}`}>
          {answer === 'accept' ? t('quote.accept', 'Accept') : t('quote.decline', 'Decline')}
        </Button>
        <Button type="button" size="lg" variant="outline" disabled={busy} onClick={onBack}>
          {t('quote.back', 'Back')}
        </Button>
      </div>
    </form>
  );
}
