/**
 * PI.1: the installation's product name as `GET /api/v1/branding` sends it
 * (`productName`), what `{product}` reads in every string.
 */

/** The product name, or undefined for anything else (the strings then say Whity). */
export function parseProductName(value: unknown): string | undefined {
  return typeof value === 'string' && value.trim() !== '' ? value.trim() : undefined;
}
