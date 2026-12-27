"use client"

import { useCallback } from "react"

import { useLanguageCode, useTranslation } from "../i18n"

/**
 * How long an answer usually takes, in words (WHIT-1970); null when the office has not
 * said. "Usually" and never a date: it is not a promise. Arabic has its own words for
 * 1, 2, 3 to 10, and more.
 */
export function useUsualAnswer(): (days: number | null | undefined) => string | null {
  const t = useTranslation("forms")
  const language = useLanguageCode() || "en"
  return useCallback(
    (days) => {
      if (days == null) return null
      switch (new Intl.PluralRules(language).select(days)) {
        case "one":
          return t("usual.one", "An answer usually takes 1 working day.")
        case "two":
          return t("usual.two", "An answer usually takes 2 working days.")
        case "few":
          return t("usual.few", "An answer usually takes {count} working days.", { count: days })
        default:
          return t("usual.many", "An answer usually takes {count} working days.", { count: days })
      }
    },
    [language, t]
  )
}
