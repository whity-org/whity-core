'use client';

/**
 * The customer's PUBLIC proposal page (WHIT-1482, design section 44 §10.1,
 * §10.3): what the proposal email's button opens.
 *
 * No sign-in, and it wears the workspace's logo and colour (SU.1, SU.10). What
 * the customer reads and answers is {@link ProposalView}, the same as in their
 * own area.
 */

import { use } from 'react';
import { PublicShell } from '@/components/auth/public-shell';
import { ProposalView, type CustomerProposal } from '@/components/proposals/proposal-view';
import { LinkOutcome, usePublicLink, useStartInLanguage } from '@/components/proposals/public-proposal';
import { api } from '@/lib/api/client';
import type { WorkspaceBrand } from '@/lib/branding-context';
import { DateDisplayProvider } from '@whity/features/datetime';

type PublicProposal = CustomerProposal & { workspace: { name: string; brand?: WorkspaceBrand | null } };

export default function PublicProposalPage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = use(params);
  const { state, replace, retry } = usePublicLink<PublicProposal>(token, (tk) => api.GET('/api/v1/public/proposals/{token}', { params: { path: { token: tk } } }));
  const proposal = state.kind === 'ready' ? state.data : null;
  useStartInLanguage(proposal?.language ?? null);

  return (
    <PublicShell brand={proposal?.workspace.brand ?? null} wide>
      <DateDisplayProvider hidden={false}>
        {proposal === null ? (
          <LinkOutcome kind={state.kind === 'ready' ? 'loading' : state.kind} onRetry={retry} />
        ) : (
          <ProposalView
            proposal={proposal}
            business={proposal.workspace.name}
            pdfHref={`/api/v1/public/proposals/${token}/pdf`}
            accept={(phaseId, body) => api.POST('/api/v1/public/proposals/{token}/phases/{phaseId}/accept', { params: { path: { token, phaseId } }, body })}
            decline={(phaseId, body) => api.POST('/api/v1/public/proposals/{token}/phases/{phaseId}/decline', { params: { path: { token, phaseId } }, body })}
            onAnswered={(next) => replace({ ...next, workspace: proposal.workspace })}
          />
        )}
      </DateDisplayProvider>
    </PublicShell>
  );
}
