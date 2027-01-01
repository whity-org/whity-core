'use client';

/**
 * One problem report, as the workspace's administrators read it (WHIT-2180):
 * the words, the last steps, the answers, and beside them the state, the
 * picture, the page and device, and passing it on.
 */

import { useId, useState } from 'react';
import { Avatar } from '@whity/ui/avatar';
import { Icon } from '@whity/ui/icon';
import { EmptyFirstTime } from '@whity/ui/page-states';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Skeleton } from '@whity/ui/skeleton';
import { useRichTranslation, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { SYSTEM_TENANT_ID } from '@/app/(protected)/admin/settings/settings-shared';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { useAuth } from '@/lib/auth-context';
import { PROBLEM_REPORTS_MANAGE } from '@/lib/capabilities';
import { throwUnlessOk } from '@/lib/forbidden';
import { Host, useHost } from '@/lib/problem-reports/host';
import { useWhen } from '@/lib/problem-reports/use-when';
import { useToast } from '@/lib/toast-context';
import { cn } from '@/lib/utils';
import { WAITING_CHANGED_EVENT } from '@/lib/waiting-changed';
import { AnswerBox } from './answer-box';
import { PassingOn } from './passing-on';
import { ReportFactsList, ReportSteps } from './report-facts';
import { BackLink, ReportCard, ReportPicture, ReportTitle, ReportWords, useStatusWords, type ReportStatus } from './report-parts';
import { useReportRefusal } from './use-report-refusal';
import { useReporter } from './use-reporter';

export type Report = components['schemas']['ProblemReport'];

const STATUSES: ReportStatus[] = ['new', 'looking', 'closed'];

export function TeamReport({ number }: { number: number }) {
  const t = useTranslation('admin');
  const { has, loading: accessLoading } = useCapabilities();
  const canRead = has(PROBLEM_REPORTS_MANAGE);
  const area = t('problemReports.area', 'problem reports');

  const found = useFetch(async () => {
    if (!canRead) return null;
    const { data, response } = await api.GET('/api/v1/problem-reports/{number}', { params: { path: { number } } });
    if (response.status === 404) return 'gone' as const;
    throwUnlessOk(response, 'failed');
    return data?.data ?? null;
  }, [canRead, number]);
  const [changed, setChanged] = useState<Report | null>(null);
  const report = changed ?? found.data;

  if (!accessLoading && !canRead) return <NoAccess area={area} permission={PROBLEM_REPORTS_MANAGE} />;

  return (
    <div className="grid gap-5 max-sm:[--control-h:3rem]" data-testid="problem-report">
      <div>
        <BackLink href="/admin/problem-reports">{t('problemReports.back', 'All reports')}</BackLink>
      </div>
      {found.error !== null ? (
        <LoadProblem forbidden={found.forbidden} message={t('problemReports.error.loadOne', 'The report could not be loaded.')} onRetry={found.refetch} area={area} />
      ) : report === 'gone' ? (
        <EmptyFirstTime
          icon="flag"
          title={t('problemReports.gone', 'This report is no longer here')}
          description={t('problemReports.goneHint', 'The person who sent it deleted it, or it was deleted by itself after it was closed.')}
        />
      ) : report === null ? (
        <div className="grid gap-5" aria-busy="true">
          <Skeleton className="h-10 w-64" />
          <Skeleton className="h-72 w-full" />
        </div>
      ) : (
        <Loaded report={report} onChanged={setChanged} />
      )}
    </div>
  );
}

function Loaded({ report, onChanged }: { report: Report; onChanged: (report: Report) => void }) {
  const t = useTranslation('admin');
  const rt = useRichTranslation('admin');
  const when = useWhen();
  const host = useHost();
  const { user } = useAuth();
  const { addToast } = useToast();
  const refused = useReportRefusal();
  const who = useReporter()(report.reporter);
  const visitor = report.reporter.kind === 'visitor';
  const fault = report.steps.find((step) => (step.status ?? 0) >= 500 && step.reference !== null)?.reference ?? null;
  const path = { number: report.number };

  const answer = async (body: string): Promise<string | null> => {
    const failed = t('problemReports.error.answer', 'The answer was not sent. Try again.');
    try {
      const { data, error, response } = await api.POST('/api/v1/problem-reports/{number}/answers', { params: { path }, body: { body } });
      if (!response.ok || data === undefined) return refused(error, failed, response.status);
      onChanged(data.data);
      window.dispatchEvent(new Event(WAITING_CHANGED_EVENT));
      if (data.emailed === false) addToast(t('problemReports.toast.notEmailed', 'The answer is kept here, but the email could not be sent.'), 'error');
      else addToast(t('problemReports.toast.answered', 'Answer sent'), 'success');
      return null;
    } catch {
      return failed;
    }
  };

  const hint =
    (visitor ? '' : `${t('problemReports.answer.where', 'They get it in their Inbox, and by email.')} `) +
    (report.language === 'ar'
      ? t('problemReports.answer.inArabic', 'They use {product} in Arabic, so answer in Arabic if you can.')
      : t('problemReports.answer.inEnglish', 'They use {product} in English, so answer in English if you can.'));

  return (
    <>
      <ReportTitle title={t('problemReports.one', 'Report')} number={report.number} status={report.status} />
      <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <div className="grid gap-5">
          <ReportCard>
            <ReportWords words={report.words} />
            <p className="text-muted-foreground">{[who.name, who.kind, when(report.sent_at)].filter(Boolean).map((part, index) => [index === 0 ? '' : ' · ', <bdi key={index}>{part}</bdi>])}</p>
          </ReportCard>

          <ReportCard title={t('problemReports.steps', 'Last steps')}>
            <ReportSteps steps={report.steps} />
            {fault !== null && (
              <div className="flex gap-2.5 rounded-control bg-primary-tint px-3.5 py-3" data-testid="report-fault">
                <Icon name="alert" size={20} className="mt-0.5" />
                <p className="min-w-0">
                  {rt(
                    'problemReports.fault',
                    'One of these was a fault in {product}. It is recorded as <0>{reference}</0>. The people who run <1>{host}</1> can look up the fault with that number, without this person or the picture.',
                    { reference: fault, host },
                    [<bdi key="reference" dir="ltr" className="font-mono" />, <Host key="host" />]
                  )}
                </p>
              </div>
            )}
          </ReportCard>

          {report.answers.length > 0 && (
            <ReportCard title={t('problemReports.answers', 'Answers')}>
              <ol className="grid gap-4">
                {report.answers.map((each) => {
                  const name = each.from_team ? each.by.name || t('problemReports.somebodyGone', 'Somebody who has left') : who.name;
                  return <Answer key={each.id} name={name} personId={each.by.profile_id} at={when(each.at)} body={each.body} />;
                })}
              </ol>
            </ReportCard>
          )}

          <ReportCard>
            {report.can_answer ? (
              <AnswerBox
                label={visitor ? t('problemReports.answer.byEmail', 'Answer by email') : t('problemReports.answer.label', 'Answer')}
                hint={hint}
                sendLabel={t('problemReports.answer.send', 'Send answer')}
                showIcon
                onSend={answer}
              />
            ) : (
              <p className="text-muted-foreground">
                {visitor ? t('problemReports.answer.noWay', 'This person left no email, so nobody can answer them.') : t('problemReports.answer.gone', 'This person is no longer here, so nobody can answer them.')}
              </p>
            )}
          </ReportCard>
        </div>

        <div className="grid gap-5">
          <StatusCard report={report} onChanged={onChanged} />
          {report.picture && (
            <ReportCard title={t('problemReports.picture', 'Picture')}>
              <ReportPicture src={`/api/v1/problem-reports/${report.number}/picture`} />
            </ReportCard>
          )}
          <ReportCard title={t('problemReports.device', 'Page and device')}>
            <ReportFactsList facts={report} who={visitor ? t('problemReports.kind.visitor', 'Not signed in') : t('problemReports.whoSignedIn', '{name}, signed in', { name: who.name })} />
          </ReportCard>
          {/* In the system workspace, the reader is one of the people it would go to. */}
          {user?.tenant_id !== SYSTEM_TENANT_ID && <PassingOn report={report} onChanged={onChanged} />}
          <p className="text-sm text-muted-foreground">
            {report.closed_at === null
              ? t('problemReports.goes.open', 'Deleted by itself 90 days after it is closed.')
              : t('problemReports.goes.closed', 'Deleted by itself 90 days after it was closed.')}
          </p>
        </div>
      </div>
    </>
  );
}

/** One message of a report's thread. */
export function Answer({ name, personId, at, body }: { name: string; personId: number | null; at: string | null; body: string }) {
  return (
    <li className="grid grid-cols-[36px_minmax(0,1fr)] gap-3">
      <Avatar name={name} personId={personId} size={36} />
      <div className="min-w-0">
        <p>
          <bdi className="font-semibold">{name}</bdi> {at !== null && <span className="text-sm text-muted-foreground">{at}</span>}
        </p>
        <p dir="auto" className="break-words whitespace-pre-wrap">
          {body}
        </p>
      </div>
    </li>
  );
}

function StatusCard({ report, onChanged }: { report: Report; onChanged: (report: Report) => void }) {
  const t = useTranslation('admin');
  const { addToast } = useToast();
  const refused = useReportRefusal();
  const words = useStatusWords();
  const id = useId();
  const [asked, setAsked] = useState<ReportStatus | null>(null);

  const change = async (status: ReportStatus) => {
    const failed = t('problemReports.error.status', 'The status was not changed. Try again.');
    setAsked(status);
    try {
      const { data, error, response } = await api.PATCH('/api/v1/problem-reports/{number}', { params: { path: { number: report.number } }, body: { status } });
      if (response.ok && data !== undefined) {
        onChanged(data.data);
        window.dispatchEvent(new Event(WAITING_CHANGED_EVENT));
      } else addToast(refused(error, failed, response.status), 'error');
    } catch {
      addToast(failed, 'error');
    } finally {
      setAsked(null);
    }
  };

  const chosen = asked ?? report.status;
  return (
    <ReportCard>
      <h2 id={id} className="text-lg font-semibold">
        {t('problemReports.column.status', 'Status')}
      </h2>
      <RadioGroup value={chosen} onValueChange={(next) => void change(next as ReportStatus)} aria-labelledby={id} className="gap-1.5">
        {STATUSES.map((status) => (
          <label
            key={status}
            className={cn(
              'flex min-h-10 cursor-pointer items-center gap-2.5 rounded-control border border-input px-3 max-sm:min-h-12',
              chosen === status && 'border-primary bg-primary-tint font-medium text-primary-tint-foreground'
            )}
          >
            <RadioGroupItem value={status} disabled={asked !== null} />
            {words[status]}
          </label>
        ))}
      </RadioGroup>
    </ReportCard>
  );
}
