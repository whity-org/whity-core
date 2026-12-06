/**
 * The operator's credit beside "Built on Whity" on public pages, such as
 * "Enabled by Example Partner" (`branding.credit_label` and
 * `branding.credit_url`, else WHITY_CREDIT_LABEL and WHITY_CREDIT_URL).
 * Null for none; `url` is an https address, or null for plain text.
 */
export type OperatorCredit = { label: string; url: string | null };

/** The branding body's `credit`, or null when it is missing or malformed. */
export function parseOperatorCredit(value: unknown): OperatorCredit | null {
  if (typeof value !== 'object' || value === null) return null;
  const { label, url } = value as Record<string, unknown>;
  if (typeof label !== 'string' || label.trim() === '') return null;
  return { label, url: typeof url === 'string' && /^https:\/\/[^\s/]+/i.test(url) ? url : null };
}
