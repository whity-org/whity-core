'use client';

/**
 * What waits for the person, as easy mode's Home and answer pages read it: the
 * same `GET /api/v1/me/waiting` as Home and the Inbox, in the same order: urgent
 * first, then newest, or oldest for who chose that (M.43, 53-easy-mode).
 */
import { useMemo } from 'react';
import { useFormattingLocale } from '@whity/features/i18n';
import { impactPlanOf, opensAlone, plainSummary, type AgentProposal } from '@/components/agents/proposals';
import { routingMeta, type InboxItem, type RoutingItemMeta } from '@/components/documents/routing-wire';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import type { AgentQuestion } from '@/components/inbox/question-view';
import { questionAsker } from './question-asker';
import { useInboxItemText } from '@/lib/inbox-item-text';
import { sentAt } from '@/lib/sent-at';
import { waitingHref } from '@/lib/waiting-href';
import { WHOLE_PAGE } from '@/components/easy/easy-parts';

export const EASY_ANSWER_PATH = '/admin/inbox';

export interface EasyWaiting {
  key: string;
  at: string;
  urgent: boolean;
  title: string;
  line: string | null;
  /** Who waits, when it is a person or an agent with a name. */
  who: string | null;
  /** Where it is answered: an easy page when there is one, else the ordinary page. */
  href: string;
  proposal: AgentProposal | null;
  /** Set when an assistant asks the person to choose (WHIT-2274). */
  question?: AgentQuestion;
  /** Set when the item is a yes or no on a document's route. */
  decision: (RoutingItemMeta & { document_id: number }) | null;
}

/** An agent's suggestion a person can answer in one step: ordinary, a single change, and undoable. */
export function answersInOneStep(proposal: AgentProposal): boolean {
  return !opensAlone(proposal) && !proposal.agentPaused && impactPlanOf(proposal) === null && (proposal.undoWindowSeconds ?? 0) > 0;
}

interface WaitingResponse {
  data: { key: string; at: string; item?: InboxItem & { urgent?: boolean }; proposal?: AgentProposal; question?: AgentQuestion }[];
  counts: { total: number };
  order?: 'newest' | 'oldest';
  unavailable: string[];
}

export function useEasyWaiting(limit: number) {
  const arabic = useFormattingLocale() === 'ar';
  const itemText = useInboxItemText();
  const read = useFetch<WaitingResponse>(async () => {
    const { data, response } = await api.GET('/api/v1/me/waiting', { params: { query: { order: 'chosen', limit } } });
    if (!response.ok) throw new Error('waiting');
    return data as unknown as WaitingResponse;
  }, [limit]);

  const oldestFirst = read.data?.order === 'oldest';
  const rows = useMemo<EasyWaiting[]>(
    () =>
      (read.data?.data ?? []).flatMap(({ key, at, item, proposal, question }): EasyWaiting[] => {
        const answer = `${EASY_ANSWER_PATH}?answer=${encodeURIComponent(key)}`;
        if (proposal) {
          return [
            {
              key,
              at,
              urgent: false,
              title: plainSummary(proposal, { arabic }),
              line: proposal.subject ?? null,
              who: (arabic && proposal.agent.nameAr) || proposal.agent.name,
              href: answersInOneStep(proposal) ? answer : `/admin/approvals?${WHOLE_PAGE}`,
              proposal,
              decision: null,
            },
          ];
        }
        if (question) {
          return [
            {
              key,
              at,
              urgent: question.urgent,
              title: question.question,
              line: question.reason,
              who: question.agent.name === null ? null : questionAsker(question, arabic, question.agent.name),
              href: `${EASY_ANSWER_PATH}?question=${question.id}`,
              proposal: null,
              question,
              decision: null,
            },
          ];
        }
        if (!item) return [];
        const meta = routingMeta(item);
        const decision =
          meta !== null && meta.decision && meta.open && meta.subject_type === 'document' && meta.document_id !== null
            ? { ...meta, document_id: meta.document_id }
            : null;
        const words = itemText(item);
        return [
          {
            key,
            at: (oldestFirst ? sentAt(item) : null) ?? at,
            urgent: item.urgent === true,
            title: words.title,
            line: words.subtitle,
            who: item.sender?.name ?? null,
            href: decision !== null ? answer : (waitingHref(item) ?? `${EASY_ANSWER_PATH}?${WHOLE_PAGE}`),
            proposal: null,
            decision,
          },
        ];
      }),
    [read.data, arabic, itemText, oldestFirst],
  );

  return {
    rows,
    oldestFirst,
    total: read.data?.counts.total ?? 0,
    loading: read.loading && read.data === null,
    /** Nothing could be read, which is not the same as nothing waiting. */
    failed: read.error !== null || (rows.length === 0 && (read.data?.unavailable.length ?? 0) > 0),
    refetch: read.refetch,
  };
}
