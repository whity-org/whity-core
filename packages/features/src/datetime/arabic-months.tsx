'use client'

/**
 * Which Arabic month names this workspace reads (WHIT-1837).
 *
 * The rule, which country uses which names, is the server's alone
 * (`Whity\Sdk\I18n\ArabicMonths`). It sends the answer, `levant` (كانون الأول)
 * or `gregorian` (ديسمبر), and this file only turns it into the locale whose
 * names those are.
 *
 * A context of its own rather than a field of DateDisplayProvider: public pages
 * nest a second DateDisplayProvider to show dates a workspace hides on its own
 * screens, and that must not lose the names.
 *
 * With no provider, or an answer it doesn't know, it is `gregorian`, the
 * server's own answer for a workspace whose country isn't known.
 */

import { createContext, useContext, type ReactNode } from 'react'

import { useFormattingLocale } from '../i18n/useFormattingLocale'
import { dateLocaleFor, type ArabicMonths } from './format'

const ArabicMonthsContext = createContext<ArabicMonths>('gregorian')

/** Leave `months` out to keep the names already in use around it. */
export function ArabicMonthsProvider({ months, children }: { months?: ArabicMonths; children: ReactNode }) {
  const outer = useContext(ArabicMonthsContext)

  return <ArabicMonthsContext.Provider value={months ?? outer}>{children}</ArabicMonthsContext.Provider>
}

/**
 * The locale every date on the screen is written in: the reader's language,
 * the workspace's Arabic month names, Western digits, day first in English.
 * `useDateDisplay` uses it already; it is here for a control that formats a
 * day itself, such as the date picker.
 */
export function useDateLocale(): string {
  return dateLocaleFor(useFormattingLocale(), useContext(ArabicMonthsContext))
}
