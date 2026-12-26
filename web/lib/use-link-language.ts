import { useContext, useEffect, useRef } from 'react';
import { LanguageContext } from '@whity/features/i18n';

/**
 * The page opens in the email's language (`lang` in its link) for somebody who
 * isn't signed in: this is often their first visit, so nothing else says it.
 * They can still switch, and a person's own setting is never touched.
 */
export function useLinkLanguage(wanted: string | null, signedIn: boolean | null) {
  const language = useContext(LanguageContext);
  const applied = useRef(false);
  useEffect(() => {
    if (applied.current || !language || language.isLoading || signedIn === null) return;
    applied.current = true;
    if (!signedIn && wanted !== null && wanted !== language.currentLanguage && language.availableLanguages.some((l) => l.code === wanted)) {
      void language.setLanguage(wanted).catch(() => undefined);
    }
  }, [language, signedIn, wanted]);
}
