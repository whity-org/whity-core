'use client';

/**
 * One proposal in the customer area (WHIT-1487, design section 44 §10.3): the
 * same as on the page its link opens, with the customer's name filled in.
 */

import Link from 'next/link';
import { use, useState } from 'react';
import { api } from '@/lib/api/client';
import { areaHref, useCustomerArea } from '@/lib/customer-area';
import { useTranslation } from '@whity/features/i18n';
import { LoadState, useAreaLoad } from '@/components/customer-area/area-parts';
import { ProposalView, type CustomerProposal } from '@/components/proposals/proposal-view';

export default function CustomerAreaProposal({ params }: { params: Promise<{ id: string }> }) {
  const { id: raw } = use(params);
  const id = Number(raw);
  const t = useTranslation('customer');
  const { handle, phase, reload } = useCustomerArea();
  const [state, retry] = useAreaLoad<CustomerProposal>(() => api.GET('/api/v1/customer-area/{handle}/bills/proposals/{id}', { params: { path: { handle, id } } }), [handle, id]);
  // An answer sends back the proposal as it now stands.
  const [answered, setAnswered] = useState<CustomerProposal | null>(null);
  const proposal = answered ?? (state.kind === 'ready' ? state.data : null);
  const area = phase.kind === 'ready' ? phase.area : null;

  return (
    <div className="mx-auto max-w-3xl space-y-5">
      <Link href={areaHref(handle, 'bills')} className="text-sm text-muted-foreground hover:underline">
        {t('doc.back', 'All bills')}
      </Link>
      {proposal === null ? (
        <LoadState state={state} onRetry={retry} />
      ) : (
        <ProposalView
          proposal={proposal}
          business={area?.workspace.name ?? ''}
          pdfHref={`/api/v1/customer-area/${encodeURIComponent(handle)}/bills/proposals/${id}/pdf`}
          customerName={area?.me?.name ?? ''}
          accept={(phaseId, body) => api.POST('/api/v1/customer-area/{handle}/bills/proposals/{id}/phases/{phaseId}/accept', { params: { path: { handle, id, phaseId } }, body })}
          decline={(phaseId, body) => api.POST('/api/v1/customer-area/{handle}/bills/proposals/{id}/phases/{phaseId}/decline', { params: { path: { handle, id, phaseId } }, body })}
          onAnswered={(next) => {
            setAnswered(next);
            // The count on the Bills tab.
            reload();
          }}
        />
      )}
    </div>
  );
}
