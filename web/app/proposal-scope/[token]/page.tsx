'use client';

/**
 * A proposal's full scope (WHIT-1482, design section 44 §10.1): what the QR
 * on the printed proposal opens. Annex A to read, with no prices, no customer
 * and nothing to answer, so the paper can be passed around.
 */

import { use } from 'react';
import { PublicShell } from '@/components/auth/public-shell';
import { LinkOutcome, ProposalHeading, PublicScope, usePublicLink, usePublicText, useStartInLanguage } from '@/components/proposals/public-proposal';
import { UserText } from '@/components/ui/user-text';
import { api } from '@/lib/api/client';
import type { WorkspaceBrand } from '@/lib/branding-context';
import type { components } from '@whity/api-client';
import { Card, CardContent } from '@whity/ui/card';
import { useTranslation } from '@whity/features/i18n';

type Scope = Omit<components['schemas']['PublicProposalScope'], 'workspace'> & { workspace: { name: string; brand?: WorkspaceBrand | null } };

export default function PublicProposalScopePage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = use(params);
  const t = useTranslation('auth');
  const text = usePublicText();
  const { state, retry } = usePublicLink<Scope>(token, (tk) => api.GET('/api/v1/public/proposal-scopes/{token}', { params: { path: { token: tk } } }));
  const scope = state.kind === 'ready' ? state.data : null;
  useStartInLanguage(scope?.language ?? null);

  return (
    <PublicShell brand={scope?.workspace.brand ?? null} wide>
      {state.kind !== 'ready' ? (
        <LinkOutcome kind={state.kind} onRetry={retry} />
      ) : (
        <div className="space-y-6">
          <ProposalHeading business={state.data.workspace.name || t('quote.theBusiness', 'the business')} number={state.data.number} title={state.data.title}>
            <p className="text-muted-foreground">{t('proposal.scope.hint', 'Annex A: everything in the proposal, and what is not.')}</p>
          </ProposalHeading>
          {state.data.phases.map((phase) => (
            <Card key={phase.id}>
              <CardContent className="p-0" data-testid={`scope-${phase.id}`}>
                {text(phase.names) !== '' && (
                  <h2 className="border-b border-border px-5 py-4 text-lg font-semibold">
                    <UserText>{text(phase.names)}</UserText>
                  </h2>
                )}
                <ul className="divide-y divide-border">
                  {phase.options.map((option, i) => (
                    <li key={i} className="space-y-3 px-5 py-4">
                      <div>
                        <h3 className="font-medium">
                          <UserText>{text(option.names)}</UserText>
                        </h3>
                        <UserText className="block text-sm text-muted-foreground">{text(option.summary)}</UserText>
                      </div>
                      <PublicScope option={option} />
                    </li>
                  ))}
                </ul>
              </CardContent>
            </Card>
          ))}
        </div>
      )}
    </PublicShell>
  );
}
