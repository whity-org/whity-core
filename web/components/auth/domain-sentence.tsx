/** The domains as people type them: `@example-bakery.com, @example-pharmacy.com`. */
export function domainList(domains: string[]): string {
  return domains.map((domain) => `@${domain}`).join(', ');
}

/**
 * A translated sentence with its `{domains}` placeholder shown as the domains,
 * strong and left to right in either language, so who may sign up is the
 * first thing read (WHIT-1611).
 */
export function DomainSentence({ text, domains }: { text: string; domains: string[] }) {
  const [before, after = ''] = text.split('{domains}');
  return (
    <>
      {before}
      <strong dir="ltr" className="font-semibold break-words">
        {domainList(domains)}
      </strong>
      {after}
    </>
  );
}
