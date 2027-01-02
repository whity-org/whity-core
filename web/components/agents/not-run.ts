'use client';

import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { usePeopleRefusal } from '@/components/use-people-refusal';
import { useInviteRefusal } from '@/components/invitations/invite-refusals';
import { codedAnswer, refusedText } from '@/lib/refused-text';
import type { AgentProposal } from './proposals';

/** The most of a server's own sentence a row or a toast shows. */
const LONGEST = 300;

/** Whether it was approved and then could not be done. A list says so for each of its items instead. */
export function didNotRun(proposal: Pick<AgentProposal, 'status' | 'result' | 'items'>): boolean {
  return proposal.status === 'approved' && !proposal.items && (proposal.result as { isError?: boolean } | null)?.isError === true;
}

/** What the operation answered when it refused: its body, or its bare sentence as one. */
function refusalIn(result: unknown): { error?: unknown; details?: { code?: unknown } | null } | null {
  const text = (result as { content?: { text?: unknown }[] } | null)?.content?.[0]?.text;
  if (typeof text !== 'string' || text.trim() === '') return null;
  try {
    const body: unknown = JSON.parse(text);
    return typeof body === 'object' && body !== null && !Array.isArray(body) ? body : null;
  } catch {
    return { error: text };
  }
}

/**
 * Why something a person approved was not done, in their language (WHIT-2341).
 * Null when it was done, or when the operation gave no reason.
 */
export function useNotRunReason(): (proposal: Pick<AgentProposal, 'status' | 'result' | 'items' | 'tool'>) => string | null {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const people = usePeopleRefusal();
  const invite = useInviteRefusal();

  return (proposal) => {
    const answer = didNotRun(proposal) ? refusalIn(proposal.result) : null;
    if (answer === null) return null;
    // Nothing on this row makes them staff, so the words say where that is done.
    if (answer.details?.code === 'already_customer') {
      return t('approvals.notRun.customer', 'This person is already here as a customer. Choose Make staff for them in Users instead.');
    }
    if (proposal.tool === 'post_api_invitations' && codedAnswer(answer) !== undefined) return invite(answer).text;
    const words = proposal.tool.startsWith('post_api_users') ? people(answer, '') : refusedText(answer, language, {}, '');
    return words === '' ? null : words.length > LONGEST ? `${words.slice(0, LONGEST)}…` : words;
  };
}
