'use client'

import { useContext, useEffect } from 'react'

import { LanguageContext } from './LanguageProvider'

/**
 * Open a public page in its own language, such as the workspace's on its
 * booking page (WHIT-2356), for a visitor who never chose one here. A language
 * chosen or remembered stays. Null or undefined until the page knows it.
 */
export function useSuggestedLanguage(code: string | null | undefined): void {
  const suggest = useContext(LanguageContext)?.suggestLanguage
  useEffect(() => {
    if (code) suggest?.(code)
  }, [code, suggest])
}
