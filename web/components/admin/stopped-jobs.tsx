'use client';

import { useEffect, useState } from 'react';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { api, type components } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';

type StoppedJob = components['schemas']['StoppedJob'];

/**
 * Background jobs that were cut off (WHIT-2033) or failed on every try (WHIT-2143), for the operator: what each
 * is, what it may have done, and whether to run it again. Nothing at all when
 * there is none, or for somebody who may not read it.
 */
export function StoppedJobs() {
  const t = useTranslation('admin');
  const language = useLanguageCode() === 'ar' ? 'ar' : 'en';
  const dates = useDateDisplay();
  const { addToast } = useToast();
  const [jobs, setJobs] = useState<StoppedJob[]>([]);
  const [asking, setAsking] = useState<StoppedJob | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    const controller = new AbortController();
    api
      .GET('/api/v1/platform/stopped-jobs', { signal: controller.signal })
      .then(({ data, response }) => {
        if (response.ok && Array.isArray(data?.data)) setJobs(data.data);
      })
      .catch(() => {
        // Not the operator, or no answer: the page around it still works.
      });
    return () => controller.abort();
  }, []);

  if (jobs.length === 0) return null;

  const started = (job: StoppedJob) => dates.dateTime(job.started_at);

  const settle = async (job: StoppedJob, what: 'run' | 'leave') => {
    setBusy(true);
    try {
      const params = { params: { path: { id: job.id } } };
      const { response } =
        what === 'run'
          ? await api.POST('/api/v1/platform/stopped-jobs/{id}/run', params)
          : await api.POST('/api/v1/platform/stopped-jobs/{id}/leave', params);
      if (!response.ok && response.status !== 409) throw new Error(String(response.status));
      setJobs((all) => all.filter((other) => other.id !== job.id));
      if (response.status === 409) {
        addToast(t('stoppedJobs.gone', 'Somebody dealt with this already'), 'info');
      } else {
        addToast(what === 'run' ? t('stoppedJobs.runDone', 'It runs again in a moment') : t('stoppedJobs.leaveDone', 'Left as it is'), 'success');
      }
    } catch {
      addToast(t('stoppedJobs.failed', 'That didn’t work. Try again.'), 'error');
    } finally {
      setBusy(false);
      setAsking(null);
    }
  };

  return (
    <section aria-labelledby="stopped-jobs" className="space-y-3">
      <h2 id="stopped-jobs" className="text-lg font-semibold">
        {t('stoppedJobs.title', 'Jobs that didn’t finish')}
      </h2>
      <p className="text-sm text-muted-foreground">
        {t('stoppedJobs.note', 'These jobs in the background were cut off, or failed each time they were tried. They don’t run again by themselves, so that nothing is sent or paid twice. Failures of the last 14 days are here, also from before an update.')}
      </p>
      <ul className="divide-y divide-border rounded-lg border border-border" data-testid="stopped-jobs">
        {jobs.map((job) => (
          <li key={job.id} className="flex min-h-12 flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
            <div className="min-w-0 flex-1 basis-80 space-y-1">
              <p className="font-medium" dir="auto">
                {job.label[language]}
              </p>
              <p className="text-muted-foreground">
                <bdi>{job.workspace}</bdi> · {job.failed ? t('stoppedJobs.failedEachTime', 'failed each time') : t('stoppedJobs.cutOff', 'cut off')}
                {started(job) !== null && <> · {t('stoppedJobs.started', 'started {when}', { when: started(job) ?? '' })}</>}
                {job.times > 1 && <> · {t('stoppedJobs.times', '{times} times', { times: String(job.times) })}</>}
              </p>
              <p>{job.done[language]}</p>
            </div>
            <div className="flex flex-wrap gap-2">
              {job.can_run && (
                <Button variant="outline" disabled={busy} onClick={() => setAsking(job)}>
                  {t('stoppedJobs.run', 'Run again')}
                </Button>
              )}
              <Button variant="ghost" disabled={busy} onClick={() => void settle(job, 'leave')}>
                {t('stoppedJobs.leave', 'Leave it')}
              </Button>
            </div>
          </li>
        ))}
      </ul>
      <ConfirmAction
        open={asking !== null}
        onOpenChange={() => setAsking(null)}
        title={t('stoppedJobs.runTitle', 'Run this again?')}
        description={asking === null ? '' : asking.done[language]}
        confirmLabel={t('stoppedJobs.run', 'Run again')}
        cancelLabel={t('stoppedJobs.cancel', 'Cancel')}
        onConfirm={() => (asking === null ? undefined : settle(asking, 'run'))}
      />
    </section>
  );
}
