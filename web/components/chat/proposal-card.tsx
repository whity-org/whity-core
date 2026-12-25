'use client';

/**
 * What an agent asks for, inside a chat: its name, where it stands, and who
 * decided it. What it would change is shown in Approvals and not here, so that
 * is where it is decided (WHIT-1768).
 */

import { useRouter, useSearchParams } from 'next/navigation';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { plainSummary } from '@/components/agents/proposals';
import type { ChatProposal } from '@/lib/chat-wire';

export function ProposalCard({ proposal, place }: { proposal: ChatProposal; place: { chat: number; message: number; thread: number | null } }) {
  const t = useTranslation('chat');
  const router = useRouter();
  const params = useSearchParams();
  const { dateTime } = useDateDisplay();
  const arabic = useFormattingLocale()?.startsWith('ar') ?? false;

  const open = () => {
    const here = new URLSearchParams(params.toString());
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

  const word: Record<string, string> = {
    approved: t('proposal.approved', 'Approved'),
    declined: t('proposal.declined', 'Declined'),
    expired: t('proposal.expired', 'Expired'),
    undone: t('proposal.undone', 'Undone'),
  };
  const when = proposal.decided_by ? dateTime(proposal.decided_at) : null;

  return (
    <div className="mt-2 grid max-w-[32.5rem] gap-1.5 rounded-card border-[1.5px] border-dashed border-input bg-background px-3.5 py-3">
      <b className="text-sm font-semibold">
        <bdi>{plainSummary(proposal, { arabic })}</bdi>
      </b>
      <footer className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
        {proposal.status === 'waiting' ? (
          <Badge variant="warning">{t('msg.waiting', 'Waiting for {name}', { name: proposal.waiting_for.name.split(' ')[0] })}</Badge>
        ) : (
          <Badge variant={proposal.status === 'approved' ? 'success' : 'outline'}>{word[proposal.status] ?? proposal.status}</Badge>
        )}
        {proposal.decided_by && (
          <span>
            {when
              ? t('proposal.decidedBy', 'by {name}, {when}', { name: proposal.decided_by.name, when })
              : t('proposal.decidedByName', 'by {name}', { name: proposal.decided_by.name })}
          </span>
        )}
        {proposal.can_decide && proposal.status === 'waiting' && (
          // The button's own margin is physical, so it is pushed to the end from outside.
          <span className="ms-auto">
            <Button size="sm" className="max-sm:min-h-11" onClick={open}>
              {t('proposal.look', 'Look and decide')}
            </Button>
          </span>
        )}
      </footer>
    </div>
  );
}
