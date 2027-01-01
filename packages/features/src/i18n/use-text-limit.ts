'use client'

import { useCallback } from 'react'
import { charactersOver, type TextLimitWords } from '@whity/ui/text-limit'
import { useTranslation } from './useTranslation'

/** What a field says while its text is too long to be kept, or null when it fits (WHIT-2315). */
export function useTextLimit(): (text: string, max: number) => TextLimitWords | null {
  const t = useTranslation('common')

  return useCallback(
    (text, max) => {
      const over = charactersOver(text, max)
      if (over === 0) return null
      return {
        why: t('textLimit.why', 'Too long, so this isn’t saved yet. The most is {max} characters.', { max }),
        over: t('textLimit.over', 'Characters to remove: {over}.', { over }),
      }
    },
    [t]
  )
}
