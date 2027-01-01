'use client';

/**
 * /sales/proposals/[id] (WHIT-1481, design section 44 §5.2, §10): one
 * proposal. A draft opens in the builder; once it has gone out it shows each
 * phase with its options, its price and the customer's answer.
 *
 * The one main button follows the state: Send while a draft or approved. A
 * sent proposal has none of its own: each phase records its answer. Printing
 * saves the PDF it went out as, or a working copy of a draft.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { PhaseWork, useProposalWork } from '@/components/proposals/phase-work';
import { ProjectHours } from '@/components/proposals/project-hours';
import { PriceSheet } from '@/components/proposals/price-sheet';
import { ProposalStatusBadge, ProposalTotalsList, RunningCosts, OptionScope, useProposalStatusLabel } from '@/components/proposals/proposal-bits';
import { ProposalBuilder } from '@/components/proposals/proposal-builder';
import { ChangeRequestDialog, EvidenceDialog, PhaseAnswerDialog, ProposalDetailsDialog, SendProposalDialog } from '@/components/proposals/proposal-dialogs';
import { SetupAnswers } from '@/components/proposals/sent-questions';
import { QuoteLinkDialog } from '@/components/sales/quote-dialogs';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { savePdf } from '@/lib/inventory/api';
import { PROPOSALS_CATALOG, PROPOSALS_READ, hoursText, proposalsApi, type ProposalPriceEntry } from '@/lib/proposals/api';
import { PROPOSALS_WRITE, proposalDocumentsApi, type Proposal, type ProposalContract } from '@/lib/proposals/documents';
import { QUOTES_READ } from '@/lib/sales/api';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@whity/ui/collapsible';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from '@/components/proposals/use-proposals-refusal';

type Open =
  | { kind: 'details' | 'send' | 'withdraw' | 'change' }
  | { kind: 'answer' | 'evidence'; contract: ProposalContract }
  | { kind: 'price'; entry: ProposalPriceEntry }
  | { kind: 'link'; link: string; emailed: boolean | null }
  | null;

export default function ProposalPage({ params }: { params: Promise<{ id: string }> }) {
  const { id: raw } = use(params);
  const id = Number(raw);
  const t = useTranslation('admin');
  const { has, loading: accessLoading } = useCapabilities();
  const loaded = useFetch(async () => {
    const proposal = await proposalDocumentsApi.get(id);
    return { proposal, catalog: proposal.status === 'draft' ? await proposalsApi.catalog(proposal.catalog_id) : null };
  }, [id]);

  if (!accessLoading && !has(PROPOSALS_READ)) {
    return <NoAccess area={t('proposals.pageArea', 'proposals')} permission={PROPOSALS_READ} />;
  }
  if (loaded.error) {
    return <LoadProblem forbidden={loaded.forbidden} message={t('proposals.error.one', 'The proposal could not be loaded.')} onRetry={loaded.refetch} area={t('proposals.pageArea', 'proposals')} />;
  }
  if (loaded.data === null) {
    return <div className="h-48 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  }
  return <ProposalRecord key={loaded.data.proposal.id} {...loaded.data} canWrite={has(PROPOSALS_WRITE)} reload={loaded.refetchSilent} />;
}

function ProposalRecord({
  proposal: first,
  catalog,
  canWrite,
  reload,
}: {
  proposal: Proposal;
  catalog: Awaited<ReturnType<typeof proposalsApi.catalog>> | null;
  canWrite: boolean;
  reload: () => unknown;
}) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const name = useLocalName();
  const dates = useDateDisplay();
  const toast = useToast();
  const router = useRouter();
  const statusLabel = useProposalStatusLabel();
  const { has } = useCapabilities();
  // Every change answers the proposal as it now stands; a reload replaces it.
  const [changed, setChanged] = useState<{ from: Proposal; now: Proposal } | null>(null);
  const proposal = changed !== null && changed.from === first ? changed.now : first;
  const setProposal = (now: Proposal) => setChanged({ from: first, now });
  const [open, setOpen] = useState<Open>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const draft = proposal.status === 'draft';
  const anyAccepted = proposal.status === 'accepted' || proposal.status === 'partly_accepted';
  const work = useProposalWork(proposal.id, anyAccepted);
  const customer = proposal.company_name ?? proposal.contact_name;

  const act = async (what: string, work: () => Promise<unknown>) => {
    setBusy(what);
    setProblem(null);
    try {
      await work();
    } catch (e) {
      setProblem(proposalsErrorText(e));
    } finally {
      setBusy(null);
    }
  };

  const contractName = (c: ProposalContract) => name(c.names as Record<string, string>, proposal.title);
  const openForAnswers = proposal.status === 'sent' || proposal.status === 'partly_accepted';
  const canWithdraw = canWrite && (draft || proposal.status === 'waiting_approval' || proposal.status === 'sent');

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[{ label: t('sales.tab.proposals', 'Proposals'), href: '/sales/proposals' }, { label: proposal.number ?? t('proposals.draft', 'Draft proposal') }]}
          />
        }
        title={proposal.title}
        description={[customer, t('sales.validUntil', 'valid until {date}', { date: dates.date(proposal.valid_until) ?? '' }), statusLabel(proposal.status)].join(' · ')}
        action={
          <div className="flex flex-wrap items-center gap-2">
            <Button
              variant="outline"
              loading={busy === 'print'}
              disabled={busy !== null}
              data-testid="proposal-print"
              onClick={() =>
                void act('print', async () => {
                  const pdf = await proposalDocumentsApi.print(proposal.id);
                  if (pdf === null) {
                    toast.addToast(t('inventory.print.noPdf', 'Issued as a document. This server makes no PDFs, so there is nothing to save.'), 'info');
                  } else {
                    savePdf(pdf, proposal.number ?? `proposal-${proposal.id}`);
                  }
                })
              }
            >
              <Icon name="print" />
              {t('inventory.print.action', 'Print')}
            </Button>
            {canWrite && draft && (
              <Button variant="outline" onClick={() => setOpen({ kind: 'details' })} data-testid="proposal-details">
                <Icon name="edit" />
                {t('proposals.details.open', 'Details')}
              </Button>
            )}
            {canWrite && openForAnswers && (
              <Button
                variant="outline"
                loading={busy === 'link'}
                disabled={busy !== null}
                data-testid="proposal-new-link"
                onClick={() => void act('link', async () => setOpen({ kind: 'link', link: await proposalDocumentsApi.newLink(proposal.id), emailed: null }))}
              >
                <Icon name="link" />
                {t('sales.newLink', 'New link')}
              </Button>
            )}
            {canWrite && anyAccepted && (
              <Button variant="outline" onClick={() => setOpen({ kind: 'change' })} data-testid="proposal-change">
                <Icon name="plus" />
                {t('proposals.change.action', 'Add a change')}
              </Button>
            )}
            {canWrite && !draft && (
              <Button variant="outline" asChild>
                <Link href={`/sales/proposals/new?from=${proposal.id}`}>
                  <Icon name="copy" />
                  {t('proposals.reuse', 'Start a new one from it')}
                </Link>
              </Button>
            )}
            {canWithdraw && (
              <Button variant="outline" disabled={busy !== null} onClick={() => setOpen({ kind: 'withdraw' })} data-testid="proposal-withdraw">
                {t('sales.withdraw', 'Withdraw')}
              </Button>
            )}
            {canWrite && (draft || proposal.ready_to_send) && (
              <Button disabled={busy !== null || proposal.problems.length > 0} onClick={() => setOpen({ kind: 'send' })} data-testid="proposal-send">
                <Icon name="send" />
                {t('sales.send', 'Send')}
              </Button>
            )}
          </div>
        }
      />

      {proposal.status === 'waiting_approval' && (
        <Alert data-testid="proposal-waiting">
          <AlertDescription className="flex flex-wrap items-center justify-between gap-3">
            <span>
              {proposal.sent_back
                ? t('proposals.sentBack', 'An approver sent it back. Take it back to a draft, change it, and send it again.')
                : proposal.ready_to_send
                  ? t('proposals.readyNotice', 'Approved. It can go to the customer now.')
                  : t('proposals.waitingNotice', 'Waiting for approval. It can be sent once every phase is approved.')}
            </span>
            {canWrite && !proposal.ready_to_send && (
              <Button variant="outline" size="sm" loading={busy === 'reopen'} disabled={busy !== null} onClick={() => void act('reopen', async () => {
                await proposalDocumentsApi.reopen(proposal.id);
                await reload();
              })}>
                {t('proposals.reopen', 'Back to a draft')}
              </Button>
            )}
          </AlertDescription>
        </Alert>
      )}
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      {proposal.setup && <SetupAnswers setup={proposal.setup} />}

      {draft && catalog ? (
        <ProposalBuilder
          proposal={proposal}
          catalog={catalog}
          canWrite={canWrite}
          onChange={setProposal}
          onFillPrice={
            has(PROPOSALS_CATALOG)
              ? (entryId) =>
                  void act('price', async () => {
                    const entry = (await proposalsApi.prices()).data.find((p) => p.id === entryId);
                    if (entry) setOpen({ kind: 'price', entry });
                  })
              : undefined
          }
        />
      ) : (
        <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]">
          <div className="min-w-0 space-y-6">
            {proposal.contracts.map((contract) => (
              <section key={contract.key} className="rounded-lg border border-border" data-testid={`phase-${contract.key}`}>
                <div className="flex flex-wrap items-start justify-between gap-3 border-b border-border p-4">
                  <div className="min-w-0 space-y-1">
                    <h2 className="flex flex-wrap items-center gap-2 text-lg font-semibold">
                      <UserText>{contractName(contract)}</UserText>
                      <ProposalStatusBadge status={contract.status} />
                    </h2>
                    <PhaseAnswer contract={contract} />
                  </div>
                  <div className="flex flex-wrap items-center gap-2">
                    {contract.status === 'accepted' && (
                      <Button variant="outline" size="sm" onClick={() => setOpen({ kind: 'evidence', contract })} data-testid={`evidence-${contract.key}`}>
                        {t('proposals.evidence.title', 'What was kept')}
                      </Button>
                    )}
                    {contract.quote_id !== null && has(QUOTES_READ) && (
                      <Button variant="outline" size="sm" asChild>
                        <Link href={`/sales/quotes/${contract.quote_id}`}>{t('proposals.openQuote', 'Open its quote')}</Link>
                      </Button>
                    )}
                    {canWrite && openForAnswers && contract.status === 'sent' && (
                      <Button variant="outline" size="sm" onClick={() => setOpen({ kind: 'answer', contract })} data-testid={`answer-${contract.key}`}>
                        {t('sales.answer', 'Record the answer')}
                      </Button>
                    )}
                  </div>
                </div>
                <ul className="divide-y divide-border">
                  {proposal.items
                    .filter((item) => item.contract === contract.key)
                    .map((item) => (
                      <li key={item.id} className="px-4 py-3">
                        <Collapsible>
                          <div className="flex flex-wrap items-center justify-between gap-3">
                            <CollapsibleTrigger asChild>
                              <button type="button" className="flex min-h-10 min-w-0 items-center gap-2 text-start font-medium hover:underline">
                                <Icon name="chevron-down" size={16} />
                                <UserText>{name(item.version.names as Record<string, string>, item.version.name)}</UserText>
                              </button>
                            </CollapsibleTrigger>
                            <span className="flex items-center gap-4 text-sm">
                              {item.version.pricing === 'hours' && (
                                <span className="text-muted-foreground">
                                  <bdi dir="ltr" className="font-mono">
                                    {hoursText(item.minutes)}
                                  </bdi>{' '}
                                  {t('proposals.option.hours', 'hours')}
                                </span>
                              )}
                              <Money minor={item.price_minor} currency={proposal.currency} />
                            </span>
                          </div>
                          <CollapsibleContent className="pt-3">
                            <OptionScope version={item.version} />
                          </CollapsibleContent>
                        </Collapsible>
                      </li>
                    ))}
                </ul>
                <p className="flex items-baseline justify-between gap-4 border-t border-border px-4 py-3 font-semibold">
                  {t('proposals.total.total', 'Total with tax')}
                  <Money minor={contract.totals.total_minor} currency={proposal.currency} />
                </p>
                {contract.status === 'accepted' && <PhaseWork proposal={proposal} contract={contract} work={work} canWrite={canWrite} />}
              </section>
            ))}
            {anyAccepted && <ProjectHours proposalId={proposal.id} work={work} canWrite={canWrite} />}
            <RunningCosts costs={proposal.running_costs} plan={proposal.cost_plan} />
          </div>
          <aside className="space-y-4 rounded-lg border border-border p-5 lg:sticky lg:top-20">
            <h2 className="text-lg font-semibold">{t('proposals.builder.summary', 'The price')}</h2>
            <ProposalTotalsList totals={proposal.totals} taxBp={proposal.tax_bp} taxOver={proposal.tax_over} currency={proposal.currency} />
            <dl className="space-y-2 border-t border-border pt-4 text-sm">
              <Fact label={t('sales.form.customer', 'Customer')}>
                <UserText>{proposal.contact_name}</UserText>
              </Fact>
              {proposal.change_of && (
                <Fact label={t('proposals.change.of', 'A change to')}>
                  <Link href={`/sales/proposals/${proposal.change_of.id}`} className="text-link hover:underline" data-testid="proposal-change-of">
                    <UserText>{proposal.change_of.title ?? ''}</UserText>{' '}
                    <bdi dir="ltr" className="font-mono">
                      {proposal.change_of.number}
                    </bdi>
                  </Link>
                </Fact>
              )}
              {proposal.deal_id !== null && (
                <Fact label={t('proposals.deal', 'Deal')}>
                  <Link href={`/sales/deals/${proposal.deal_id}`} className="text-link hover:underline">
                    <UserText>{proposal.deal_title ?? ''}</UserText>
                  </Link>
                </Fact>
              )}
              {proposal.created_by_name && (
                <Fact label={t('proposals.preparedBy', 'Prepared by')}>
                  <UserText>{proposal.created_by_name}</UserText>
                </Fact>
              )}
              {proposal.sent_at && <Fact label={t('proposals.sentOn', 'Sent')}>{dates.dateTime(proposal.sent_at) ?? ''}</Fact>}
              {proposal.notes !== '' && (
                <Fact label={t('sales.form.notes', 'Notes for the team')}>
                  <UserText>{proposal.notes}</UserText>
                </Fact>
              )}
            </dl>
          </aside>
        </div>
      )}

      {open?.kind === 'details' && (
        <ProposalDetailsDialog
          proposal={proposal}
          onClose={() => setOpen(null)}
          onSaved={(saved) => {
            setProposal(saved);
            setOpen(null);
            toast.addToast(t('sales.quote.saved', 'Draft saved.'), 'success');
          }}
        />
      )}
      {open?.kind === 'send' && (
        <SendProposalDialog
          proposal={proposal}
          onClose={() => setOpen(null)}
          onSent={(result, asked) => {
            setProposal(result.proposal);
            if (!result.sent || result.link === null) {
              setOpen(null);
              toast.addToast(t('sales.submitted', 'Sent for approval. It goes out once approved.'), 'success');
              return;
            }
            setOpen({ kind: 'link', link: result.link, emailed: asked ? result.emailed : null });
            if (asked && !result.emailed) {
              toast.addToast(t('sales.notEmailed', 'Sent, but the email didn’t go. Copy the link and send it yourself.'), 'warning');
            }
          }}
        />
      )}
      {open?.kind === 'change' && <ChangeRequestDialog proposal={proposal} onClose={() => setOpen(null)} onMade={(made) => router.push(`/sales/proposals/${made.id}`)} />}
      {open?.kind === 'answer' && (
        <PhaseAnswerDialog
          proposal={proposal}
          contract={open.contract}
          phaseName={contractName(open.contract)}
          onClose={() => setOpen(null)}
          onSaved={(saved, accepted) => {
            setProposal(saved);
            setOpen(null);
            toast.addToast(accepted ? t('sales.acceptedToast', 'Recorded as accepted.') : t('sales.declinedToast', 'Recorded as declined.'), 'success');
          }}
        />
      )}
      {open?.kind === 'evidence' && <EvidenceDialog proposalId={proposal.id} contract={open.contract} phaseName={contractName(open.contract)} onClose={() => setOpen(null)} />}
      {open?.kind === 'price' && (
        <PriceSheet
          entry={open.entry}
          canWrite
          onClose={() => setOpen(null)}
          onSaved={() => {
            setOpen(null);
            void reload();
          }}
        />
      )}
      {open?.kind === 'link' && <QuoteLinkDialog link={open.link} emailed={open.emailed} onOpenChange={(isOpen) => !isOpen && setOpen(null)} />}
      <ConfirmAction
        open={open?.kind === 'withdraw'}
        onOpenChange={(isOpen) => !isOpen && setOpen(null)}
        title={t('proposals.withdraw.title', 'Withdraw this proposal?')}
        description={
          proposal.status === 'sent'
            ? t('sales.withdraw.sentHint', 'Its link stops working and {customer} can no longer accept it. This can’t be undone; you can write a new quote.', { customer })
            : t('sales.withdraw.draftHint', 'It stays in the list as withdrawn. This can’t be undone.')
        }
        confirmLabel={t('sales.withdraw', 'Withdraw')}
        cancelLabel={t('action.cancel', 'Cancel')}
        onConfirm={() =>
          act('cancel', async () => {
            setProposal(await proposalDocumentsApi.cancel(proposal.id));
            setOpen(null);
          })
        }
      />
    </div>
  );
}

function PhaseAnswer({ contract }: { contract: ProposalContract }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  if (contract.decided_at === null || (contract.status !== 'accepted' && contract.status !== 'declined')) return null;
  const date = dates.date(contract.decided_at) ?? '';
  return (
    <p className="text-sm text-muted-foreground">
      {contract.status === 'accepted'
        ? contract.decided_online
          ? t('proposals.acceptedOnline', 'Accepted online by {name} on {date}', { name: contract.decided_by_name, date })
          : t('proposals.acceptedBy', 'Accepted by {name} on {date}', { name: contract.decided_by_name, date })
        : t('proposals.declinedOn', 'Declined on {date}', { date })}
      {contract.decline_reason !== '' && (
        <>
          {': '}
          <UserText>{contract.decline_reason}</UserText>
        </>
      )}
    </p>
  );
}

function Fact({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div>
      <dt className="text-muted-foreground">{label}</dt>
      <dd>{children}</dd>
    </div>
  );
}
