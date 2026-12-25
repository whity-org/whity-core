/** What search engines and AI assistants read about Whity itself, on pages with no description of their own. */
export const WHITY_DESCRIPTION =
  'Business software for invoices, stock, bookings, documents and approvals, in Arabic and English.';

/**
 * The default page description. Only Whity's own sites have one: a workspace or
 * installation with its own brand may be anything (a clinic, an exam product),
 * so it gets none rather than a line about Whity.
 */
export function siteDescription(siteName: string): string | undefined {
  return siteName.trim() === 'Whity' ? WHITY_DESCRIPTION : undefined;
}
