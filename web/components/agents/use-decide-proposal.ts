'use client';

/**
 * Deciding an agent's proposal from a row, on Home and in the Inbox: the
 * answer, the toast with Undo (for a decline too) while the server allows it, and the word to the
 * menu that its count changed. The caller shows only proposals a row may
 * decide (`changesInRow` says which have to be opened first).
 */

import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { WAITING_CHANGED_EVENT } from '@/lib/waiting-changed';
import { didNotRun, useNotRunReason } from './not-run';
import { useProposalRefusal } from './use-proposal-refusal';
import { plainSummary, type AgentAction, type AgentProposal } from './proposals';

/** Answers whether the decision was saved. `onDecided` also runs after an undo. */
export function useDecideProposal(onDecided: () => void) {
  const t = useTranslation('common');
  const locale = useFormattingLocale();
  const { addToast } = useToast();
  const refusal = useProposalRefusal();
  const notRunReason = useNotRunReason();

  const undo = async (action: AgentAction) => {
    const { error, response } = await api.POST('/api/v1/me/agent-actions/{id}/undo', {
      params: { path: { id: action.id } },
      body: {} as never,
    });
    addToast(
      response.ok
        ? t('dashboard.waiting.undone', 'Undone: {summary}').replace('{summary}', action.summary)
        : refusal(error, t('dashboard.waiting.undoFailed', 'That could not be undone.')),
      response.ok ? 'info' : 'error',
      response.ok ? 3000 : 8000
    );
    window.dispatchEvent(new Event(WAITING_CHANGED_EVENT));
    onDecided();
  };

  const takeBack = async (proposal: AgentProposal) => {
    const { response } = await api.POST('/api/v1/me/agent-proposals/{id}/decline/undo', {
      params: { path: { id: proposal.id } },
      body: {} as never,
    });
    addToast(
      response.ok
        ? t('dashboard.waiting.takenBack', 'It is waiting for you again.')
        : t('dashboard.waiting.undoFailed', 'That could not be undone.'),
      response.ok ? 'info' : 'error',
      response.ok ? 3000 : 8000
    );
    window.dispatchEvent(new Event(WAITING_CHANGED_EVENT));
    onDecided();
  };

  return async (proposal: AgentProposal, verdict: 'approve' | 'decline'): Promise<boolean> => {
    const decideFailed = t('dashboard.waiting.decideFailed', 'That decision could not be saved. Try again.');
    try {
      const { data: okBody, error: errBody, response } = await api.POST(
        verdict === 'approve' ? '/api/v1/me/agent-proposals/{id}/approve' : '/api/v1/me/agent-proposals/{id}/decline',
        { params: { path: { id: proposal.id } }, body: {} as never }
      );
      const body = ((okBody ?? errBody ?? null) as unknown) as
        | { data?: (AgentProposal & { action?: AgentAction | null }) | null }
        | null;
      if (!response.ok) {
        addToast(refusal(errBody, decideFailed), 'error', 6000);
        return false;
      }
      // Approved and then refused is no success: say so, and why (WHIT-2341).
      if (verdict === 'approve' && body?.data && didNotRun(body.data)) {
        const why = notRunReason(body.data);
        const summary = plainSummary(proposal, { arabic: locale === 'ar' });
        addToast(
          why === null
            ? t('dashboard.waiting.notRun', 'Approved, but it did not run: {summary}', { summary })
            : t('dashboard.waiting.notRunWhy', 'Approved, but it did not run: {summary}. {why}', { summary, why }),
          'error',
          15000
        );
        window.dispatchEvent(new Event(WAITING_CHANGED_EVENT));
        onDecided();
        return true;
      }
      // Approving shows the Undo toast, as the Approvals page does.
      const ran = verdict === 'approve' ? (body?.data?.action ?? null) : null;
      addToast(
        (verdict === 'approve'
          ? t('dashboard.waiting.approved', 'Approved: {summary}')
          : t('dashboard.waiting.declined', 'Declined: {summary}')
        ).replace('{summary}', plainSummary(proposal, { arabic: locale === 'ar' })),
        verdict === 'approve' ? 'success' : 'info',
        10000,
        verdict === 'decline'
          ? { label: t('dashboard.waiting.undo', 'Undo'), onClick: () => void takeBack(proposal) }
          : ran !== null && ran.undoableUntil
            ? { label: t('dashboard.waiting.undo', 'Undo'), onClick: () => void undo(ran) }
            : undefined
      );
      window.dispatchEvent(new Event(WAITING_CHANGED_EVENT));
      onDecided();
      return true;
    } catch {
      addToast(decideFailed, 'error', 6000);
      return false;
    }
  };
}
