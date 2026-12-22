'use client';

/**
 * "Stop reminders about this form", from the reminder email (WHIT-1762). No sign-in.
 * Opening the link changes nothing, because mail systems open links by themselves;
 * the button does.
 */

import { use, useState } from 'react';
import { PublicShell } from '@/components/auth/public-shell';
import { LinkOutcome, Outcome, useStartInLanguage } from '@/components/proposals/public-proposal';
import { Button } from '@whity/ui/button';
import { api } from '@/lib/api/client';
import { useTranslation } from '@whity/features/i18n';

type State = 'ask' | 'loading' | 'stopped' | 'gone' | 'busy' | 'failed';

export default function StopRemindersPage({
  params,
  searchParams,
}: {
  params: Promise<{ token: string }>;
  searchParams: Promise<{ lang?: string | string[] }>;
}) {
  const { token } = use(params);
  const { lang } = use(searchParams);
  const t = useTranslation('auth');
  const [state, setState] = useState<State>(/^[a-f0-9]{64}$/.test(token) ? 'ask' : 'gone');
  useStartInLanguage(typeof lang === 'string' ? lang : null);

  const stop = async () => {
    setState('loading');
    try {
      const { response } = await api.POST('/api/v1/public/form-reminders/{token}/stop', { params: { path: { token } } });
      setState(response.ok ? 'stopped' : response.status === 404 ? 'gone' : response.status === 429 ? 'busy' : 'failed');
    } catch {
      setState('failed');
    }
  };

  return (
    <PublicShell brand={null}>
      {state === 'ask' ? (
        <Outcome
          icon="notification"
          tone="muted"
          title={t('reminders.ask.title', 'Stop reminders about this form?')}
          body={t('reminders.ask.body', 'Your answers stay saved either way.')}
          action={<Button onClick={() => void stop()}>{t('reminders.ask.stop', 'Stop reminders about this form')}</Button>}
        />
      ) : state === 'stopped' ? (
        <Outcome
          icon="check"
          tone="ok"
          title={t('reminders.stopped.title', 'No more reminders about this form')}
          body={t('reminders.stopped.body', 'Your answers are still saved. You can open the form and finish it whenever you like.')}
        />
      ) : state === 'gone' ? (
        <Outcome
          icon="link"
          tone="muted"
          title={t('reminders.gone.title', 'This link doesn’t work any more')}
          body={t('reminders.gone.body', 'You can choose which emails you get under Preferences, Notifications.')}
        />
      ) : (
        <LinkOutcome
          kind={state}
          onRetry={() => void stop()}
          failedTitle={t('reminders.failed.title', 'The reminders could not be stopped')}
          loadingLabel={t('reminders.loading', 'Stopping the reminders…')}
        />
      )}
    </PublicShell>
  );
}
