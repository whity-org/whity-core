'use client';

import Link from 'next/link';
import { useAuth } from '@/lib/auth-context';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

/**
 * A line across the app while a two-step rule's grace period runs (WC-525).
 *
 * An admin can require two-step sign-in with a few days' grace. Until now only
 * the sign-in response said so, and the app showed nothing: the first a person
 * heard of it was being asked to set up an authenticator at the deadline. This
 * says when, and links to setting it up. It can't be hidden: it goes away once
 * the authenticator is set up.
 */
export function TwoStepReminderBanner() {
  const t = useTranslation('auth');
  const dates = useDateDisplay();
  const { twoFactorEnrollmentDeadline: deadline } = useAuth();

  if (deadline === null) return null;

  const when = dates.date(new Date(deadline * 1000).toISOString());

  return (
    <div
      role="status"
      data-testid="two-step-reminder-banner"
      className="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-border bg-warning-tint px-6 py-2 text-sm text-foreground md:px-8"
    >
      <Icon name="shield" size={18} className="text-warning-text" />
      <span className="min-w-0 flex-1">
        <span className="font-semibold">
          {when
            ? t('twoStep.reminder.titleBy', 'Set up two-step sign-in by {date}.', { date: when })
            : t('twoStep.reminder.title', 'Set up two-step sign-in soon.')}
        </span>{' '}
        {t(
          'twoStep.reminder.body',
          'Your workspace asks for it. After that date you will need an authenticator app to sign in.'
        )}
      </span>
      <Button asChild size="sm" variant="outline">
        <Link href="/settings/security">{t('twoStep.reminder.action', 'Set up authenticator')}</Link>
      </Button>
    </div>
  );
}
