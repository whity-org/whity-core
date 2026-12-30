'use client';

import './globals.css';
import { useEffect, useState } from 'react';
import { SystemErrorState } from '@/components/system-error-state';
import { api } from '@/lib/api/client';
import { BrandingProvider, parseBrandingResponse } from '@/lib/branding-context';
import { reportBrowserError } from '@/lib/browser-errors';

/**
 * The root layout's branding is gone with it, so the skin or the theme is asked
 * for again (WHIT-1739). Without one, or without an answer, the page is Whity's own.
 */
function InSkin({ children }: { children: React.ReactNode }) {
  const [own, setOwn] = useState<ReturnType<typeof parseBrandingResponse>>(null);
  useEffect(() => {
    api
      .GET('/api/v1/branding', { cache: 'no-store' })
      .then(({ data }) => setOwn(parseBrandingResponse(data)))
      .catch(() => {});
  }, []);
  if (!own?.branding.skin && !own?.branding.theme) return children;
  return (
    <BrandingProvider initial={own.branding} initialThemeCss={own.themeCss}>
      {children}
    </BrandingProvider>
  );
}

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
        <InSkin>
          <SystemErrorState digest={error.digest} onRetry={reset} />
        </InSkin>
      </body>
    </html>
  );
}
