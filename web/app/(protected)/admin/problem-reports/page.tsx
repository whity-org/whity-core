import { Suspense } from 'react';
import { ReportsList } from '@/components/problem-reports/reports-list';

/** What people told this workspace is not working (WHIT-2180). */
export default function ProblemReportsPage() {
  return (
    <Suspense>
      <ReportsList />
    </Suspense>
  );
}
