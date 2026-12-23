'use client';

import { useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { LanguageContext } from '@whity/features/i18n';
import { apiFetch } from '@/lib/api/client';

/** Shows what is inside it as somebody with this language reads it, the buttons' words included. */
export function PreviewLanguage({ language, children }: { language: 'en' | 'ar'; children: ReactNode }) {
  const now = useContext(LanguageContext);
  const [words, setWords] = useState<{ language: string; common: Record<string, string> } | null>(null);
  useEffect(() => {
    if (language === now?.currentLanguage || words?.language === language) return;
    let gone = false;
    void (async () => {
      try {
        const response = await apiFetch(`/api/v1/translations/${language}/common`);
        const body = (response.ok ? await response.json() : {}) as { translations?: Record<string, string> };
        if (!gone) setWords({ language, common: body.translations ?? {} });
      } catch {
        // The preview keeps the English words.
      }
    })();
    return () => {
      gone = true;
    };
  }, [language, now?.currentLanguage, words?.language]);

  const value = useMemo(() => {
    if (!now || now.currentLanguage === language) return now;
    const common = words?.language === language ? words.common : {};
    return {
      ...now,
      currentLanguage: language,
      getTranslation: (domain: string, key: string, fallback?: string) => (domain === 'common' && common[key]) || fallback || key,
    };
  }, [now, language, words]);

  return <LanguageContext.Provider value={value}>{children}</LanguageContext.Provider>;
}
