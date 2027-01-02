'use client';

/**
 * Approvals (screen A03; TplAgentApprovals, TplAgentApprovalsAr; WHIT-809).
 *
 * Where a person decides what agents asked to do with a permission they set
 * to "Ask first" (register 7.5a, 7.5b). Waiting proposals come one at a time,
 * oldest first, beside today's activity; Decided keeps the record; All
 * activity is the whole timeline, filterable by agent.
 *
 * Only the granting person decides (owner decision 10): the list is the
 * caller's own, from `GET /api/me/agent-proposals`, and approving runs the
 * operation as their delegate after the server checks everything again.
 * Nothing moves on until the server has answered, so a card never claims a
 * decision that did not land.
 *
 * AQ.1 (`TplApprovalsList`): a List view beside One at a time lets Ordinary
 * (tier-1) proposals be approved together; the rest open on their own. The
 * choice stands at the end of the tabs, on Waiting, the only one it changes
 * (WHIT-1824). The tabs and everything under them are one card, as in the Inbox
 * (WHIT-2261).
 */

import { useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import { TabsCard, TabsCardContent, TabsCardList, TabsContent, TabsTrigger } from '@whity/ui/tabs';
import type { ActionProposalLabels } from '@whity/ui/action-proposal';
import { ApprovalQueue, type ApprovalQueueItem } from '@whity/ui/approval-queue';
import { AgentActivity } from '@whity/ui/agent-activity';
import { UndoBar, type UndoBarLabels } from '@whity/ui/undo-bar';
import { EmptyState } from '@whity/ui/empty-state';
import { AreaError, LoadingRows } from '@whity/ui/page-states';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';
import { AdminHeader } from '@/components/admin/admin-header';
import { EasyAnswer } from '@/components/easy/easy-answer';
import { EasyOr } from '@/components/easy/easy-parts';
import { WAITING_CHANGED_EVENT } from '@/lib/waiting-changed';
import { api } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import {
  actionActivity,
  agentName,
  isToday,
  newestFirst,
  plainSummary,
  impactPlanOf,
  oldestFirst,
  proposalActivity,
  undoSecondsLeft,
  undoWindowWords,
  type AgentAction,
  type AgentProposal,
  type ProposalWords,
} from '@/components/agents/proposals';
import { useForYou } from '@/components/agents/use-for-you';
import { useProposalRefusal } from '@/components/agents/use-proposal-refusal';
import { cardChanges } from '@/components/agents/other-languages';
import { proposalChanges } from '@/components/agents/proposal-changes';
import { Icon } from '@whity/ui/icon';
import { DropdownMenu, DropdownMenuContent, DropdownMenuRadioGroup, DropdownMenuRadioItem, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { useImpactPlanCard } from '@/components/agents/impact-plan';
import { useNotRunReason } from '@/components/agents/not-run';
import { PreviewFailedLine, TryPreviewAgain } from '@/components/agents/preview-failed';
import { SentInFull } from '@/components/agents/sent-in-full';
import { SubjectParts } from '@/components/agents/proposal-subject';
import { EditProposalDialog } from './edit-proposal-dialog';
import { ApprovalsList } from './approvals-list';
import { DecidedList } from './decided-list';
import { useDateWords } from '@/components/agents/date-words';
import { ListItems } from './list-items';
import { ListReview } from './list-review';
import { keepChoices } from '@/lib/list-review-choices';
import { useAuth } from '@/lib/auth-context';
import {
  ConfirmItsYouDialog,
  isIdentityCheckFailure,
  startProposalIdentityCheck,
  useIdentityCheckProblem,
  useFreshSignInReturn,
  type IdentityCheck,
} from '@/components/security/confirm-its-you-dialog';

/** In easy mode, what waits comes as one question at a time (docs/design/53-easy-mode.md). */
export default function ApprovalsPage() {
  return (
    <EasyOr easy={<EasyAnswer />}>
      <Approvals />
    </EasyOr>
  );
}

function Approvals() {
  const t = useTranslation('admin');
  const checkProblem = useIdentityCheckProblem();
  const forYou = useForYou();
  const language = useFormattingLocale();
  const dateWords = useDateWords();
  const dates = useDateDisplay();
  // Times through the shared date display: local, and nothing at all when the
  // workspace hides dates.
  const clock = (value: string): string => dates.time(value) ?? '';
  const { addToast } = useToast();
  const { user } = useAuth();
  const [tab, setTab] = useState('waiting');
  // The Inbox opens the very proposal its row is about (WHIT-1816).
  const query = useSearchParams();
  const asked = query?.get('proposal') ?? null;
  // Opened from a chat (WHIT-2039): numbers only, so the way back leads to a chat and nowhere else.
  const numberIn = (name: string) => (/^\d+$/.test(query?.get(name) ?? '') ? query?.get(name) : null);
  const chatId = numberIn('chat');
  const backToChat = chatId ? `/chat?c=${chatId}${numberIn('m') ? `&m=${numberIn('m')}` : ''}${numberIn('t') ? `&t=${numberIn('t')}` : ''}` : null;
  const [currentId, setCurrentId] = useState<string | undefined>(asked ?? undefined);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [editing, setEditing] = useState<AgentProposal | null>(null);
  const [undoingId, setUndoingId] = useState<number | null>(null);
  // One at a time stays the default (AQ.1).
  const [view, setView] = useState<'one' | 'list'>('one');
  const [bulkBusy, setBulkBusy] = useState(false);
  // WHIT-1042: destructive impact plans the person ticked, by proposal id.
  const [acknowledged, setAcknowledged] = useState<ReadonlySet<number>>(() => new Set());
  // WHIT-1766: the items the person unticked, by list.
  const [leftOut, setLeftOut] = useState<ReadonlyMap<number, Set<number>>>(() => new Map());
  // AG.1: a Needs verifying proposal is approved only after "confirm it's you".
  const [gated, setGated] = useState<{
    proposal: AgentProposal;
    args?: Record<string, unknown>;
    extra: { acknowledgedDestructive?: boolean; reason?: string };
    check: IdentityCheck;
  } | null>(null);
  const [gateError, setGateError] = useState<string | null>(null);
  // Back from signing in again: the same proposal, ready to approve.
  const signInOutcome = useFreshSignInReturn<NonNullable<typeof gated>>(setGated);
  const impactPlanCard = useImpactPlanCard();

  // The undo meters count down without a request: the window's end is known.
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const timer = setInterval(() => setNow(Date.now()), 30_000);
    return () => clearInterval(timer);
  }, []);

  const refusal = useProposalRefusal();
  const proposals = useFetch<AgentProposal[]>(async () => {
    const { data, response } = await api.GET('/api/v1/me/agent-proposals');
    if (!response.ok) {
      throw new Error(`Approvals answered ${response.status}`);
    }
    const body = data as unknown as { data?: AgentProposal[] };
    return body.data ?? [];
  }, []);

  // What agents did, Allowed calls included (WHIT-812). A failed read leaves the
  // timeline to the proposals rather than failing the page.
  const actions = useFetch<AgentAction[]>(async () => {
    const { data, response } = await api.GET('/api/v1/me/agent-actions');
    if (!response.ok) return [];
    const body = data as unknown as { data?: AgentAction[] };
    return body.data ?? [];
  }, []);

  const all = useMemo(() => proposals.data ?? [], [proposals.data]);
  const waiting = useMemo(() => oldestFirst(all.filter((p) => p.status === 'waiting')), [all]);
  const decided = useMemo(() => all.filter((p) => p.status !== 'waiting'), [all]);

  const you = t('approvals.decided.you', 'You');
  const words: ProposalWords = {
    arabic: language === 'ar',
    unknownAgent: t('approvals.agent.unknown', 'An agent'),
    minute: t('approvals.undo.minute', '1 minute'),
    minutes: (n) => t('approvals.undo.minutes', '{n} minutes', { n }),
    hour: t('approvals.undo.hour', '1 hour'),
    hours: (n) => t('approvals.undo.hours', '{n} hours', { n }),
    day: t('approvals.undo.day', '1 day'),
    days: (n) => t('approvals.undo.days', '{n} days', { n }),
    acted: t('approvals.activity.acted', '{summary}'),
    asked: t('approvals.activity.asked', 'Asked: {summary}'),
    approved: t('approvals.activity.approved', 'Approved: {summary}'),
    declined: t('approvals.activity.declined', 'Declined: {summary}'),
  };
  const labels: ActionProposalLabels = {
    forYou: t('approvals.list.forYou', 'for you'),
    waiting: t('approvals.status.waiting', 'Waiting for your approval'),
    approved: t('approvals.status.approved', 'Approved'),
    declined: t('approvals.status.declined', 'Declined'),
    expired: t('approvals.status.expired', 'Expired'),
    undone: t('approvals.status.undone', 'Undone'),
    undoneBy: t('approvals.status.undoneBy', 'Undone by {name}'),
    approve: t('approvals.approve', 'Approve'),
    decline: t('approvals.decline', 'Decline'),
    edit: t('approvals.edit', 'Edit'),
    undo: t('approvals.undo', 'Undo'),
    askAgain: t('approvals.askAgain', 'Ask again'),
    uses: t('approvals.uses', 'Uses'),
    reversible: t('approvals.reversible', 'Can be undone'),
    reversibleFor: t('approvals.reversibleFor', 'Can be undone for {window}'),
    irreversible: t('approvals.irreversible', "Can't be undone"),
    before: t('approvals.before', 'Now'),
    after: t('approvals.after', 'After'),
    showAll: t('approvals.showAll', 'Show all {count} changes'),
    showLess: t('approvals.showLess', 'Show less'),
    openAllFirst: t('approvals.openAllFirst', 'Open all {count} changes to approve'),
  };

  const undoBarLabels: UndoBarLabels = {
    undo: t('approvals.undo', 'Undo'),
    left: t('approvals.undoBar.left', '{time} left to undo'),
    expired: t('approvals.undoBar.expired', 'Can no longer be undone'),
    undone: t('approvals.status.undone', 'Undone'),
    undoneBy: t('approvals.status.undoneBy', 'Undone by {name}'),
  };

  /** Undo runs on the server, re-checked; it can refuse, and says why. */
  const undo = async (action: AgentAction) => {
    setUndoingId(action.id);
    try {
      const { error, response } = await api.POST('/api/v1/me/agent-actions/{id}/undo', {
        params: { path: { id: action.id } },
        // The spec lists no body here; the server has always been sent an empty one.
        body: {} as never,
      });
      if (!response.ok) {
        addToast(refusal(error, t('approvals.error.undo', 'That could not be undone.')), 'error', 8000);
      } else {
        addToast(t('approvals.toast.undone', 'Undone: {summary}').replace('{summary}', plainSummary(action, words)), 'info');
      }
      proposals.refetch();
      actions.refetch();
    } catch {
      addToast(t('approvals.error.undo', 'That could not be undone.'), 'error', 8000);
    } finally {
      setUndoingId(null);
    }
  };

  const cardProps = (proposal: AgentProposal) => {
    const action = proposal.action ?? null;
    const canUndo = action !== null && undoSecondsLeft(action, now) !== null;
    return {
    agent: agentName(proposal, words),
    onBehalfOf: true as const,
    title: plainSummary(proposal, words),
    // What it is about, under the title, as the Inbox row says it (WHIT-1641).
    summary: proposal.subject ? <SubjectParts subject={proposal.subject} /> : undefined,
    // Bare ids say nothing: when the change couldn't be shown, the card says that instead.
    changes: proposal.previewFailed ? [] : cardChanges(proposalChanges(proposal, language, dateWords)),
    children: proposal.previewFailed ? <PreviewFailedLine /> : proposal.items ? undefined : <SentInFull call={proposal} />,
    scope: proposal.permissions,
    // No undo window means the server will not undo it. Once run, only while
    // its window is open: past that, the card says it can't be undone.
    reversible: action === null ? Boolean(proposal.undoWindowSeconds) : canUndo || action.status === 'undone',
    // The window means something only while it can still be used.
    undoWindow: action === null || canUndo ? undoWindowWords(proposal.undoWindowSeconds, words) : undefined,
    status: proposal.status,
    decidedAt: proposal.decidedAt ? clock(proposal.decidedAt) : undefined,
    undoneBy: action?.undoneBy?.name ?? undefined,
    busy: action !== null && undoingId === action.id,
    onUndo: canUndo && action !== null ? () => void undo(action) : undefined,
    labels: { ...labels, forYou: forYou(proposal) },
    // WHIT-1042: decided, a Whity Builder publish or roll back still reads as its plan.
    ...(() => {
      const plan = impactPlanOf(proposal);
      return plan
        ? impactPlanCard(plan, {
            acknowledged: false,
            onAcknowledge: () => undefined,
            onAskToFix: () => undefined,
            busy: false,
            agent: agentName(proposal, words),
            waiting: false,
          })
        : {};
    })(),
    };
  };

  /** After a decision, show the next one in the queue, never jump back to the start. */
  const advanceFrom = (id: number) => {
    const index = waiting.findIndex((p) => p.id === id);
    const next = waiting[index + 1] ?? waiting[index - 1];
    setCurrentId(next ? String(next.id) : undefined);
  };

  const notRunReason = useNotRunReason();
  const decide = async (
    proposal: AgentProposal,
    verdict: 'approve' | 'decline',
    args?: Record<string, unknown>,
    extra: { acknowledgedDestructive?: boolean; reason?: string; code?: string; items?: number[]; fingerprint?: string } = {},
  ) => {
    setBusyId(proposal.id);
    try {
      if (verdict === 'approve' && proposal.tier === 3 && extra.code === undefined) {
        const started = await startProposalIdentityCheck(proposal.id);
        if ('error' in started) {
          addToast(checkProblem(started.body) ?? refusal(started.body, t('twoStep.identity.failed', 'We could not start the check. Try again in a few minutes.')), 'error', 6000);
          return;
        }
        setGateError(null);
        setGated({ proposal, args, extra, check: started.check });
        return;
      }
      const path = { params: { path: { id: proposal.id } }, body: { ...(args ? { arguments: args } : {}), ...extra } as never };
      const { data, error, response } =
        verdict === 'approve'
          ? await api.POST('/api/v1/me/agent-proposals/{id}/approve', path)
          : await api.POST('/api/v1/me/agent-proposals/{id}/decline', path);
      const body = ((data ?? error ?? null) as unknown) as
        | { data?: AgentProposal | null; error?: string }
        | null;
      if (!response.ok && extra.code !== undefined && isIdentityCheckFailure(error)) {
        setGateError(t('twoStep.identity.wrong', 'That code is not right or has expired.'));
        return;
      }
      setGated(null);
      if (!response.ok) {
        addToast(
          refusal(error, t('approvals.error.decide', 'That decision could not be saved. Try again.')),
          'error',
          6000,
        );
        // Something in a list changed, or it was decided elsewhere: show it as it is now.
        if (proposal.items) proposals.refetch();
        return;
      }
      if (proposal.items && user) keepChoices(user.id, proposal.id, {});
      const result = body?.data?.result as { isError?: boolean } | null | undefined;
      const ranItems = verdict === 'approve' ? (body?.data?.items ?? null) : null;
      if (ranItems !== null) {
        // A list: what was done of what the person kept, and where the rest is explained.
        const kept = ranItems.filter((row) => row.status !== 'left_out');
        const done = kept.filter((row) => row.status === 'done').length;
        addToast(
          t('approvals.toast.listRan', '{done} of {count} done. Decided shows each one.')
            .replace('{done}', String(done))
            .replace('{count}', String(kept.length)),
          done === kept.length ? 'success' : 'error',
          10000,
          { label: t('approvals.toast.seeDecided', 'See them'), onClick: () => setTab('decided') },
        );
      } else if (verdict === 'approve' && result?.isError) {
        const why = body?.data ? notRunReason(body.data) : null;
        const said = plainSummary(proposal, words);
        addToast(
          why === null
            ? t('approvals.toast.failed', 'Approved, but it did not run: {summary}').replace('{summary}', () => said)
            : t('approvals.toast.failedWhy', 'Approved, but it did not run: {summary}. {why}', { summary: said, why }),
          'error',
          15000,
          { label: t('approvals.toast.seeDecided', 'See them'), onClick: () => setTab('decided') },
        );
      } else {
        // 7.5c: ten seconds with Undo on the toast, then Undo stays on the card
        // and the activity row for the rest of the window.
        const ran = verdict === 'approve' ? (body?.data?.action ?? null) : null;
        addToast(
          (verdict === 'approve'
            ? t('approvals.toast.approved', 'Approved: {summary}')
            : t('approvals.toast.declined', 'Declined: {summary}')
          ).replace('{summary}', plainSummary(proposal, words)),
          verdict === 'approve' ? 'success' : 'info',
          10000,
          ran !== null && ran.undoableUntil
            ? { label: t('approvals.undo', 'Undo'), onClick: () => void undo(ran) }
            : undefined,
        );
      }
      advanceFrom(proposal.id);
      setEditing(null);
      proposals.refetch();
      actions.refetch();
      window.dispatchEvent(new Event(WAITING_CHANGED_EVENT));
    } catch {
      addToast(t('approvals.error.decide', 'That decision could not be saved. Try again.'), 'error', 6000);
    } finally {
      setBusyId(null);
    }
  };

  /** AQ.1: Ordinary proposals together; the server approves only tier 1 and says what it refused. */
  const approveTogether = async (chosen: AgentProposal[]) => {
    setBulkBusy(true);
    try {
      const { data, error, response } = await api.POST('/api/v1/me/agent-proposals/bulk-approve', {
        body: { ids: chosen.map((p) => p.id) },
      });
      const body = ((data ?? error ?? null) as unknown) as
        | { data?: { approved: AgentProposal[]; refused: { id: number; reason: string }[] }; error?: string }
        | null;
      if (!response.ok || !body?.data) {
        addToast(refusal(error, t('approvals.error.decide', 'That decision could not be saved. Try again.')), 'error', 6000);
        return;
      }
      const { approved, refused } = body.data;
      const failed = approved.filter((p) => (p.result as { isError?: boolean } | null)?.isError);
      const ran = approved.length - failed.length;
      if (ran > 0) {
        addToast(
          t('approvals.toast.approvedN', 'Approved {count}. Each can be undone on its own in Decided.').replace('{count}', String(ran)),
          'success',
          10000,
          { label: t('approvals.toast.seeDecided', 'See them'), onClick: () => setTab('decided') },
        );
      }
      if (failed.length > 0) {
        addToast(
          t('approvals.toast.approvedNotRun', '{count} approved but did not run. Decided says why.', { count: failed.length }),
          'error',
          8000,
          { label: t('approvals.toast.seeDecided', 'See them'), onClick: () => setTab('decided') },
        );
      }
      if (refused.length > 0) {
        addToast(
          t('approvals.toast.someLeft', '{count} did not go through and are still here to open one by one.', { count: refused.length }),
          'error',
          8000,
        );
      }
      proposals.refetch();
      actions.refetch();
      window.dispatchEvent(new Event(WAITING_CHANGED_EVENT));
    } catch {
      addToast(t('approvals.error.decide', 'That decision could not be saved. Try again.'), 'error', 6000);
    } finally {
      setBulkBusy(false);
    }
  };

  const declineTogether = async (chosen: AgentProposal[]) => {
    setBulkBusy(true);
    let declined = 0;
    try {
      for (const proposal of chosen) {
        const { response } = await api.POST('/api/v1/me/agent-proposals/{id}/decline', {
          params: { path: { id: proposal.id } },
          body: {} as never,
        });
        if (response.ok) declined += 1;
      }
      addToast(t('approvals.toast.declinedN', 'Declined {count}.').replace('{count}', String(declined)), 'info');
      if (declined < chosen.length) {
        addToast(t('approvals.error.decide', 'That decision could not be saved. Try again.'), 'error', 6000);
      }
    } finally {
      proposals.refetch();
      actions.refetch();
      window.dispatchEvent(new Event(WAITING_CHANGED_EVENT));
      setBulkBusy(false);
    }
  };

  const openOnItsOwn = (proposal: AgentProposal) => {
    setCurrentId(String(proposal.id));
    setView('one');
  };

  const queueItems: ApprovalQueueItem[] = waiting.map((proposal) => {
    const plan = impactPlanOf(proposal);
    const ticked = acknowledged.has(proposal.id);
    const out = leftOut.get(proposal.id) ?? new Set<number>();
    const kept = (proposal.items ?? []).map((row) => row.item).filter((item) => !out.has(item));
    return {
      id: String(proposal.id),
      ...cardProps(proposal),
      busy: busyId === proposal.id,
      onApprove: () => void decide(proposal, 'approve', undefined, plan && ticked ? { acknowledgedDestructive: true } : {}),
      onDecline: () => void decide(proposal, 'decline'),
      onEdit: () => setEditing(proposal),
      // Check first: Approve works once every change has been opened.
      approveAfterAll: proposal.tier !== 1,
      // WHIT-1766: a list shows every item, and approves the ones still ticked.
      ...(proposal.items
        ? {
            onEdit: undefined,
            onApprove: () => void decide(proposal, 'approve', undefined, { items: kept }),
            // The whole list stands above Approve.
            approveDisabled: kept.length === 0,
            labels: { ...labels, approve: t('approvals.list.approveN', 'Approve {count}').replace('{count}', String(kept.length)) },
            undoText: proposal.undoWindowSeconds
              ? t('approvals.items.undoEach', 'Each one can be undone on its own for {window}').replace(
                  '{window}',
                  undoWindowWords(proposal.undoWindowSeconds, words) ?? '',
                )
              : t('approvals.items.noUndo', 'These can’t be undone, so look at each one first'),
            children: (
              <ListItems
                proposal={proposal}
                leftOut={out}
                onLeftOutChange={(next) => setLeftOut((current) => new Map(current).set(proposal.id, next))}
              />
            ),
          }
        : {}),
      // WHIT-2294: one thing at a time, for whoever the server says what each item does.
      ...(proposal.items && proposal.listFacts && !proposal.previewFailed && user
        ? {
            card: (
              <ListReview
                proposal={proposal}
                profileId={user.id}
                words={words}
                askedAt={clock(proposal.createdAt)}
                busy={busyId === proposal.id}
                onApprove={(items) => void decide(proposal, 'approve', undefined, { items, ...(proposal.fingerprint ? { fingerprint: proposal.fingerprint } : {}) })}
                onDecline={() => void decide(proposal, 'decline')}
              />
            ),
          }
        : {}),
      // WHIT-1042: a Whity Builder publish or roll back reads as its impact plan.
      ...(plan
        ? impactPlanCard(plan, {
            acknowledged: ticked,
            onAcknowledge: (value) =>
              setAcknowledged((current) => {
                const next = new Set(current);
                if (value) next.add(proposal.id);
                else next.delete(proposal.id);
                return next;
              }),
            onAskToFix: (reason) => void decide(proposal, 'decline', undefined, { reason }),
            busy: busyId === proposal.id,
            agent: agentName(proposal, words),
          })
        : {}),
      // WHIT-1641: nobody approves what couldn't be shown; the server refuses it as well.
      ...(proposal.previewFailed
        ? {
            onApprove: undefined,
            onEdit: undefined,
            children: <PreviewFailedLine />,
            actions: <TryPreviewAgain proposal={proposal} onShown={() => proposals.refetch()} size="sm" disabled={busyId === proposal.id} />,
          }
        : {}),
    };
  });

  // Derived each render: a few dozen rows at most (the list is capped at 50).
  const actionExtra = (action: AgentAction) => {
    if (!action.undoWindowSeconds) return undefined;
    const left = undoSecondsLeft(action, now);
    return (
      <UndoBar
        state={action.status === 'undone' ? 'undone' : left !== null ? 'open' : 'expired'}
        remainingLabel={undoWindowWords(left, words)}
        remaining={left ?? 0}
        total={action.undoWindowSeconds}
        undoneBy={action.undoneBy?.name ?? undefined}
        busy={undoingId === action.id}
        onUndo={() => void undo(action)}
        labels={undoBarLabels}
      />
    );
  };
  const activity = newestFirst([
    ...proposalActivity(all, { words, you, time: clock }),
    ...actionActivity(actions.data ?? [], { words, time: clock, extra: actionExtra }),
  ]);
  const today = activity.filter((item) => item.dateTime !== undefined && isToday(item.dateTime));

  return (
    <div>
      {backToChat && (
        <Link href={backToChat} className="mb-2 inline-flex min-h-11 items-center gap-1.5 text-sm font-medium hover:underline">
          <Icon name="chevron-left" size={16} aria-hidden />
          {t('approvals.backToChat', 'Back to the chat')}
        </Link>
      )}
      <AdminHeader
        title={t('approvals.title', 'Approvals')}
        description={t('approvals.description.appsAskFirst', 'AI apps and agents ask here before they do anything you set to “Ask first”.')}
      />

      <TabsCard value={tab} onValueChange={setTab}>
        <TabsCardList
          aria-label={t('approvals.title', 'Approvals')}
          end={
            !proposals.error && tab === 'waiting' && (waiting.length > 0 || view === 'list') && <ReviewChoice value={view} onChange={setView} />
          }
        >
          <TabsTrigger value="waiting">
            {t('approvals.tab.waiting', 'Waiting')}
            {waiting.length > 0 && <span className="text-xs text-muted-foreground tabular-nums">{waiting.length}</span>}
          </TabsTrigger>
          <TabsTrigger value="decided">{t('approvals.tab.decided', 'Decided')}</TabsTrigger>
          <TabsTrigger value="activity">{t('approvals.tab.activity', 'All activity')}</TabsTrigger>
        </TabsCardList>

        {proposals.error ? (
          <TabsContent value={tab}>
            <AreaError
              // Said here, not where it failed: the load can fail before the Arabic texts are in.
              message={t('approvals.error.list', 'Your approvals could not be loaded.')}
              retryLabel={t('approvals.tryAgain', 'Try again')}
              onRetry={() => proposals.refetch()}
            />
          </TabsContent>
        ) : (
          <>
            <TabsContent value="waiting">
              {proposals.loading && !proposals.data ? (
                <LoadingRows
                  label={t('approvals.loading', 'Loading…')}
                  headers={[t('approvals.loading.agent', 'Agent'), t('approvals.loading.request', 'Request')]}
                  rows={3}
                />
              ) : view === 'list' ? (
                <ApprovalsList
                  proposals={waiting}
                  words={words}
                  onOpen={openOnItsOwn}
                  onApproveTogether={approveTogether}
                  onDeclineTogether={declineTogether}
                  busy={bulkBusy}
                  now={now}
                />
              ) : (
                <div className="grid grid-cols-[minmax(0,1fr)] gap-6 p-4 sm:p-6 lg:grid-cols-[minmax(0,560px)_minmax(0,1fr)]">
                  <ApprovalQueue
                    items={queueItems}
                    currentId={currentId}
                    onCurrentChange={setCurrentId}
                    label={t('approvals.title', 'Approvals')}
                    labels={{
                      position: t('approvals.queue.position', '{index} of {count} waiting'),
                      order: t('approvals.queue.order', 'oldest first'),
                      previous: t('approvals.queue.previous', 'Previous'),
                      next: t('approvals.queue.next', 'Next'),
                      doneTitle: t('approvals.queue.doneTitle', 'All caught up'),
                      doneDescription: t(
                        'approvals.queue.doneDescription',
                        'Nothing is waiting for you. New requests from agents appear here.',
                      ),
                    }}
                  />
                  <section className="grid h-fit grid-cols-[minmax(0,1fr)] gap-3 border-t border-border pt-6 lg:border-s lg:border-t-0 lg:ps-6 lg:pt-0">
                    <div>
                      <h2 className="text-lg font-semibold">{t('approvals.today.title', 'Today')}</h2>
                      <p className="text-sm text-muted-foreground">
                        {t('approvals.today.description', 'What agents asked, and what you decided')}
                      </p>
                    </div>
                    {today.length > 0 ? (
                      <AgentActivity items={today} label={t('approvals.today.title', 'Today')} labels={{ forYou: labels.forYou }} />
                    ) : (
                      <p className="text-sm text-muted-foreground">
                        {t('approvals.today.empty', 'Nothing from agents yet today.')}
                      </p>
                    )}
                  </section>
                </div>
              )}
            </TabsContent>

            <TabsContent value="decided">
              {decided.length === 0 ? (
                <EmptyState
                  title={t('approvals.decided.emptyTitle', 'Nothing decided yet')}
                  description={t('approvals.decided.emptyDescription', 'Suggestions you approve or decline stay here.')}
                />
              ) : (
                <DecidedList
                  proposals={decided}
                  words={words}
                  me={user?.display_name || you}
                  now={now}
                  undoingId={undoingId}
                  onUndo={(action) => void undo(action)}
                />
              )}
            </TabsContent>

            <TabsCardContent value="activity">
              {activity.length === 0 ? (
                <EmptyState
                  title={t('approvals.activity.emptyTitle', 'No agent activity')}
                  description={t(
                    'approvals.activity.emptyDescription',
                    'When an agent asks for something, it shows here.',
                  )}
                />
              ) : (
                <div className="max-w-[720px]">
                  <AgentActivity
                    items={activity}
                    filter
                    label={t('approvals.tab.activity', 'All activity')}
                    labels={{ all: t('approvals.activity.all', 'All'), filter: t('approvals.activity.filter', 'Filter by agent'), forYou: labels.forYou }}
                  />
                </div>
              )}
            </TabsCardContent>
          </>
        )}
      </TabsCard>

      {editing && (
        <EditProposalDialog
          proposal={editing}
          agent={agentName(editing, words)}
          busy={busyId === editing.id}
          onCancel={() => setEditing(null)}
          onApprove={(args) => void decide(editing, 'approve', args)}
        />
      )}
      <ConfirmItsYouDialog
        check={gated?.check ?? null}
        busy={gated !== null && busyId === gated.proposal.id}
        error={gateError}
        resume={gated}
        signInOutcome={signInOutcome}
        onCancel={() => setGated(null)}
        onClearError={() => setGateError(null)}
        onConfirm={(code) => {
          if (gated !== null) void decide(gated.proposal, 'approve', gated.args, { ...gated.extra, code });
        }}
      />
    </div>
  );
}

/** One at a time, or a list. A phone has room for the icon only. */
function ReviewChoice({ value, onChange }: { value: 'one' | 'list'; onChange: (value: 'one' | 'list') => void }) {
  const t = useTranslation('admin');
  const label = { one: t('approvals.view.one', 'One at a time'), list: t('approvals.view.list', 'List') };
  return (
    <DropdownMenu>
      <DropdownMenuTrigger
        className="inline-flex h-10 items-center gap-2 rounded-control px-3 text-sm font-medium outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring max-sm:h-11 max-sm:w-11 max-sm:justify-center max-sm:px-0"
        aria-label={`${t('approvals.view', 'How to review')}: ${label[value]}`}
        data-testid="approvals-view"
      >
        <Icon name="view" size={16} />
        <span className="max-sm:hidden">{label[value]}</span>
        <Icon name="chevron-down" size={16} className="max-sm:hidden" />
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="min-w-48">
        <DropdownMenuRadioGroup value={value} onValueChange={(next) => onChange(next === 'list' ? 'list' : 'one')}>
          {(['one', 'list'] as const).map((view) => (
            <DropdownMenuRadioItem key={view} value={view} className="min-h-10 max-sm:min-h-11">
              {label[view]}
            </DropdownMenuRadioItem>
          ))}
        </DropdownMenuRadioGroup>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
