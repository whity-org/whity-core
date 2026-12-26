'use client';

import { useContext, useEffect, useState } from 'react';
import { LanguageContext } from '@whity/features/i18n';

/**
 * Whether a group of texts has arrived in the reader's language, so a page can
 * wait instead of flashing English. A slow server holds nobody up for more than
 * three seconds.
 */
export function useTextsReady(domain: string): boolean {
  const languages = useContext(LanguageContext);
  const [waited, setWaited] = useState(false);
  useEffect(() => {
    const timer = setTimeout(() => setWaited(true), 3000);
    return () => clearTimeout(timer);
  }, []);
  return (
    waited ||
    !languages ||
    (!languages.isLoading && (languages.currentLanguage === 'en' || languages.translations?.[domain] !== undefined))
  );
}
