'use client';

/**
 * A request whose change could not be shown (WHIT-1641): one sentence and Try
 * again, in the same words on Home, in the Inbox, on Approvals and in easy mode.
 * It can be declined; approving waits until it shows, and the server says so too.
 */

import { useState } from 'react';
import { Button } from '@whity/ui/button';
import { useTranslation } from '@whity/features/i18n';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { cn } from '@/lib/utils';
import type { AgentProposal } from './proposals';

export function usePreviewFailedWords(): { failed: string; stillFailed: string; tryAgain: string } {
  const t = useTranslation('common');
  return {
    failed: t('agents.preview.failed', 'Whity couldn’t show what this changes.'),
    stillFailed: t('agents.preview.stillFailed', 'Whity still couldn’t show it. Decline it, or try again later.'),
    tryAgain: t('dashboard.tryAgain', 'Try again'),
  };
}

export function PreviewFailedLine({ className }: { className?: string }) {
  return <p className={cn('m-0 text-sm text-warning-text', className)}>{usePreviewFailedWords().failed}</p>;
}

/** Asks for the preview once more. True when it shows now. */
export async function previewAgain(proposal: Pick<AgentProposal, 'id'>): Promise<boolean> {
  try {
    const { data, response } = await api.POST('/api/v1/me/agent-proposals/{id}/preview', { params: { path: { id: proposal.id } } });
    // No longer waiting: the list has to be read again, which says so.
    if (response.status === 409) return true;
    return response.ok && (data as { data?: AgentProposal } | undefined)?.data?.previewFailed !== true;
  } catch {
    return false;
  }
}

export function TryPreviewAgain({ proposal, onShown, size, className, disabled }: { proposal: AgentProposal; onShown: () => void; size?: 'sm'; className?: string; disabled?: boolean }) {
  const words = usePreviewFailedWords();
  const { addToast } = useToast();
  const [busy, setBusy] = useState(false);
  const again = async () => {
    setBusy(true);
    if (await previewAgain(proposal)) onShown();
    else addToast(words.stillFailed, 'error', 6000);
    setBusy(false);
  };
  return (
    <Button variant="outline" size={size} className={className} disabled={disabled} loading={busy} onClick={() => void again()}>
      {words.tryAgain}
    </Button>
  );
}
