'use client'

/**
 * LanguageProvider context component.
 *
 * Wraps the application and manages:
 * - Current language selection
 * - Available languages, each carrying its own writing DIRECTION
 * - Translation caching, fetched per domain on demand
 * - Language persistence (profile via API, localStorage for signed-out visitors)
 *
 * DIRECTION IS DERIVED, NOT CHOSEN. `direction` is read off the resolved
 * language record (`languages.direction`), so switching to Arabic flips the
 * interface to right-to-left and switching back flips it to left-to-right. A
 * third right-to-left language needs a row, not a release — nothing here tests
 * a language code. See lib/direction-context.tsx in the app for the consumer
 * that puts it on <html dir>.
 *
 * DOMAINS ARE LAZY. There is no list of domains in this file. A screen calling
 * `useTranslation('auth')` registers 'auth' through `ensureDomain`, and the
 * provider fetches that bundle once per language. Extraction can therefore fan
 * out screen by screen without anyone editing this provider.
 *
 * i18n CAN BE SWITCHED OFF ENTIRELY (`i18n.enabled`, served on the public
 * languages payload). With the flag off this provider resolves `defaultLanguage`
 * for everyone — the stored profile preference and the locally remembered code
 * are both left ALONE but not consulted — pins `direction` to 'ltr', and reports
 * `i18nEnabled: false` so the switcher disappears. Translations keep loading and
 * `t()` keeps returning real text; what goes away is the CHOICE, not the
 * machinery. Because nothing is cleared, switching the flag back on restores
 * every user's language exactly.
 *
 * Usage:
 *   <LanguageProvider>
 *     <App />
 *   </LanguageProvider>
 *
 * Then in components:
 *   const { currentLanguage, setLanguage } = useCurrentLanguage()
 *   const t = useTranslation('common')
 */

import { DEFAULT_PRODUCT_NAME } from './productName'
import { createContext, useCallback, useEffect, useMemo, useRef, useState, ReactNode } from 'react'

import type { Language, LanguageContextValue, CachedTranslations, Direction } from './types'
import {
  fetchLanguageCatalogue,
  fetchLanguageSettings,
  updateLanguagePreference,
  fetchTranslations,
} from './api'
import {
  getCachedTranslations,
  setCachedTranslations,
  cachedWithin,
  sameTexts,
  FRESH_MS,
  clearLanguageCache,
  getRememberedLanguage,
  setRememberedLanguage,
} from './localStorage'

export const LanguageContext = createContext<LanguageContextValue | undefined>(undefined)

export interface LanguageProviderProps {
  children: ReactNode
  defaultLanguage?: string
  /**
   * An opaque handle for WHO is signed in (a profile id, or null when nobody
   * is). Changing it re-resolves the language from the new identity's profile.
   *
   * Without this the provider would resolve once on mount and never again:
   * signing in is a CLIENT-SIDE navigation, so a user whose profile says
   * Arabic would keep the anonymous English interface until they happened to
   * reload — which makes "the preference follows you across devices" true only
   * on the second page load. The provider deliberately takes a handle rather
   * than reading an auth context, so non-Next consumers (Tauri, Flutter shells)
   * can supply their own notion of identity.
   */
  identityKey?: string | number | null
  /**
   * The installation's product name (register PI.1): every string's
   * `{product}` placeholder reads it, so copy that means "the app" says the
   * product's own name. Defaults to Whity.
   */
  productName?: string
  /** The same name by language, for a product that writes it in more than one script. */
  productNames?: Readonly<Record<string, string | undefined>>
  /**
   * The brand's own words, by `domain:key` and language (a skin's vocabulary,
   * WHIT-1722). They win over the catalogue, in the languages they cover.
   */
  words?: Readonly<Record<string, { en: string; ar?: string }>>
  /**
   * On a first visit, with no language chosen or remembered, start in the first
   * of the browser's languages this installation offers (WHIT-1779). Off by
   * default: only pages for the public ask for it.
   */
  startInBrowserLanguage?: boolean
}

/** The first of the browser's languages on offer: "ar-JO" finds "ar". */
function browserLanguage(languages: readonly Language[]): string | null {
  if (typeof navigator === 'undefined') return null
  for (const wanted of navigator.languages ?? [navigator.language]) {
    const code = String(wanted ?? '').toLowerCase()
    const found = languages.find((l) => l.code.toLowerCase() === code) ?? languages.find((l) => l.code.toLowerCase() === code.split('-')[0])
    if (found) return found.code
  }
  return null
}

const NO_WORDS = {}

/** The direction assumed before any language has resolved. */
const FALLBACK_DIRECTION: Direction = 'ltr'

export function LanguageProvider({
  children,
  defaultLanguage = 'en',
  identityKey = null,
  productName: givenName = DEFAULT_PRODUCT_NAME,
  productNames,
  words = NO_WORDS,
  startInBrowserLanguage = false,
}: LanguageProviderProps) {
  const [currentLanguage, setCurrentLanguage] = useState<string | null>(null)
  const [availableLanguages, setAvailableLanguages] = useState<Language[]>([])
  const [translations, setTranslations] = useState<CachedTranslations>({})
  const [isLoading, setIsLoading] = useState(true)
  const [error, setError] = useState<Error | null>(null)
  // Starts NULL — not false: "not known yet" and "switched off" want opposite
  // treatment (see LanguageContextValue.i18nEnabled). No language affordance is
  // drawn until the instance says it offers one, and no "i18n is off" notice is
  // shown until it says it is.
  const [i18nEnabled, setI18nEnabled] = useState<boolean | null>(null)
  // Domains some mounted component has asked for. Sorted+joined into the
  // effect's dependency so re-running is driven by the SET's contents, not by
  // the identity of a new array on every render.
  const [requestedDomains, setRequestedDomains] = useState<string[]>([])

  // The language bundles are being loaded FOR. Written wherever the language is
  // chosen, before the state update, so a bundle that arrives after a switch
  // can tell it belongs to a language no longer shown.
  const languageRef = useRef<string | null>(null)
  const chooseLanguage = useCallback((code: string) => {
    languageRef.current = code
    setCurrentLanguage(code)
  }, [])

  // Nobody chose this language here: a page may still name its own (WHIT-2356).
  const guessedRef = useRef(false)
  const suggestedRef = useRef<string | null>(null)

  // Read once the catalogue has arrived; moving between pages must not resolve again.
  const firstVisitRef = useRef(startInBrowserLanguage)
  useEffect(() => {
    firstVisitRef.current = startInBrowserLanguage
  }, [startInBrowserLanguage])

  // Resolve the language on mount, and again whenever the signed-in identity
  // changes (sign-in, sign-out, account switch) — see `identityKey`.
  useEffect(() => {
    const initialize = async () => {
      try {
        setIsLoading(true)
        setError(null)

        // The catalogue AND the instance's i18n flag arrive together, on the
        // one call that needs no session.
        const { languages, i18nEnabled: enabled } = await fetchLanguageCatalogue()
        setAvailableLanguages(languages)
        setI18nEnabled(enabled)

        // i18n OFF: everyone gets the default language, whatever their profile
        // or their browser remembers. Neither is read — and, just as
        // importantly, neither is CLEARED: disabling a feature flag must never
        // be a data migration, so turning it back on restores each user's
        // language exactly as they left it. The preference fetch is skipped
        // outright rather than fetched-then-ignored.
        if (!enabled) {
          chooseLanguage(defaultLanguage)
          setIsLoading(false)
          return
        }

        // Resolution order: the signed-in user's PROFILE preference, then the
        // code remembered locally for a signed-out visitor (so the public
        // screens are not stuck in English), then the browser's own where the
        // page asks for it, then the app default.
        const settings = await fetchLanguageSettings()
        const chosen = settings?.language_code || (guessedRef.current ? null : getRememberedLanguage())
        guessedRef.current = !chosen
        const suggested = languages.find((l) => l.code === suggestedRef.current)?.code
        let languageCode = chosen || suggested || (firstVisitRef.current ? browserLanguage(languages) : null) || defaultLanguage

        // Validate that the language is in the available list — a code that has
        // since been disabled or deleted must not resurrect itself from storage.
        if (languageCode && !languages.find((l) => l.code === languageCode)) {
          languageCode = defaultLanguage
        }

        chooseLanguage(languageCode)
        setIsLoading(false)
      } catch (err) {
        // Degraded, not broken: the app renders in defaultLanguage with keys
        // as fallbacks. warn, not error — see fetchTranslations for why.
        console.warn('Language provider fell back to the default language:', err)
        setError(err instanceof Error ? err : new Error('Failed to initialize languages'))
        chooseLanguage(defaultLanguage)
        setIsLoading(false)
      }
    }

    initialize()
  }, [defaultLanguage, identityKey, chooseLanguage])

  // Remember the resolved language for the next signed-out visit, and reflect
  // it onto <html lang> for screen readers, hyphenation and font selection.
  // (Direction is applied by DirectionProvider, which reads `direction` below.)
  useEffect(() => {
    if (!currentLanguage) {
      return
    }
    // With i18n off, the resolved language is the app default rather than
    // anyone's choice — writing it to storage would OVERWRITE the code this
    // browser remembered while the feature was on, quietly destroying the very
    // preference the flag promises to preserve. <html lang> is still set: the
    // document really is in that language.
    if (i18nEnabled === true) {
      setRememberedLanguage(currentLanguage)
    }
    if (typeof document !== 'undefined') {
      document.documentElement.lang = currentLanguage
    }
  }, [currentLanguage, i18nEnabled])

  // Register a domain a component needs. Idempotent: calling it for an
  // already-known domain returns the same state array, so React bails out.
  const ensureDomain = useCallback((domain: string) => {
    if (!domain) {
      return
    }
    setRequestedDomains((prev) => (prev.includes(domain) ? prev : [...prev, domain]))
  }, [])

  // Which (language, domain) pairs are already in `translations`, and which are
  // on their way, so a re-render or a newly-registered domain neither refetches
  // the others nor waits on them.
  const loadedRef = useRef<Set<string>>(new Set())
  const inFlightRef = useRef<Set<string>>(new Set())
  const domainKey = [...requestedDomains].sort().join(',')

  // Fetch the bundles for every requested domain in the current language.
  //
  // EACH BUNDLE IS APPLIED ON ITS OWN, AS IT ARRIVES (WHIT-1205). This effect
  // used to fetch the domains one after another, apply them together at the
  // end, and drop the whole batch when it re-ran — which it does whenever a
  // component registers a domain. The pairs were already marked loaded, so the
  // next run skipped them, and the dropped bundles never reached the screen. A
  // domain registering mid-load is ordinary: the dashboard's app widgets mount
  // their blocks (domain 'plugin') only after each widget's route answers, so
  // an Arabic dashboard kept 'common' and 'admin' — the sidebar, the buttons,
  // "From your apps" — in English while the plugin text turned Arabic.
  useEffect(() => {
    if (!currentLanguage || requestedDomains.length === 0) {
      return
    }

    const language = currentLanguage

    for (const domain of requestedDomains) {
      const pair = `${language}:${domain}`
      if (loadedRef.current.has(pair) || inFlightRef.current.has(pair)) {
        continue
      }
      inFlightRef.current.add(pair)

      // localStorage first (24h TTL), network second.
      const cached = getCachedTranslations(language, domain)
      // The copy kept here may be from before an update, whose new sentences
      // would then show in English until the day was over (WHIT-1870). Show it
      // at once, and ask for a newer one behind it.
      if (cached && !cachedWithin(language, domain, FRESH_MS)) {
        void fetchTranslations(language, domain).then((fetched) => {
          if (Object.keys(fetched).length === 0) {
            return
          }
          setCachedTranslations(language, domain, fetched)
          if (languageRef.current === language && !sameTexts(cached, fetched)) {
            setTranslations((prev) => ({ ...prev, [domain]: fetched }))
          }
        })
      }
      const bundle = cached
        ? Promise.resolve(cached)
        : fetchTranslations(language, domain).then((fetched) => {
            if (Object.keys(fetched).length > 0) {
              setCachedTranslations(language, domain, fetched)
            }
            return fetched
          })

      bundle
        .then((loaded) => {
          inFlightRef.current.delete(pair)
          // The person switched language while this was on its way: not loaded,
          // so coming back to `language` loads it again.
          if (languageRef.current !== language) {
            return
          }
          loadedRef.current.add(pair)
          if (Object.keys(loaded).length > 0) {
            setTranslations((prev) => ({ ...prev, [domain]: loaded }))
          }
        })
        .catch((err: unknown) => {
          inFlightRef.current.delete(pair)
          console.warn('Translations unavailable; falling back to keys:', err)
          setError(err instanceof Error ? err : new Error('Failed to load translations'))
        })
    }
    // `domainKey` stands in for requestedDomains' CONTENTS (see above).
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [currentLanguage, domainKey])

  // Handle language change: update both locally and on the server.
  const setLanguage = useCallback(
    async (code: string): Promise<'signed-out' | void> => {
      try {
        setError(null)

        // i18n off: there is no language to change to. Refused HERE as well as
        // by the server (PATCH /api/v1/settings/language answers 503) so a
        // stray caller gets an immediate, honest error instead of a request
        // that looks like it worked. Nothing stored is touched.
        //
        // Explicitly `=== false`, not falsy: a call made before the catalogue
        // has answered is not a disabled instance, and falls through to the
        // "Invalid language code" arm below — which is the truth, since no
        // language is known yet.
        if (i18nEnabled === false) {
          throw new Error('Language selection is disabled on this instance')
        }

        // Validate language
        const lang = availableLanguages.find((l) => l.code === code)
        if (!lang) {
          throw new Error(`Invalid language code: ${code}`)
        }

        // Persist to the profile — that is what makes the choice, and so the
        // direction, follow the user across devices. A SIGNED-OUT caller (the
        // sign-in screen mounts this provider too) has no profile: the switch
        // still applies, remembered locally only. A genuine server failure
        // still throws, so a 500 never masquerades as a saved preference.
        const outcome = await updateLanguagePreference(code)
        if (outcome.status === 'failed') {
          throw new Error('Failed to update language preference on server')
        }
        if (outcome.status === 'saved' && outcome.languageCode !== code) {
          throw new Error('Failed to update language preference on server')
        }

        // Drop the old language's bundles so a stale cache cannot outlive it,
        // and forget which pairs were loaded for it.
        if (currentLanguage) {
          clearLanguageCache(currentLanguage)
          for (const pair of [...loadedRef.current]) {
            if (pair.startsWith(`${currentLanguage}:`)) {
              loadedRef.current.delete(pair)
            }
          }
        }
        setTranslations({})

        // Update local state (which triggers the translation fetch, and the
        // direction change with it).
        guessedRef.current = false
        chooseLanguage(code)

        // Both: a signed-in person whose access token ran out is `anonymous` to
        // that one request, and still signed in (WHIT-1962).
        return outcome.status === 'anonymous' && identityKey === null ? 'signed-out' : undefined
      } catch (err) {
        console.error('Failed to change language:', err)
        setError(err instanceof Error ? err : new Error('Failed to change language'))
        throw err
      }
    },
    [availableLanguages, currentLanguage, i18nEnabled, identityKey, chooseLanguage]
  )

  // A public page's own language, such as a booking page's (WHIT-2356): for a
  // visitor whose language was only assumed. Never over a choice, a profile or
  // what this browser remembers, and nothing is saved to a profile.
  const suggestLanguage = useCallback(
    (code: string) => {
      suggestedRef.current = code
      if (guessedRef.current && i18nEnabled && code !== languageRef.current && availableLanguages.some((l) => l.code === code)) {
        chooseLanguage(code)
      }
    },
    [availableLanguages, i18nEnabled, chooseLanguage]
  )

  // Helper to get a translation
  const getTranslation = useCallback(
    (domain: string, key: string, fallback?: string): string => {
      const own = (words[`${domain}:${key}`] as Record<string, string | undefined> | undefined)?.[currentLanguage ?? 'en']
      if (own) {
        return own
      }
      if (!currentLanguage) {
        return fallback || key
      }

      const domainTranslations = translations[domain]
      if (!domainTranslations) {
        return fallback || key
      }

      return domainTranslations[key] || fallback || key
    },
    [currentLanguage, translations, words]
  )

  // Direction comes off the RECORD, not off the code. An unknown or
  // not-yet-resolved language reads left-to-right rather than guessing.
  //
  // With i18n off it is pinned left-to-right outright, rather than read off the
  // default language's record: a deployment that has switched the feature off
  // has been promised a left-to-right product, and must not end up mirrored
  // because someone once set the default language's `direction` to 'rtl'.
  const direction: Direction =
    i18nEnabled === true
      ? availableLanguages.find((l) => l.code === currentLanguage)?.direction ?? FALLBACK_DIRECTION
      : FALLBACK_DIRECTION

  const productName = productNames?.[currentLanguage ?? 'en'] || givenName

  const value = useMemo<LanguageContextValue>(
    () => ({
      currentLanguage,
      availableLanguages,
      direction,
      i18nEnabled,
      translations,
      isLoading,
      error,
      setLanguage,
      suggestLanguage,
      getTranslation,
      ensureDomain,
      productName,
    }),
    [
      productName,
      currentLanguage,
      availableLanguages,
      direction,
      i18nEnabled,
      translations,
      isLoading,
      error,
      setLanguage,
      suggestLanguage,
      getTranslation,
      ensureDomain,
    ]
  )

  return <LanguageContext.Provider value={value}>{children}</LanguageContext.Provider>
}
