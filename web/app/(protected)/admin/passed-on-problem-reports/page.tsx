import { Suspense } from 'react';
import { PassedOnList } from '@/components/problem-reports/passed-on';

/** What workspaces passed on to the people who run the installation (WHIT-2180). */
export default function PassedOnProblemReportsPage() {
  return (
    <Suspense>
      <PassedOnList />
    </Suspense>
  );
}
