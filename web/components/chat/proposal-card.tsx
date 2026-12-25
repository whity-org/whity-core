'use client';

/**
 * What an agent asks to do, put in a chat: a dashed card, because it has not
 * happened yet. Everyone in the chat sees which kind of request it is and what
 * became of it. What it does comes from the person's own list of requests, so
 * only the one who decides it sees that here, and Approve is offered by the same
 * rule as on a row of the Inbox: when the card shows all of it (WHIT-2039).
 */

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { useFormattingLocale, useTranslation, type TranslateFn } from '@whity/features/i18n';
import { RowChanges, changesInRow } from '@/components/agents/decide-in-row';
import { plainSummary, type AgentProposal } from '@/components/agents/proposals';
import { SubjectParts } from '@/components/agents/proposal-subject';
import { useDecideProposal } from '@/components/agents/use-decide-proposal';
import { useFetch } from '@/hooks/useFetch';
import { apiFetch } from '@/lib/api/client';
import type { ChatProposal } from '@/lib/chat-wire';

export function ProposalCard({ proposal, onDecided }: { proposal: ChatProposal; onDecided: () => void }) {
  const t = useTranslation('chat');
  const tc = useTranslation('common');
  const arabic = useFormattingLocale() === 'ar';
  const router = useRouter();
  const decide = useDecideProposal(onDecided);
  const [busy, setBusy] = useState(false);
  const mine = proposal.can_decide && proposal.status === 'waiting';

  const read = useFetch<AgentProposal | null>(async () => {
    if (!mine) return null;
    const response = await apiFetch('/api/v1/me/agent-proposals?status=waiting');
    if (!response.ok) throw new Error('proposals');
    return ((await response.json()) as { data: AgentProposal[] }).data.find((one) => one.id === proposal.id) ?? null;
  }, [mine, proposal.id]);
  const asked = mine ? read.data : null;
  const changes = asked === null ? null : changesInRow(asked);

  const approve = async (request: AgentProposal) => {
    setBusy(true);
    await decide(request, 'approve');
    setBusy(false);
  };

  return (
    <div className="mt-2 grid max-w-[32.5rem] gap-1.5 rounded-card border-[1.5px] border-dashed border-input bg-background px-3.5 py-3">
      <b className="text-sm font-semibold">{asked === null ? proposal.summary : plainSummary(asked, { arabic })}</b>
      {asked?.subject && (
        <p className="text-sm break-words">
          <SubjectParts subject={asked.subject} />
        </p>
      )}
      {changes !== null && <RowChanges changes={changes} />}
      {mine && !read.loading && changes === null && <p className="text-sm text-muted-foreground">{t('msg.openToSee', 'Open it to see everything it does.')}</p>}
      <footer className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
        {proposal.status === 'waiting' ? (
          <Badge variant="warning">{t('msg.waiting', 'Waiting for {name}', { name: proposal.waiting_for.name.split(' ')[0] })}</Badge>
        ) : (
          <Badge variant={proposal.status === 'approved' ? 'success' : 'outline'}>{proposalStatus(proposal.status, t)}</Badge>
        )}
        <span className="ms-auto flex gap-1.5">
          <Button variant="outline" size="sm" onClick={() => router.push(mine ? `/admin/approvals?proposal=${proposal.id}` : '/admin/approvals')}>
            {t('msg.view', 'View')}
          </Button>
          {asked !== null && changes !== null && (
            <Button size="sm" icon="check" loading={busy} onClick={() => void approve(asked)}>
              {tc('dashboard.waiting.approve', 'Approve')}
            </Button>
          )}
        </span>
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
