'use client';

import { useEffect } from 'react';
import { ReportBeside } from '@/components/problem-reports/report-problem';
import { SystemErrorState } from '@/components/system-error-state';
import { reportBrowserError } from '@/lib/browser-errors';

export default function ErrorPage({
  error,
  reset,
}: {
  error: Error & { digest?: string };
  reset: () => void;
}) {
  useEffect(() => reportBrowserError(error), [error]);

  return <SystemErrorState digest={error.digest} onRetry={reset} report={<ReportBeside />} />;
}
