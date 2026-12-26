import { Suspense } from 'react';
import { WaitingApprovals } from '@/components/documents/waiting-approvals';

/** Everything that waits for an approval, for administrators (WHIT-2133). */
export default function WaitingApprovalsPage() {
  return (
    <Suspense>
      <WaitingApprovals />
    </Suspense>
  );
}
