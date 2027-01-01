'use client';

/**
 * A draft proposal being built (WHIT-1481, design section 44 §5.2, PQ.5-PQ.9):
 * the catalog's phases and headings with a card per option, and the totals
 * beside them (under them, with the total pinned below, on a phone).
 *
 * - Add and Take out answer the whole proposal again, so prices, shared work
 *   and credits are always the server's. What came or went because of a pick
 *   is said in a line.
 * - Taking out something another option needs asks first.
 * - Hours can differ for this customer, with a short reason.
 */

import { useState } from 'react';
import { useLocalName } from '@/components/crm/deal-bits';
import { OptionCost } from '@/components/proposals/bits';
import { CostInputsEditor } from '@/components/proposals/cost-inputs';
import { OptionScope, ProposalTotalsList, RunningCosts, useProposalProblems } from '@/components/proposals/proposal-bits';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { ProposalsRequestError, hoursText, parseHours, percentText, type ProposalCatalog, type ProposalOption } from '@/lib/proposals/api';
import { listPriceMinor, proposalDocumentsApi, publishedOptions, type Picked, type Proposal, type ProposalItem } from '@/lib/proposals/documents';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@whity/ui/collapsible';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from './use-proposals-refusal';

interface BuilderProps {
  proposal: Proposal;
  catalog: ProposalCatalog;
  canWrite: boolean;
  onChange: (proposal: Proposal) => void;
  /** Opens a provider's price to fill in, for people who look after the price book. */
  onFillPrice?: (priceEntryId: number) => void;
}

export function ProposalBuilder({ proposal, catalog, canWrite, onChange, onFillPrice }: BuilderProps) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const name = useLocalName();
  const problems = useProposalProblems()(proposal);
  const [busy, setBusy] = useState<number | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const [note, setNote] = useState<string | null>(null);
  const [needed, setNeeded] = useState<{ optionId: number; by: string } | null>(null);
  const [hours, setHours] = useState<ProposalItem | null>(null);
  const [credit, setCredit] = useState<ProposalItem | null>(null);

  const picked = new Map(proposal.items.map((item) => [item.option_id, item]));
  const options = new Map((catalog.options ?? []).map((o) => [o.id, o]));
  const optionName = (id: number, fallback: string) => {
    const option = options.get(id);
    return name((option?.current?.names ?? {}) as Record<string, string>, fallback);
  };
  const groups = (catalog.groups ?? []).filter((g) => g.archived_at === null && publishedOptions(catalog, g.id).length > 0);
  // Options picked earlier and archived since stay on the draft until taken out.
  const shown = new Set(groups.flatMap((g) => publishedOptions(catalog, g.id).map((o) => o.id)));
  const left = proposal.items.filter((item) => !shown.has(item.option_id));

  const run = async (optionId: number, work: () => Promise<Proposal | Picked>) => {
    setBusy(optionId);
    setProblem(null);
    setNote(null);
    try {
      const result = await work();
      if ('proposal' in result) {
        const own = options.get(optionId)?.current?.name;
        const also = result.added.filter((n) => n !== own);
        const gone = result.removed.filter((n) => n !== own);
        const lines = [
          also.length > 0 ? t('proposals.builder.alsoAdded', 'Also added, because it is needed: {options}.', { options: also.join(', ') }) : null,
          gone.length > 0 ? t('proposals.builder.alsoRemoved', 'Taken out with it: {options}.', { options: gone.join(', ') }) : null,
        ].filter(Boolean);
        setNote(lines.length > 0 ? lines.join(' ') : null);
        onChange(result.proposal);
      } else {
        onChange(result);
      }
      return true;
    } catch (e) {
      setProblem(proposalsErrorText(e));
      return false;
    } finally {
      setBusy(null);
    }
  };

  const remove = (optionId: number) =>
    run(optionId, async () => {
      try {
        return await proposalDocumentsApi.remove(proposal.id, optionId);
      } catch (e) {
        if (e instanceof ProposalsRequestError && e.code === 'needed') {
          const by = Array.isArray(e.details.needed_by) ? (e.details.needed_by as { option_id: number; names: Record<string, string> }[]) : [];
          setNeeded({ optionId, by: by.map((o) => name(o.names, optionName(o.option_id, ''))).join(', ') });
          return proposal;
        }
        throw e;
      }
    });

  const refresh = proposal.outdated.rate || proposal.outdated.versions > 0;

  return (
    <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]">
      <div className="min-w-0 space-y-6">
        {refresh && (
          <Alert data-testid="proposal-outdated">
            <AlertDescription className="flex flex-wrap items-center justify-between gap-3">
              <span>
                {proposal.outdated.rate && proposal.outdated.versions > 0
                  ? t('proposals.outdated.both', 'The hourly rate and some options have changed since this draft was made.')
                  : proposal.outdated.rate
                    ? proposal.rate_minor === null
                      ? t('proposals.outdated.firstRate', 'This draft has no hourly rate yet.')
                      : t('proposals.outdated.rate', 'A new hourly rate has been approved since this draft was made.')
                    : t('proposals.outdated.versions', 'Some options have a newer version.')}
              </span>
              {canWrite && (
                <Button variant="outline" size="sm" loading={busy === 0} disabled={busy !== null} onClick={() => void run(0, () => proposalDocumentsApi.refresh(proposal.id, { rate: true, versions: true }))}>
                  {t('proposals.outdated.use', 'Use today’s')}
                </Button>
              )}
            </AlertDescription>
          </Alert>
        )}
        {/* In view wherever the option that was picked is. */}
        <div className="sticky top-20 z-10 space-y-2">
          {problem && (
            <Alert variant="destructive" className="bg-card">
              <AlertDescription>{problem}</AlertDescription>
            </Alert>
          )}
          <p role="status" className={note === null ? 'sr-only' : 'rounded-md border border-border bg-card px-4 py-3 text-sm'}>
            {note}
          </p>
        </div>

        {groups.map((group) => (
          <section key={group.id} className="space-y-3" data-testid={`builder-group-${group.id}`}>
            <div>
              <h2 className="flex flex-wrap items-center gap-2 text-lg font-semibold">
                <UserText>{name(group.names as Record<string, string>, group.name)}</UserText>
                {group.is_phase && <Badge variant="info">{t('proposals.group.phase', 'Phase')}</Badge>}
              </h2>
              {Object.keys(group.description ?? {}).length > 0 && (
                <UserText className="block text-sm text-muted-foreground">{name(group.description as Record<string, string>)}</UserText>
              )}
            </div>
            <ul className="divide-y divide-border rounded-lg border border-border">
              {publishedOptions(catalog, group.id).map((option) => (
                <OptionCard
                  key={option.id}
                  option={option}
                  item={picked.get(option.id) ?? null}
                  proposal={proposal}
                  stepMinor={catalog.round_to_minor}
                  optionName={optionName}
                  canWrite={canWrite}
                  busy={busy === option.id}
                  disabled={busy !== null}
                  onAdd={() => void run(option.id, () => proposalDocumentsApi.add(proposal.id, option.id))}
                  onRemove={() => void remove(option.id)}
                  onHours={setHours}
                  onCredit={(item) => (item.credit_removed_reason !== null ? void run(option.id, () => proposalDocumentsApi.change(proposal.id, option.id, { credit_removed_reason: null })) : setCredit(item))}
                />
              ))}
            </ul>
          </section>
        ))}

        {left.length > 0 && (
          <section className="space-y-3">
            <h2 className="text-lg font-semibold">{t('proposals.builder.left', 'No longer in the catalog')}</h2>
            <ul className="divide-y divide-border rounded-lg border border-border">
              {left.map((item) => (
                <li key={item.id} className="flex min-h-12 flex-wrap items-center justify-between gap-3 px-4 py-3">
                  <UserText className="font-medium">{name(item.version.names as Record<string, string>, item.version.name)}</UserText>
                  <span className="flex items-center gap-3">
                    <Money minor={item.price_minor} currency={proposal.currency} />
                    {canWrite && (
                      <Button variant="outline" size="sm" disabled={busy !== null} onClick={() => void remove(item.option_id)}>
                        {t('proposals.builder.remove', 'Take out')}
                      </Button>
                    )}
                  </span>
                </li>
              ))}
            </ul>
          </section>
        )}

        <RunningCosts
          costs={proposal.running_costs}
          plan={proposal.cost_plan}
          inputs={canWrite && <CostInputsEditor proposal={proposal} busy={busy !== null} onSave={(cost_inputs) => void run(0, () => proposalDocumentsApi.update(proposal.id, { cost_inputs }))} />}
          busy={busy !== null}
          onFill={onFillPrice}
          onProviderQuoted={
            canWrite
              ? (entryId, quoted) => {
                  const now = proposal.running_costs.filter((c) => c.provider_quoted).map((c) => c.price_entry_id);
                  void run(0, () => proposalDocumentsApi.update(proposal.id, { provider_quoted: quoted ? [...now, entryId] : now.filter((id) => id !== entryId) }));
                }
              : undefined
          }
        />
      </div>

      <aside className="space-y-4 rounded-lg border border-border p-5 lg:sticky lg:top-20" data-testid="proposal-summary">
        <h2 className="text-lg font-semibold">{t('proposals.builder.summary', 'The price')}</h2>
        {proposal.contracts.length > 1 && (
          <ul className="space-y-2 border-b border-border pb-4 text-sm">
            {proposal.contracts.map((c) => (
              <li key={c.key} className="flex items-baseline justify-between gap-4">
                <UserText className="min-w-0">{name(c.names as Record<string, string>, proposal.title)}</UserText>
                <Money minor={c.totals.total_minor} currency={proposal.currency} />
              </li>
            ))}
          </ul>
        )}
        <ProposalTotalsList totals={proposal.totals} taxBp={proposal.tax_bp} taxOver={proposal.tax_over} currency={proposal.currency} />
        {proposal.rate_minor !== null && (
          <p className="text-sm text-muted-foreground">
            {t('proposals.builder.rate', 'An hour is')} <Money minor={proposal.rate_minor} currency={proposal.currency} />
          </p>
        )}
        <p className="text-sm text-muted-foreground" data-testid="proposal-shares">
          {t('proposals.builder.shares', '{now}% of a phase is paid when it is accepted, and {later}% when it is delivered.', { now: percentText(proposal.deposit_bp), later: percentText(10000 - proposal.deposit_bp) })}
        </p>
        {problems.length > 0 && (
          <div className="border-t border-border pt-4 text-sm" data-testid="proposal-problems">
            <p className="font-medium">{t('proposals.builder.before', 'Before it can go out')}</p>
            <ul className="mt-2 list-disc space-y-1 ps-5 text-muted-foreground">
              {problems.map((line) => (
                <li key={line}>{line}</li>
              ))}
            </ul>
          </div>
        )}
      </aside>

      {/* Beside the options on a computer; on a phone the total stays in view while picking. */}
      <div data-phone-dock="" className="sticky bottom-0 z-10 -mx-4 flex items-center justify-between gap-4 border-t border-border bg-background px-4 py-3 font-semibold lg:hidden" data-testid="proposal-total-bar">
        <span>{proposal.tax_over ? t('proposals.total.withoutTax', 'Total without tax') : t('proposals.total.total', 'Total with tax')}</span>
        <Money minor={proposal.totals.total_minor} currency={proposal.currency} />
      </div>

      <ConfirmAction
        open={needed !== null}
        onOpenChange={(open) => !open && setNeeded(null)}
        title={t('proposals.builder.neededTitle', 'Take the others out too?')}
        description={t('proposals.builder.neededHint', 'These need it, so they come out with it: {options}.', { options: needed?.by ?? '' })}
        confirmLabel={t('proposals.builder.neededConfirm', 'Take them out')}
        cancelLabel={t('action.cancel', 'Cancel')}
        onConfirm={async () => {
          const optionId = needed?.optionId;
          setNeeded(null);
          if (optionId !== undefined) await run(optionId, () => proposalDocumentsApi.remove(proposal.id, optionId, true));
        }}
      />
      {hours && (
        <HoursDialog
          item={hours}
          label={name(hours.version.names as Record<string, string>, hours.version.name)}
          onClose={() => setHours(null)}
          onSave={async (minutes, reason) => {
            onChange(await proposalDocumentsApi.change(proposal.id, hours.option_id, { minutes, adjust_reason: reason }));
            setHours(null);
          }}
        />
      )}
      {credit && (
        <CreditDialog
          number={credit.credit?.number ?? ''}
          onClose={() => setCredit(null)}
          onSave={async (reason) => {
            onChange(await proposalDocumentsApi.change(proposal.id, credit.option_id, { credit_removed_reason: reason }));
            setCredit(null);
          }}
        />
      )}
    </div>
  );
}

function OptionCard({
  option,
  item,
  proposal,
  stepMinor,
  optionName,
  canWrite,
  busy,
  disabled,
  onAdd,
  onRemove,
  onHours,
  onCredit,
}: {
  option: ProposalOption;
  item: ProposalItem | null;
  proposal: Proposal;
  stepMinor: number;
  optionName: (id: number, fallback: string) => string;
  canWrite: boolean;
  busy: boolean;
  disabled: boolean;
  onAdd: () => void;
  onRemove: () => void;
  onHours: (item: ProposalItem) => void;
  onCredit: (item: ProposalItem) => void;
}) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const [open, setOpen] = useState(false);
  const version = item?.version ?? option.current;
  if (!version) return null;
  const summary = name((version.summary ?? {}) as Record<string, string>);
  const before =
    version.pricing === 'fixed' ? (version.fixed_price_minor ?? null) : proposal.rate_minor === null ? null : listPriceMinor(version.default_minutes, proposal.rate_minor, stepMinor);
  const less = item !== null && item.price_minor !== item.list_price_minor;

  return (
    <li className={`space-y-3 px-4 py-4 ${item ? 'bg-primary/5' : ''}`} data-testid={`builder-option-${option.key}`} data-picked={item ? '' : undefined}>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0 flex-1 basis-60 space-y-1">
          <h3 className="flex flex-wrap items-center gap-2 font-medium">
            <UserText>{name(version.names as Record<string, string>, version.name)}</UserText>
            {version.always_included && <Badge variant="secondary">{t('proposals.option.alwaysShort', 'Always included')}</Badge>}
            {item?.added_by_rule === 'requires' && <Badge variant="outline">{t('proposals.builder.neededBadge', 'Added because it is needed')}</Badge>}
            {item !== null && item.reuse_minor > 0 && <Badge variant="info">{t('proposals.builder.shared', 'Shared work')}</Badge>}
            {item !== null && item.credit_minor > 0 && <Badge variant="success">{t('proposals.builder.credit', 'Credit')}</Badge>}
          </h3>
          {summary !== '' && <UserText className="block text-sm text-muted-foreground">{summary}</UserText>}
          {version.requires.length > 0 && (
            <p className="text-sm text-muted-foreground">
              {t('proposals.builder.needs', 'Needs {options}', { options: version.requires.map((r) => optionName(r.option_id, r.key)).join(', ') })}
            </p>
          )}
          {version.replaces.length > 0 && (
            <p className="text-sm text-muted-foreground">
              {t('proposals.builder.instead', 'Instead of {options}', { options: version.replaces.map((r) => optionName(r.option_id, r.key)).join(', ') })}
            </p>
          )}
        </div>
        <div className="flex w-full items-center justify-between gap-3 text-sm sm:w-auto">
          <span className="sm:text-end">
            <span className="block text-base">
              {item ? <Money minor={item.price_minor} currency={proposal.currency} /> : before !== null && <Money minor={before} currency={proposal.currency} />}
            </span>
            {version.pricing === 'hours' && (
              <span className="block text-muted-foreground">
                {item ? (
                  <>
                    <bdi dir="ltr" className="font-mono">
                      {hoursText(item.minutes)}
                    </bdi>{' '}
                    {t('proposals.option.hours', 'hours')}
                  </>
                ) : (
                  <OptionCost version={version} currency={proposal.currency} />
                )}
              </span>
            )}
          </span>
          {canWrite &&
            (item === null ? (
              <Button variant="outline" loading={busy} disabled={disabled} onClick={onAdd} data-testid={`add-${option.key}`}>
                <Icon name="plus" />
                {t('proposals.builder.add', 'Add')}
              </Button>
            ) : (
              !version.always_included && (
                <Button variant="outline" loading={busy} disabled={disabled} onClick={onRemove} data-testid={`remove-${option.key}`}>
                  {t('proposals.builder.remove', 'Take out')}
                </Button>
              )
            ))}
        </div>
      </div>

      {item !== null && (less || item.adjusted || item.credit_removed_reason !== null) && (
        <dl className="space-y-1 text-sm text-muted-foreground" data-testid={`why-${option.key}`}>
          {less && (
            <Line label={t('proposals.builder.alone', 'On its own')}>
              <Money minor={item.list_price_minor} currency={proposal.currency} />
            </Line>
          )}
          {item.reuse_minor > 0 && (
            <Line label={t('proposals.builder.sharedLine', 'Shared with another option')}>
              <Money minor={-item.reuse_minor} currency={proposal.currency} />
            </Line>
          )}
          {item.credit_minor > 0 && (
            <Line label={t('proposals.builder.creditLine', 'Already paid for in {number}', { number: item.credit?.number ?? '' })}>
              <Money minor={-item.credit_minor} currency={proposal.currency} />
            </Line>
          )}
          {item.adjusted && (
            <div>
              {t('proposals.builder.adjusted', 'Usually {hours} hours.', { hours: hoursText(item.default_minutes) })} <UserText>{item.adjust_reason}</UserText>
            </div>
          )}
          {item.credit_removed_reason !== null && (
            <div>
              {t('proposals.builder.creditOff', 'Credit left out:')} <UserText>{item.credit_removed_reason}</UserText>
            </div>
          )}
        </dl>
      )}

      <Collapsible open={open} onOpenChange={setOpen}>
        <div className="flex flex-wrap gap-2">
          <CollapsibleTrigger asChild>
            <Button variant="ghost" size="sm">
              <Icon name={open ? 'chevron-up' : 'chevron-down'} />
              {t('proposals.builder.scope', 'What it covers')}
            </Button>
          </CollapsibleTrigger>
          {canWrite && item !== null && version.pricing === 'hours' && (
            <Button variant="ghost" size="sm" disabled={disabled} onClick={() => onHours(item)} data-testid={`hours-${option.key}`}>
              {t('proposals.builder.changeHours', 'Change the hours')}
            </Button>
          )}
          {canWrite && item !== null && (item.credit_minor > 0 || item.credit_removed_reason !== null) && (
            <Button variant="ghost" size="sm" disabled={disabled} onClick={() => onCredit(item)}>
              {item.credit_removed_reason !== null ? t('proposals.builder.creditBack', 'Bring the credit back') : t('proposals.builder.creditRemove', 'Leave the credit out')}
            </Button>
          )}
        </div>
        <CollapsibleContent className="pt-3">
          <OptionScope version={version} />
        </CollapsibleContent>
      </Collapsible>
    </li>
  );
}

function Line({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex items-baseline justify-between gap-4 sm:max-w-sm">
      <dt>{label}</dt>
      <dd>{children}</dd>
    </div>
  );
}

function HoursDialog({ item, label, onClose, onSave }: { item: ProposalItem; label: string; onClose: () => void; onSave: (minutes: number, reason: string) => Promise<void> }) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const [hours, setHours] = useState(hoursText(item.minutes));
  const [reason, setReason] = useState(item.adjust_reason);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    const minutes = parseHours(hours);
    if (minutes === null || minutes <= 0) {
      setProblem(t('proposals.hours.invalid', 'Write the hours as a number, such as 30 or 1.5.'));
      return;
    }
    if (minutes !== item.default_minutes && reason.trim() === '') {
      setProblem(t('proposals.hours.needReason', 'Write why the hours differ for this customer.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      await onSave(minutes, minutes === item.default_minutes ? '' : reason.trim());
    } catch (e) {
      setProblem(proposalsErrorText(e));
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent data-testid="hours-dialog">
        <DialogHeader>
          <DialogTitle>{t('proposals.hours.title', 'Hours for this customer')}</DialogTitle>
          <DialogDescription>
            {t('proposals.hours.hint', '{option} usually takes {hours} hours. A change here stays on this proposal.', { option: label, hours: hoursText(item.default_minutes) })}
          </DialogDescription>
        </DialogHeader>
        <Input id="item-hours" dir="ltr" inputMode="decimal" label={t('proposals.hours.hours', 'Hours')} value={hours} onChange={(e) => setHours(e.target.value)} />
        <Input
          id="item-reason"
          dir="auto"
          maxLength={500}
          label={t('proposals.hours.reason', 'Why')}
          placeholder={t('proposals.hours.reasonExample', 'Two languages of content')}
          value={reason}
          onChange={(e) => setReason(e.target.value)}
        />
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" disabled={busy} onClick={onClose}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button loading={busy} onClick={() => void save()} data-testid="hours-save">
            {t('proposals.hours.save', 'Use these hours')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function CreditDialog({ number, onClose, onSave }: { number: string; onClose: () => void; onSave: (reason: string) => Promise<void> }) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent data-testid="credit-dialog">
        <DialogHeader>
          <DialogTitle>{t('proposals.credit.title', 'Leave this credit out?')}</DialogTitle>
          <DialogDescription>{t('proposals.credit.hint', 'The customer paid for this work in {number}. Without the credit they pay for it again.', { number })}</DialogDescription>
        </DialogHeader>
        <Input id="credit-reason" dir="auto" maxLength={500} label={t('proposals.hours.reason', 'Why')} value={reason} onChange={(e) => setReason(e.target.value)} />
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" disabled={busy} onClick={onClose}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button
            loading={busy}
            disabled={reason.trim() === ''}
            onClick={() => {
              setBusy(true);
              setProblem(null);
              onSave(reason.trim()).catch((e: unknown) => {
                setProblem(proposalsErrorText(e));
                setBusy(false);
              });
            }}
          >
            {t('proposals.builder.creditRemove', 'Leave the credit out')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
