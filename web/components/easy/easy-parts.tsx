'use client';

/**
 * Easy mode's parts (`@whity/ui/easy`, shared with plugins since SDK 1.252) in
 * this app: with its links, its Home and its words, and the choice between a
 * page's easy screen and the ordinary one.
 */
import { Suspense, useMemo, type ReactNode } from 'react';
import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import { EasyPartsProvider } from '@whity/ui/easy';
import { useTranslation } from '@whity/features/i18n';
import { useEasyMode } from '@/lib/easy-mode';
import { useHomePath } from '@/lib/branding-context';

export * from '@whity/ui/easy';

/** Around every page of the staff app, core's and plugins'. */
export function EasyPartsHost({ children }: { children: ReactNode }) {
  const t = useTranslation('common');
  const home = useHomePath();
  const value = useMemo(
    () => ({
      link: Link,
      home,
      words: {
        back: t('easy.goBack', 'Back'),
        home: t('easy.toHome', 'Go to Home'),
        undo: t('easy.undo', 'Undo'),
        tryAgain: t('easy.tryAgain', 'Try again'),
        loading: t('easy.loading', 'One moment…'),
        failed: t('easy.failed', 'This page did not open.'),
        failedHint: t('easy.failedHint', 'Check the internet connection, then try again.'),
      },
    }),
    [t, home],
  );
  return <EasyPartsProvider value={value}>{children}</EasyPartsProvider>;
}

/** In the address: the ordinary page, still in the easy frame. */
export const WHOLE_PAGE = 'whole=1';

/**
 * The easy screen in easy mode, the ordinary page otherwise. "See the whole …"
 * opens the same address with {@link WHOLE_PAGE}, which shows the ordinary page.
 * `unless` names what in the address only the ordinary page can show.
 */
export function EasyOr({ easy, unless, children }: { easy: ReactNode; unless?: string[]; children: ReactNode }) {
  if (!useEasyMode()) return <>{children}</>;
  return (
    <Suspense fallback={null}>
      <EasyUnlessWhole easy={easy} unless={unless}>
        {children}
      </EasyUnlessWhole>
    </Suspense>
  );
}

function EasyUnlessWhole({ easy, unless = [], children }: { easy: ReactNode; unless?: string[]; children: ReactNode }) {
  const params = useSearchParams();
  return <>{params.get('whole') === '1' || unless.some((name) => params.has(name)) ? children : easy}</>;
}
