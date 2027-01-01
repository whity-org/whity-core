'use client';

/**
 * What happens to a proposal after the customer accepts (WHIT-1487, design
 * section 44 §11, PQ.23), and how its page loads and changes it:
 *
 * - Each accepted phase: its invoices (one for the share paid on accepting,
 *   one for the rest), and Mark as delivered, which dates the second one.
 * - Its project in Taskaat: made by itself after accepting; when that didn't
 *   work, why, and a button to try again. The tasks themselves are Taskaat's.
 */

import { useState } from 'react';
import Link from 'next/link';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { INVOICES_WRITE } from '@/lib/accounting/api';
import { percentText } from '@/lib/proposals/api';
import { proposalDocumentsApi, type Proposal, type ProposalContract, type ProposalHours } from '@/lib/proposals/documents';
import { useSalesRefusal } from '@/components/sales/use-sales-refusal';
import { QUOTES_WRITE, salesApi, SalesRequestError } from '@/lib/sales/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from './use-proposals-refusal';

export interface ProposalWork {
  data: ProposalHours | null;
  error: boolean;
  retry: () => void;
  /** Every change answers the whole work as it now stands. */
  replace: (work: ProposalHours) => void;
}

/** The work of an accepted proposal; `on` is false until a phase is accepted. */
export function useProposalWork(proposalId: number, on: boolean): ProposalWork {
  const loaded = useFetch<ProposalHours | null>(async () => (on ? proposalDocumentsApi.hours(proposalId) : null), [proposalId, on]);
  const [changed, setChanged] = useState<{ from: ProposalHours | null; now: ProposalHours } | null>(null);
  return {
    data: changed !== null && changed.from === loaded.data ? changed.now : loaded.data,
    error: Boolean(loaded.error),
    retry: () => void loaded.refetch(),
    replace: (now) => setChanged({ from: loaded.data, now }),
  };
}

/** Runs one change at a time, keeping what went wrong. */
function useAct() {
  const refused = useSalesRefusal();
  const proposalsErrorText = useProposalsErrorText();
  const [busy, setBusy] = useState<string | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const act = async (what: string, change: () => Promise<void>) => {
    setBusy(what);
    setProblem(null);
    try {
      await change();
    } catch (e) {
      setProblem(e instanceof SalesRequestError ? refused(e) : proposalsErrorText(e));
    } finally {
      setBusy(null);
    }
  };
  return { busy, problem, act };
}

function Problem({ text }: { text: string | null }) {
  return text === null ? null : (
    <Alert variant="destructive">
      <AlertDescription>{text}</AlertDescription>
    </Alert>
  );
}

export function PhaseWork({ proposal, contract, work, canWrite }: { proposal: Proposal; contract: ProposalContract; work: ProposalWork; canWrite: boolean }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const { has } = useCapabilities();
  const { busy, problem, act } = useAct();
  const phase = work.data?.phases.find((p) => p.phase_id === contract.phase_id);
  if (!phase) return null;
  const invoices = phase.invoices;
  const mayInvoice = has(QUOTES_WRITE) && has(INVOICES_WRITE) && contract.quote_id !== null;
  const deliver = (delivered: boolean) => act('deliver', async () => work.replace(await proposalDocumentsApi.deliver(proposal.id, phase.phase_id, delivered)));

  return (
    <div className="space-y-3 border-t border-border p-4 text-sm" data-testid={`phase-work-${phase.phase_id}`}>
      {invoices !== null && (
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0 flex-1 basis-60 space-y-1">
            <h3 className="font-semibold">{t('proposals.work.invoices', 'Invoices')}</h3>
            {invoices.length === 0 ? (
              <p className="text-muted-foreground">
                {proposal.deposit_bp >= 10000
                  ? t('proposals.work.allFirst', 'None yet. All of it is paid when it is accepted.')
                  : proposal.deposit_bp <= 0
                    ? t('proposals.work.allLater', 'None yet. All of it is paid when it is delivered.')
                    : t('proposals.work.shares', 'None yet. {percent}% is paid when it is accepted, and the rest when it is delivered.', { percent: percentText(proposal.deposit_bp) })}
              </p>
            ) : (
              <ul className="divide-y divide-border">
                {invoices.map((invoice) => (
                  <li key={invoice.id} className="flex min-h-10 flex-wrap items-center justify-between gap-x-4 gap-y-1 py-2" data-testid={`phase-invoice-${invoice.id}`}>
                    <span className="flex flex-wrap items-center gap-2">
                      <Link href={`/money/invoices/${invoice.id}`} className="text-link underline-offset-4 hover:underline">
                        {invoice.number ? (
                          <bdi dir="ltr" className="font-mono">
                            {invoice.number}
                          </bdi>
                        ) : (
                          t('deals.invoiceDraft', 'Draft invoice')
                        )}
                      </Link>
                      <span className="text-muted-foreground">{invoice.on_delivery ? t('proposals.work.onDelivery', 'On delivery') : t('proposals.work.onAccepting', 'On accepting')}</span>
                    </span>
                    <span className="flex flex-wrap items-center gap-3">
                      <Money minor={invoice.total_minor} currency={invoice.currency} />
                      {invoice.status === 'draft' ? (
                        <Badge variant="outline" className="border-dashed">
                          {t('proposals.work.notSent', 'Not sent yet')}
                        </Badge>
                      ) : (
                        <span className="text-muted-foreground">
                          {t('deals.paid', 'paid')} <Money minor={invoice.paid_minor} currency={invoice.currency} />
                        </span>
                      )}
                    </span>
                  </li>
                ))}
              </ul>
            )}
          </div>
          {invoices.length === 0 && mayInvoice && (
            <Button
              variant="outline"
              size="sm"
              loading={busy === 'invoices'}
              disabled={busy !== null}
              data-testid={`make-invoices-${phase.phase_id}`}
              onClick={() =>
                void act('invoices', async () => {
                  await salesApi.convert(contract.quote_id ?? 0, 'invoice');
                  work.replace(await proposalDocumentsApi.hours(proposal.id));
                })
              }
            >
              <Icon name="invoice" />
              {t('proposals.work.makeInvoices', 'Make the invoices')}
            </Button>
          )}
        </div>
      )}
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p>
          {phase.delivered_at !== null
            ? phase.delivered_by_name
              ? t('proposals.work.deliveredBy', 'Delivered on {date}, marked by {name}', { date: dates.date(phase.delivered_at) ?? '', name: phase.delivered_by_name })
              : t('proposals.work.delivered', 'Delivered on {date}', { date: dates.date(phase.delivered_at) ?? '' })
            : t('proposals.work.notDelivered', 'Not delivered yet')}
        </p>
        {canWrite && (
          <Button variant="outline" size="sm" loading={busy === 'deliver'} disabled={busy !== null} onClick={() => void deliver(phase.delivered_at === null)} data-testid={`deliver-${phase.phase_id}`}>
            {phase.delivered_at === null ? t('proposals.work.deliver', 'Mark as delivered') : t('proposals.work.undeliver', 'Not delivered after all')}
          </Button>
        )}
      </div>
      <Problem text={problem} />
    </div>
  );
}

/** The proposal's project in Taskaat, or what is missing for one. */
export function TaskaatState({ proposalId, work, canWrite }: { proposalId: number; work: ProposalWork; canWrite: boolean }) {
  const t = useTranslation('admin');
  const { busy, problem, act } = useAct();
  const taskaat = work.data?.taskaat;
  if (!taskaat || (taskaat.project_id === null && taskaat.missing === 0)) return null;

  if (!taskaat.connected) {
    return (
      <p className="text-sm text-muted-foreground" data-testid="taskaat-state">
        {t('proposals.taskaat.connect', 'Connect Taskaat and each accepted option gets its own task.')}{' '}
        <Link href="/tasks" className="text-link underline-offset-4 hover:underline">
          {t('proposals.taskaat.openTasks', 'Open Tasks')}
        </Link>
      </p>
    );
  }
  return (
    <div className="space-y-3 text-sm" data-testid="taskaat-state">
      <div className="flex flex-wrap items-center gap-3">
        {taskaat.project_id !== null && (
          <Button variant="outline" size="sm" asChild>
            <Link href={`/boards/${encodeURIComponent(taskaat.project_id)}`} data-testid="taskaat-board">
              <Icon name="kanban" />
              {t('proposals.taskaat.board', 'Open its board')}
            </Link>
          </Button>
        )}
        {taskaat.missing > 0 &&
          (taskaat.working ? (
            <span role="status" className="text-muted-foreground">
              {t('proposals.taskaat.working', 'The tasks are being made now.')}
            </span>
          ) : (
            <>
              <span className="text-muted-foreground">{t('proposals.taskaat.missing', 'Options without a task: {count}.', { count: taskaat.missing })}</span>
              {canWrite && taskaat.may_make && (
                <Button
                  variant="outline"
                  size="sm"
                  loading={busy !== null}
                  onClick={() => void act('tasks', async () => work.replace(await proposalDocumentsApi.makeTasks(proposalId)))}
                  data-testid="make-tasks"
                >
                  {taskaat.problem === null ? t('proposals.taskaat.make', 'Make the tasks') : t('proposals.tryAgain', 'Try again')}
                </Button>
              )}
            </>
          ))}
      </div>
      {taskaat.missing > 0 && taskaat.problem !== null && !taskaat.working && (
        <Alert data-testid="taskaat-problem">
          <AlertDescription>
            {t('proposals.taskaat.problem', 'The tasks could not be made:')} <bdi>{taskaat.problem}</bdi>
          </AlertDescription>
        </Alert>
      )}
      <Problem text={problem} />
    </div>
  );
}
