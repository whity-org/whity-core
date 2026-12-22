'use client';

import './globals.css';
import { useEffect } from 'react';
import { SystemErrorState } from '@/components/system-error-state';
import { reportBrowserError } from '@/lib/browser-errors';

/** Replaces the root layout when it fails, so it brings its own html and body. */
export default function GlobalError({
  error,
  reset,
}: {
  error: Error & { digest?: string };
  reset: () => void;
}) {
  useEffect(() => reportBrowserError(error), [error]);

  return (
    <html lang="en">
      <body className="min-h-full">
        <SystemErrorState digest={error.digest} onRetry={reset} />
      </body>
    </html>
  );
}
