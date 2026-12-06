'use client';

/**
 * /paid (WHIT-1518): where a customer comes back to after paying with a link
 * that had nowhere else to send them. Anyone can open this address, so it
 * says nothing about whether money arrived; the provider's signed
 * notification does that, to the workspace.
 */

import { PublicOutcome } from '@/components/auth/public-outcome';
import { PublicShell } from '@/components/auth/public-shell';
import { useTranslation } from '@whity/features/i18n';

export default function PaidPage() {
  const t = useTranslation('auth');

  return (
    <PublicShell>
      <PublicOutcome
        testId="paid"
        icon="success"
        tone="brand"
        title={t('paid.title', 'Thank you')}
        description={t('paid.body', 'The business is told as soon as your payment goes through. You can close this page.')}
      />
    </PublicShell>
  );
}
