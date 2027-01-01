'use client';

/** Keeps the last steps a problem report can tell (WHIT-2180). Shows nothing. */

import { useContext, useEffect } from 'react';
import { usePathname } from 'next/navigation';
import { LanguageContext } from '@whity/features/i18n';
import { useAuth } from '@/lib/auth-context';
import { setOwnWords } from '@/lib/problem-reports/own-words';
import { noteOpened, notePresses, stepsBelongTo } from '@/lib/problem-reports/steps';

export function ProblemSteps() {
  const pathname = usePathname();
  const { user, isLoading } = useAuth();
  const language = useContext(LanguageContext);
  const texts = language?.translations;
  const product = language?.productName ?? 'Whity';
  const identity = isLoading ? null : user === null ? 'nobody' : `${user.id}@${user.tenant_id}`;

  useEffect(() => {
    if (texts !== undefined) setOwnWords(texts, product);
  }, [texts, product]);
  // Before the page below is noted, so that its first step is the new person's.
  useEffect(() => {
    if (identity !== null) stepsBelongTo(identity);
  }, [identity]);
  useEffect(() => {
    if (pathname !== null) void noteOpened(pathname);
  }, [pathname]);
  useEffect(() => notePresses(), []);

  return null;
}
