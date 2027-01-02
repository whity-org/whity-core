'use client';

/**
 * What an agent asks to do, put in a chat: a dashed card, because it has not
 * happened yet. Everyone in the chat sees which kind of request it is and what
 * became of it. What it changes comes from the person's own list of requests,
 * so only the one who decides it sees that here. It is decided in Approvals,
 * where all of it is shown; View opens that very request (WHIT-2039).
 */

import { useRouter, useSearchParams } from 'next/navigation';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { useFormattingLocale, useTranslation, type TranslateFn } from '@whity/features/i18n';
import { useDateWords, type DateWords } from '@/components/agents/date-words';
import { proposalChanges, type ReadableChange } from '@/components/agents/proposal-changes';
import { plainSummary, type AgentProposal } from '@/components/agents/proposals';
import { SubjectParts } from '@/components/agents/proposal-subject';
import { useFetch } from '@/hooks/useFetch';
import { apiFetch } from '@/lib/api/client';
import type { ChatProposal } from '@/lib/chat-wire';

/** More than this is read in Approvals: a chat is not the place for a long list. */
const SHOWN = 6;

/** What it changes, as Approvals and easy mode word it; none for a list, a plan or a preview that failed. */
function changesOf(asked: AgentProposal, language: string | undefined, dates: DateWords): ReadableChange[] {
  if (asked.previewFailed || asked.items) return [];
  // The record is named by its subject, not by its number.
  const { id, ...args } = (asked.arguments ?? {}) as Record<string, unknown>;
  return proposalChanges({ ...asked, arguments: id !== undefined && !asked.subject ? { id, ...args } : args }, language, dates);
}

export function ProposalCard({ proposal, place }: { proposal: ChatProposal; place: { chat: number; message: number; thread: number | null } }) {
  const t = useTranslation('chat');
  const language = useFormattingLocale();
  const dates = useDateWords();
  const router = useRouter();
  const params = useSearchParams();
  const mine = proposal.can_decide && proposal.status === 'waiting';

  const read = useFetch<AgentProposal | null>(async () => {
    if (!mine) return null;
    const response = await apiFetch('/api/v1/me/agent-proposals?status=waiting');
    if (!response.ok) throw new Error('proposals');
    return ((await response.json()) as { data: AgentProposal[] }).data.find((one) => one.id === proposal.id) ?? null;
  }, [mine, proposal.id]);
  const asked = mine ? read.data : null;
  const changes = asked === null ? [] : changesOf(asked, language, dates);

  const open = () => {
    const here = new URLSearchParams(params?.toString() ?? '');
    // `answer` is the same request in easy mode.
    const to = new URLSearchParams({ proposal: String(proposal.id), answer: `proposal:${proposal.id}`, chat: String(place.chat), m: String(place.message) });
    here.set('m', String(place.message));
    here.delete('t');
    if (place.thread !== null) {
      here.set('t', String(place.thread));
      to.set('t', String(place.thread));
    }
    // The browser's Back then returns to this message, not to the end of the chat.
    window.history.replaceState(window.history.state, '', `/chat?${here.toString()}`);
    router.push(`/admin/approvals?${to.toString()}`);
  };

  return (
    <div className="mt-2 grid max-w-[32.5rem] grid-cols-[minmax(0,1fr)] gap-1.5 wrap-anywhere rounded-card border-[1.5px] border-dashed border-input bg-background px-3.5 py-3">
      <b className="text-sm font-semibold">
        <bdi>{asked === null ? proposal.summary : plainSummary(asked, { arabic: language?.startsWith('ar') ?? false })}</bdi>
      </b>
      {asked?.subject && (
        <p className="text-sm">
          <SubjectParts subject={asked.subject} />
        </p>
      )}
      {changes.slice(0, SHOWN).map((change, index) => (
        <p key={index} className="text-sm text-muted-foreground">
          {change.label}:{' '}
          {change.before !== undefined && (
            <>
              <bdi className="line-through">{change.before}</bdi>{' '}
            </>
          )}
          <bdi className="text-foreground">{change.after}</bdi>
        </p>
      ))}
      {mine && !read.loading && (changes.length === 0 || changes.length > SHOWN) && (
        <p className="text-sm text-muted-foreground">{t('msg.openToSee', 'Open it to see everything it does.')}</p>
      )}
      <footer className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
        {proposal.status === 'waiting' ? (
          <Badge variant="warning">{t('msg.waiting', 'Waiting for {name}', { name: proposal.waiting_for.name.split(' ')[0] })}</Badge>
        ) : (
          <Badge variant={proposal.not_run ? 'destructive' : proposal.status === 'approved' ? 'success' : 'outline'}>
            {proposal.not_run ? t('proposal.notRun', 'Approved, but it did not run') : proposalStatus(proposal.status, t)}
          </Badge>
        )}
        {/* Approvals has it only for the person it waits for. */}
        {mine && (
          <span className="ms-auto">
            <Button variant="outline" size="sm" className="max-sm:min-h-11" onClick={open}>
              {t('msg.view', 'View')}
            </Button>
          </span>
        )}
      </footer>
    </div>
  );
}

function proposalStatus(status: string, t: TranslateFn): string {
  switch (status) {
    case 'approved':
      return t('proposal.approved', 'Approved');
    case 'declined':
      return t('proposal.declined', 'Declined');
    case 'expired':
      return t('proposal.expired', 'Expired');
    case 'undone':
      return t('proposal.undone', 'Undone');
    default:
      return status;
  }
}
