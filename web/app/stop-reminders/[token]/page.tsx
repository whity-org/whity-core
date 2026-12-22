'use client';

/**
 * "Stop reminders about this form", from the reminder email (WHIT-1762). Opening the
 * link is the one click: it stops them and says so. No sign-in.
 */

import { use } from 'react';
import { PublicShell } from '@/components/auth/public-shell';
import { LinkOutcome, Outcome, usePublicLink, useStartInLanguage } from '@/components/proposals/public-proposal';
import { api } from '@/lib/api/client';
import { useTranslation } from '@whity/features/i18n';

export default function StopRemindersPage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = use(params);
  const t = useTranslation('auth');
  const { state, retry } = usePublicLink<{ stopped: boolean; language: string | null }>(token, (tk) =>
    api.POST('/api/v1/public/form-reminders/{token}/stop', { params: { path: { token: tk } } })
  );
  useStartInLanguage(state.kind === 'ready' ? state.data.language : null);

  return (
    <PublicShell brand={null}>
      {state.kind === 'ready' ? (
        <Outcome
          icon="check"
          tone="ok"
          title={t('reminders.stopped.title', 'No more reminders about this form')}
          body={t('reminders.stopped.body', 'Your answers are still saved. You can open the form and finish it whenever you like.')}
        />
      ) : state.kind === 'gone' ? (
        <Outcome
          icon="link"
          tone="muted"
          title={t('reminders.gone.title', 'This link doesn’t work any more')}
          body={t('reminders.gone.body', 'You can choose which emails you get under Preferences, Notifications.')}
        />
      ) : (
        <LinkOutcome
          kind={state.kind}
          onRetry={retry}
          failedTitle={t('reminders.failed.title', 'The reminders could not be stopped')}
          loadingLabel={t('reminders.loading', 'Stopping the reminders…')}
        />
      )}
    </PublicShell>
  );
}
