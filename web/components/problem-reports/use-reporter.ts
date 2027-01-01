'use client';

import { useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';

type Reporter = components['schemas']['ProblemReport']['reporter'];

/** Who sent a report, and what they are here: "Ibrahim Mansour", "Member". */
export function useReporter(): (reporter: Reporter) => { name: string; kind: string | null } {
  const t = useTranslation('admin');
  return (reporter) => {
    if (reporter.kind === 'visitor') {
      const kind = t('problemReports.kind.visitor', 'Not signed in');
      return reporter.email === null ? { name: kind, kind: null } : { name: reporter.email, kind };
    }
    return {
      name: reporter.name || t('problemReports.somebodyGone', 'Somebody who has left'),
      kind: reporter.kind === 'customer' ? t('problemReports.kind.customer', 'Customer') : t('problemReports.kind.member', 'Member'),
    };
  };
}
