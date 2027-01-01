'use client';

/**
 * A person's own problem report (WHIT-2180): what they wrote, the answers,
 * writing back, saying that it works now, and deleting it. Whoever reads it is
 * whoever sent it; the server gives it to nobody else.
 */

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Icon } from '@whity/ui/icon';
import { AreaError, EmptyFirstTime } from '@whity/ui/page-states';
import { Skeleton } from '@whity/ui/skeleton';
import { useRichTranslation, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { useAuth } from '@/lib/auth-context';
import { useHomePath } from '@/lib/branding-context';
import { Host, useHost } from '@/lib/problem-reports/host';
import { useWhen } from '@/lib/problem-reports/use-when';
import { useToast } from '@/lib/toast-context';
import { AnswerBox } from './answer-box';
import { ReportCard, ReportPicture, ReportTitle } from './report-parts';
import { Answer } from './team-report';
import { useReportRefusal } from './use-report-refusal';

type Own = components['schemas']['MyProblemReport'];

export function OwnReport({ number }: { number: number }) {
  const t = useTranslation('common');
  const found = useFetch(async () => {
    const { data, response } = await api.GET('/api/v1/me/problem-reports/{number}', { params: { path: { number } } });
    if (response.status === 404) return 'gone' as const;
    if (!response.ok || data === undefined) throw new Error('failed');
    return data.data;
  }, [number]);
  const [changed, setChanged] = useState<Own | null>(null);
  const report = changed ?? found.data;

  return (
    <div className="grid w-full max-w-2xl gap-5 max-sm:[--control-h:3rem]" data-testid="own-report">
      {found.error !== null ? (
        <AreaError message={t('ownReport.error.load', 'Your report could not be loaded.')} retryLabel={t('access.retry', 'Try again')} onRetry={found.refetch} />
      ) : report === 'gone' ? (
        <EmptyFirstTime
          icon="flag"
          title={t('ownReport.gone', 'This report is not here')}
          description={t('ownReport.goneHint', 'It was deleted, or it belongs to another account or workspace of yours.')}
        />
      ) : report === null ? (
        <div className="grid gap-5" aria-busy="true">
          <Skeleton className="h-10 w-64" />
          <Skeleton className="h-48 w-full" />
        </div>
      ) : (
        <Loaded report={report} onChanged={setChanged} />
      )}
    </div>
  );
}

function Loaded({ report, onChanged }: { report: Own; onChanged: (report: Own) => void }) {
  const t = useTranslation('common');
  const rt = useRichTranslation('common');
  const when = useWhen();
  const host = useHost();
  const router = useRouter();
  const home = useHomePath();
  const { user } = useAuth();
  const { addToast } = useToast();
  const refused = useReportRefusal();
  const [deleting, setDeleting] = useState(false);
  const [closing, setClosing] = useState(false);
  const path = { number: report.number };
  const you = t('ownReport.you', 'You');
  const me = typeof user?.id === 'number' ? user.id : null;
  const passedOn = report.passed_on_at === null ? null : when(report.passed_on_at);

  const answer = async (body: string): Promise<string | null> => {
    const failed = t('ownReport.error.send', 'It was not sent. Try again.');
    try {
      const { data, error, response } = await api.POST('/api/v1/me/problem-reports/{number}/answers', { params: { path }, body: { body } });
      if (!response.ok || data === undefined) return refused(error, failed, response.status);
      onChanged(data.data);
      addToast(t('ownReport.sent', 'Sent'), 'success');
      return null;
    } catch {
      return failed;
    }
  };

  const worksNow = async () => {
    const failed = t('ownReport.error.close', 'That was not saved. Try again.');
    setClosing(true);
    try {
      const { data, error, response } = await api.POST('/api/v1/me/problem-reports/{number}/close', { params: { path } });
      if (response.ok && data !== undefined) {
        onChanged(data.data);
        addToast(t('ownReport.closed', 'Good to hear. Your report is closed.'), 'success');
      } else addToast(refused(error, failed, response.status), 'error');
    } catch {
      addToast(failed, 'error');
    } finally {
      setClosing(false);
    }
  };

  const remove = async () => {
    const failed = t('ownReport.error.delete', 'Your report was not deleted. Try again.');
    try {
      const { error, response } = await api.DELETE('/api/v1/me/problem-reports/{number}', { params: { path } });
      if (!response.ok && response.status !== 404) {
        addToast(refused(error, failed, response.status), 'error');
        return;
      }
      addToast(t('ownReport.deleted', 'Your report was deleted'), 'success');
      router.replace(home);
    } catch {
      addToast(failed, 'error');
    }
  };

  return (
    <>
      <ReportTitle title={t('ownReport.title', 'Your report')} number={report.number} status={report.status} />
      <ReportCard>
        <ol className="grid gap-4" aria-label={t('ownReport.messages', 'Messages')}>
          <Answer name={you} personId={me} at={when(report.sent_at)} body={report.words === '' ? t('ownReport.noWords', 'You wrote nothing.') : report.words} />
          {report.answers.map((each) => (
            <Answer
              key={each.id}
              name={each.from_team ? each.by?.name || t('ownReport.team', 'The people who run this workspace') : you}
              personId={each.from_team ? (each.by?.profile_id ?? null) : me}
              at={when(each.at)}
              body={each.body}
            />
          ))}
        </ol>
      </ReportCard>
      {report.passed_on_at !== null && (
        <p className="flex items-start gap-2 text-muted-foreground" data-testid="own-passed-on">
          <Icon name="send" size={18} className="mt-1" />
          <span>
            {rt('ownReport.passedOn', 'Passed on to the people who run <0>{host}</0>', { host }, [<Host key="host" />])}
            {passedOn !== null && ` · ${passedOn}`}
          </span>
        </p>
      )}
      <ReportCard>
        <AnswerBox label={t('ownReport.writeBack', 'Write back')} sendLabel={t('ownReport.send', 'Send')} onSend={answer}>
          {report.status !== 'closed' && (
            <Button type="button" variant="outline" loading={closing} onClick={() => void worksNow()}>
              <Icon name="check" />
              {t('ownReport.worksNow', 'It works now')}
            </Button>
          )}
        </AnswerBox>
      </ReportCard>
      {report.picture && (
        <ReportCard title={t('ownReport.picture', 'The picture you sent')}>
          <ReportPicture src={`/api/v1/me/problem-reports/${report.number}/picture`} />
        </ReportCard>
      )}
      <p className="flex flex-wrap items-center gap-x-2 text-sm text-muted-foreground">
        {t('ownReport.canDelete', 'You can delete your report at any time.')}
        <Button variant="link" className="h-auto min-h-10 px-1 max-sm:min-h-12" onClick={() => setDeleting(true)}>
          {t('ownReport.delete', 'Delete it')}
        </Button>
      </p>
      <ConfirmAction
        open={deleting}
        onOpenChange={setDeleting}
        title={t('ownReport.confirm.title', 'Delete your report?')}
        description={
          report.passed_on_at === null
            ? t('ownReport.confirm.body', 'What you wrote, the picture and the answers are deleted for everybody. This can’t be undone.')
            : t('ownReport.confirm.bodyPassedOn', 'What you wrote, the picture and the answers are deleted for everybody, also for those it was passed on to. This can’t be undone.')
        }
        confirmLabel={t('ownReport.confirm.yes', 'Delete report')}
        cancelLabel={t('ownReport.confirm.no', 'Keep it')}
        onConfirm={remove}
      />
    </>
  );
}
