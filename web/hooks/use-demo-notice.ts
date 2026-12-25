'use client';

import { DEMO_SETUP_DAYS, type DemoNotice } from '@/lib/demo-setup';
import { useTranslation } from '@whity/features/i18n';

/** Why what they built in the website's demo is not offered, in plain words (WHIT-1956). */
export function useDemoNotice(): (notice: DemoNotice) => string {
  const t = useTranslation('auth');

  return (notice) =>
    notice === 'expired'
      ? t(
          'register.demo.expired',
          'What you built in the demo was kept for {days} days, and that time has passed. Build it again on the website, or start from a ready setup.',
          { days: DEMO_SETUP_DAYS }
        )
      : notice === 'unreadable'
        ? t(
            'register.demo.unreadable',
            'This link is incomplete or too old, so what you built did not come with you. Open it again from the website, or start from a ready setup.'
          )
        : t(
            'register.demo.forNewWorkspace',
            'What you built is for a new workspace, so nothing changed here. It is offered when you create one.'
          );
}
