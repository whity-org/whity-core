'use client';

/**
 * Passing a report on to the people who run the installation (WHIT-2180).
 * They see nothing until an administrator of the workspace decides so, and the
 * administrator first sees exactly what goes: what the dialog shows is the
 * server's own answer for it, never put together here.
 */

import { useId, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { AreaError } from '@whity/ui/page-states';
import { Skeleton } from '@whity/ui/skeleton';
import { useRichTranslation, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { Host, useHost } from '@/lib/problem-reports/host';
import { useWhen } from '@/lib/problem-reports/use-when';
import { useToast } from '@/lib/toast-context';
import { ReportFactsList, ReportSteps } from './report-facts';
import { ReportCard, ReportPicture, ReportWords } from './report-parts';
import type { Report } from './team-report';
import { useReportRefusal } from './use-report-refusal';

type PassedOn = components['schemas']['PassedOnProblemReport'];

const HOST = [<Host key="host" />];

export function PassingOn({ report, onChanged }: { report: Report; onChanged: (report: Report) => void }) {
  const t = useTranslation('admin');
  const rt = useRichTranslation('admin');
  const host = useHost();
  const when = useWhen();
  const [open, setOpen] = useState(false);

  if (report.passed_on !== null) {
    const at = when(report.passed_on.at);
    return (
      <ReportCard title={t('problemReports.passedOn.title', 'Passed on')}>
        <p>{rt('problemReports.passedOn.to', 'Passed on to the people who run <0>{host}</0>', { host }, HOST)}</p>
        <p className="text-muted-foreground" data-testid="passed-on-by">
          <bdi>{report.passed_on.by.name || t('problemReports.somebodyGone', 'Somebody who has left')}</bdi>
          {at !== null && ` · ${at}`}
          {' · '}
          {report.passed_on.picture ? t('problemReports.passedOn.withPicture', 'with the picture') : t('problemReports.passedOn.noPicture', 'without a picture')}
        </p>
      </ReportCard>
    );
  }

  return (
    <ReportCard title={t('problemReports.passOn.title', 'Need more help?')}>
      <p>{rt('problemReports.passOn.notSeen', 'The people who run <0>{host}</0> have not seen this report.', { host }, HOST)}</p>
      <Button variant="outline" className="h-auto min-h-10 py-2 leading-snug whitespace-normal max-sm:min-h-12" onClick={() => setOpen(true)}>
        <span>{rt('problemReports.passOn.button', 'Send it to the people who run <0>{host}</0>', { host }, HOST)}</span>
      </Button>
      <p className="text-sm text-muted-foreground">
        {rt('problemReports.passOn.who', 'They look after <0>{host}</0> for every workspace on it. They don’t see the person’s name, email or the answers.', { host }, HOST)}
      </p>
      {open && <PassOnDialog report={report} host={host} onClose={() => setOpen(false)} onChanged={onChanged} />}
    </ReportCard>
  );
}

function PassOnDialog({ report, host, onClose, onChanged }: { report: Report; host: string; onClose: () => void; onChanged: (report: Report) => void }) {
  const t = useTranslation('admin');
  const rt = useRichTranslation('admin');
  const { addToast } = useToast();
  const refused = useReportRefusal();
  const id = useId();
  const [picture, setPicture] = useState(report.picture);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const path = { number: report.number };

  const preview = useFetch<PassedOn>(async () => {
    const { data, response } = await api.GET('/api/v1/problem-reports/{number}/passing-on', { params: { path, query: { picture } } });
    if (!response.ok || data === undefined) throw new Error('failed');
    return data.data;
  }, [report.number, picture]);
  const goes = preview.data;
  /** Never let a "send" go out beside a preview of the other choice. */
  const ready = goes !== null && !preview.loading && preview.error === null;

  const send = async () => {
    const failed = t('problemReports.passOn.failed', 'It was not sent. Try again.');
    setBusy(true);
    setProblem(null);
    try {
      const { data, error, response } = await api.POST('/api/v1/problem-reports/{number}/passing-on', { params: { path }, body: { picture } });
      if (!response.ok || data === undefined) setProblem(refused(error, failed, response.status));
      else {
        onChanged(data.data);
        addToast(t('problemReports.passOn.done', 'Report passed on'), 'success');
        onClose();
      }
    } catch {
      setProblem(failed);
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(next) => (next || busy ? undefined : onClose())}>
      <DialogContent className="text-base max-sm:[--control-h:3rem] sm:max-w-[620px]" data-testid="pass-on-dialog">
        <DialogHeader>
          <DialogTitle>{rt('problemReports.passOn.button', 'Send it to the people who run <0>{host}</0>', { host }, HOST)}</DialogTitle>
          <DialogDescription>{t('problemReports.passOn.exactly', 'This is everything they will see. Once it is sent, it can’t be taken back.')}</DialogDescription>
        </DialogHeader>

        {report.picture && (
          <label htmlFor={id} className="flex min-h-10 cursor-pointer items-center gap-2.5 max-sm:min-h-12">
            <Checkbox id={id} checked={picture} disabled={busy} onCheckedChange={(next) => setPicture(next === true)} />
            {t('problemReports.passOn.picture', 'Send the picture too')}
          </label>
        )}

        {preview.error !== null ? (
          <AreaError message={t('problemReports.passOn.previewFailed', 'What would be sent did not load.')} retryLabel={t('problemReports.retry', 'Try again')} onRetry={preview.refetch} />
        ) : goes === null ? (
          <Skeleton className="h-60 w-full" />
        ) : (
          <div className="grid gap-4 rounded-control border border-border p-4" aria-busy={preview.loading || undefined} data-testid="pass-on-preview">
            <ReportWords words={goes.words} />
            {goes.picture && <ReportPicture src={`/api/v1/problem-reports/${report.number}/picture`} />}
            <section className="grid gap-1.5">
              <h3 className="font-semibold">{t('problemReports.steps', 'Last steps')}</h3>
              <ReportSteps steps={goes.steps} />
            </section>
            <section className="grid gap-1.5">
              <h3 className="font-semibold">{t('problemReports.device', 'Page and device')}</h3>
              <ReportFactsList facts={goes} />
            </section>
            <PassedOnBy report={goes} />
          </div>
        )}
        {problem !== null && (
          <p role="alert" className="text-error-text">
            {problem}
          </p>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            {t('problemReports.passOn.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void send()} disabled={!ready} loading={busy}>
            {t('problemReports.passOn.send', 'Send it')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Which workspace passed it on, its number there, and who did. */
export function PassedOnBy({ report: { number, passed_on: by } }: { report: Pick<PassedOn, 'number' | 'passed_on'> }) {
  const t = useTranslation('admin');
  const when = useWhen();
  const at = when(by.at);
  const rows: [string, React.ReactNode][] = [
    [t('problemReports.from.workspace', 'Workspace'), <bdi key="w">{by.workspace}</bdi>],
    [
      t('problemReports.from.number', 'Report number'),
      <bdi key="n" dir="ltr" className="font-mono">
        P-{number}
      </bdi>,
    ],
    [t('problemReports.from.by', 'Passed on by'), <bdi key="b">{by.by || t('problemReports.somebodyGone', 'Somebody who has left')}</bdi>],
    [t('problemReports.from.at', 'Passed on'), at],
  ];
  return (
    <section className="grid gap-1.5">
      <h3 className="font-semibold">{t('problemReports.from.title', 'Where it comes from')}</h3>
      <dl className="grid gap-x-4.5 gap-y-1.5 sm:grid-cols-[max-content_1fr]">
        {rows.map(([name, value]) =>
          value === null ? null : (
            <div key={name} className="contents">
              <dt className="text-muted-foreground max-sm:text-sm">{name}</dt>
              <dd className="min-w-0 max-sm:mb-2">{value}</dd>
            </div>
          )
        )}
      </dl>
    </section>
  );
}
