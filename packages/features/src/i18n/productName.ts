/*
 * The installation's product name, as every translated string sees it.
 *
 * Kept apart from useTranslation and LanguageProvider so both can import it
 * without importing each other.
 */

/**
 * The product name `{product}` reads when no provider says otherwise
 * (register PI.1): an installation that names its own product passes it to
 * LanguageProvider.
 */
export const DEFAULT_PRODUCT_NAME = 'Whity'

/** The placeholders every string can use, before the caller's own. */
export function globalVars(productName: string | undefined): Record<string, string> {
  return { product: productName && productName.trim() !== '' ? productName : DEFAULT_PRODUCT_NAME }
}
