'use client';

import { useEffect } from 'react';
import { useParams, usePathname } from 'next/navigation';
import { rememberPage, reportBrowserError } from '@/lib/browser-errors';

/** Tells the operator's error list about errors nothing on the page caught (WHIT-1765). */
export function BrowserErrors() {
  const pathname = usePathname();
  const params = useParams();

  useEffect(() => rememberPage(pathname ?? '/', params ?? {}), [pathname, params]);

  useEffect(() => {
    const onError = (event: ErrorEvent) => reportBrowserError(event.error);
    const onRejection = (event: PromiseRejectionEvent) => reportBrowserError(event.reason);
    window.addEventListener('error', onError);
    window.addEventListener('unhandledrejection', onRejection);
    return () => {
      window.removeEventListener('error', onError);
      window.removeEventListener('unhandledrejection', onRejection);
    };
  }, []);

  return null;
}
