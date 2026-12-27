/**
 * LocalStorage utilities for i18n translation caching.
 *
 * Cache keys are formatted as: i18n_translations_{language_code}_{domain}
 * Values are JSON objects: { key: translation, ... }
 *
 * Each cache entry has a timestamp for potential TTL validation (24 hours default).
 */

export const CACHE_NAMESPACE = 'i18n_translations'
export const CACHE_TTL_MS = 24 * 60 * 60 * 1000 // 24 hours

/**
 * Where the last resolved language code is remembered for SIGNED-OUT visitors.
 *
 * The durable preference lives on the profile (`profiles.language_code`, via
 * PATCH /api/v1/settings/language) and always wins once a session exists — this
 * key is only how the public screens (sign-in, registration, password reset)
 * stay in the language the visitor last chose, since there is no profile to
 * read there. Signing in overwrites it with whatever the profile says, so the
 * two can never disagree for long.
 */
export const LANGUAGE_PREFERENCE_KEY = 'i18n_language'

interface CacheEntry {
  version: 1
  timestamp: number
  data: Record<string, string>
}

/**
 * Get cache key for a language and domain.
 *
 * @param languageCode Language code (e.g., 'en', 'ar')
 * @param domain Translation domain (e.g., 'common', 'email')
 * @returns Cache key string
 */
export function getCacheKey(languageCode: string, domain: string): string {
  return `${CACHE_NAMESPACE}_${languageCode}_${domain}`
}

/**
 * Store translations in localStorage.
 *
 * Stores the translations with a timestamp for TTL validation.
 * If localStorage is not available (private browsing, etc.), silently fails.
 *
 * @param languageCode Language code
 * @param domain Translation domain
 * @param translations Translation map { key: translation }
 */
export function setCachedTranslations(
  languageCode: string,
  domain: string,
  translations: Record<string, string>
): void {
  try {
    if (typeof window === 'undefined' || !window.localStorage) {
      return
    }

    const key = getCacheKey(languageCode, domain)
    const entry: CacheEntry = {
      version: 1,
      timestamp: Date.now(),
      data: translations,
    }

    window.localStorage.setItem(key, JSON.stringify(entry))
  } catch (e) {
    // Silently fail on quota exceeded or other storage errors
    // (private browsing, quota exceeded, etc.)
    console.warn('Failed to cache translations:', e)
  }
}

/**
 * Retrieve translations from localStorage.
 *
 * Returns null if:
 * - Cache entry doesn't exist
 * - Cache is expired (> 24 hours)
 * - Cache entry is malformed
 * - localStorage is not available
 *
 * @param languageCode Language code
 * @param domain Translation domain
 * @returns Translation map or null if not cached
 */
export function getCachedTranslations(
  languageCode: string,
  domain: string
): Record<string, string> | null {
  try {
    if (typeof window === 'undefined' || !window.localStorage) {
      return null
    }

    const key = getCacheKey(languageCode, domain)
    const cached = window.localStorage.getItem(key)

    if (!cached) {
      return null
    }

    const entry: CacheEntry = JSON.parse(cached)

    // Validate cache entry structure
    if (!entry.version || !entry.timestamp || !entry.data) {
      return null
    }

    // Check TTL (24 hours)
    const age = Date.now() - entry.timestamp
    if (age > CACHE_TTL_MS) {
      // Optionally delete expired cache (best effort)
      try {
        window.localStorage.removeItem(key)
      } catch {
        // Ignore cleanup errors
      }
      return null
    }

    return entry.data
  } catch (e) {
    // Silently fail on parse errors or other issues
    console.warn('Failed to retrieve cached translations:', e)
    return null
  }
}

/** A kept copy younger than this is not asked for again (WHIT-1870). */
export const FRESH_MS = 5 * 60 * 1000

/** Whether the kept copy was written within the last `ms` milliseconds. */
export function cachedWithin(languageCode: string, domain: string, ms: number): boolean {
  try {
    const entry = JSON.parse(window.localStorage.getItem(getCacheKey(languageCode, domain)) ?? '{}') as Partial<CacheEntry>
    return typeof entry.timestamp === 'number' && Date.now() - entry.timestamp < ms
  } catch {
    return false
  }
}

/** Whether two bundles say the same, whatever the order of their keys. */
export function sameTexts(a: Record<string, string>, b: Record<string, string>): boolean {
  const keys = Object.keys(a)
  return keys.length === Object.keys(b).length && keys.every((key) => a[key] === b[key])
}

/**
 * Clear all cached translations for a specific language.
 *
 * Useful when switching languages to ensure fresh data.
 * If localStorage is not available, silently fails.
 *
 * @param languageCode Language code to clear cache for
 */
export function clearLanguageCache(languageCode: string): void {
  try {
    if (typeof window === 'undefined' || !window.localStorage) {
      return
    }

    // Iterate through localStorage and remove all entries for this language
    const keysToDelete: string[] = []
    for (let i = 0; i < window.localStorage.length; i++) {
      const key = window.localStorage.key(i)
      if (key && key.startsWith(`${CACHE_NAMESPACE}_${languageCode}_`)) {
        keysToDelete.push(key)
      }
    }

    keysToDelete.forEach((key) => {
      window.localStorage.removeItem(key)
    })
  } catch (e) {
    // Silently fail
    console.warn('Failed to clear language cache:', e)
  }
}

/**
 * Read the language code remembered for a signed-out visitor.
 *
 * Returns null when nothing is stored or storage is unavailable. The caller
 * still validates the code against the live language list — a code that has
 * since been removed or disabled must not resurrect itself from storage.
 */
export function getRememberedLanguage(): string | null {
  try {
    if (typeof window === 'undefined' || !window.localStorage) {
      return null
    }
    return window.localStorage.getItem(LANGUAGE_PREFERENCE_KEY)
  } catch {
    return null
  }
}

/**
 * Remember a language code locally so the public screens keep it across
 * reloads. Best effort — a storage failure never blocks a language change.
 */
export function setRememberedLanguage(languageCode: string): void {
  try {
    if (typeof window === 'undefined' || !window.localStorage) {
      return
    }
    window.localStorage.setItem(LANGUAGE_PREFERENCE_KEY, languageCode)
  } catch {
    // Private mode / quota — the language still applies for this session.
  }
}

/**
 * A language somebody picked themselves, waiting to be saved on the account they
 * sign in to (WHIT-1962). Kept for this tab and a few minutes only, and apart
 * from {@link LANGUAGE_PREFERENCE_KEY}, which is whatever this browser last
 * showed: on a shared computer that is another person's choice. sessionStorage,
 * because signing in with Google or Whity ID leaves the page and comes back.
 */
const CHOICE_KEY = 'i18n_language_choice'
const CHOICE_KEPT_MS = 15 * 60 * 1000

export function rememberLanguageChoice(languageCode: string): void {
  try {
    window.sessionStorage.setItem(CHOICE_KEY, JSON.stringify({ code: languageCode, at: Date.now() }))
  } catch {
    // No storage: the page is still in that language, the account just isn't told.
  }
}

export function forgetLanguageChoice(): void {
  try {
    window.sessionStorage.removeItem(CHOICE_KEY)
  } catch {
    // Nothing was kept either.
  }
}

/** The choice still waiting, which this forgets: it belongs to one sign-in. */
export function takeLanguageChoice(): string | null {
  try {
    const kept: unknown = JSON.parse(window.sessionStorage.getItem(CHOICE_KEY) ?? 'null')
    forgetLanguageChoice()
    if (typeof kept !== 'object' || kept === null) return null
    const { code, at } = kept as { code?: unknown; at?: unknown }
    const age = Date.now() - (typeof at === 'number' ? at : 0)
    return typeof code === 'string' && age >= 0 && age <= CHOICE_KEPT_MS ? code : null
  } catch {
    return null
  }
}

/**
 * Clear all i18n caches.
 *
 * Use this when language data is invalidated globally.
 */
export function clearAllTranslationCaches(): void {
  try {
    if (typeof window === 'undefined' || !window.localStorage) {
      return
    }

    const keysToDelete: string[] = []
    for (let i = 0; i < window.localStorage.length; i++) {
      const key = window.localStorage.key(i)
      if (key && key.startsWith(CACHE_NAMESPACE)) {
        keysToDelete.push(key)
      }
    }

    keysToDelete.forEach((key) => {
      window.localStorage.removeItem(key)
    })
  } catch (e) {
    // Silently fail
    console.warn('Failed to clear all translation caches:', e)
  }
}
