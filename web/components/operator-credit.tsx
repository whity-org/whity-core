import type { OperatorCredit } from '@/lib/operator-credit';

/**
 * The operator's credit, shown beside "Built on Whity" in the same quiet type:
 * the operator's own words, linking to its site when it gave one. Nothing when
 * the installation sets no credit.
 */
export function OperatorCreditLine({ credit }: { credit: OperatorCredit | null | undefined }) {
  if (!credit) return null;
  const className = 'text-xs text-muted-foreground';
  return credit.url ? (
    <a
      data-slot="operator-credit"
      href={credit.url}
      target="_blank"
      rel="noopener noreferrer"
      className={`${className} rounded-sm transition-colors hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring`}
    >
      {credit.label}
    </a>
  ) : (
    <span data-slot="operator-credit" className={className}>
      {credit.label}
    </span>
  );
}
