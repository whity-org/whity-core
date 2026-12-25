'use client';

/**
 * One application, for the person who sent it (WHIT-1867): what is needed from
 * them, where it is, and what they sent. Nobody who reads it is named, and an
 * approval is not told before the server tells it.
 */
import type { ReactNode } from 'react';
import { usePathname, useSearchParams } from 'next/navigation';
import { contentLanguage, localizedText } from '@whity/ui/localized-text';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { EasyButton, EasyButtons, EasyCard, EasyFailed, EasyLink, EasyLoading, EasyPage } from '@/components/easy/easy-parts';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { WhereLine } from './line';
import { readingSections, type GuidedForm, type LineStep } from './model';
import { useReviewNotes } from './notes';
import { Section } from './reading';

type Detail = components['schemas']['FormSubmissionDetailResponse']['data'];
type Progress = components['schemas']['FormSubmissionProgress'];

/** The stages by their names, and nothing about who is there. */
export function applicantSteps(progress: Progress): LineStep[] {
  const nobody = { people: [], more: 0 };
  const back = progress.can_resubmit || progress.stages.some((stage) => stage.status === 'sent_back');
  const refused = progress.state === 'not approved';
  const ended = refused || progress.state === 'withdrawn';
  const steps: LineStep[] = progress.stages.map((stage) => ({
    key: `stage-${stage.position}`,
    kind: stage.kind === 'finalise' ? 'document' : 'review',
    label: stage.label,
    ...nobody,
    state: back ? 'next' : stage.status === 'done' || stage.status === 'not_approved' ? 'done' : stage.status === 'current' && !ended ? 'now' : 'next',
  }));
  // With several open at once, it is at the first.
  const now = steps.findIndex((step) => step.state === 'now');
  return [
    { key: 'sent', kind: back ? 'changes' : 'sent', label: null, ...nobody, state: back ? 'now' : 'done' },
    ...(refused ? steps.filter((step) => step.state === 'done') : steps.map((step, n) => (n > now && step.state === 'now' ? { ...step, state: 'next' as const } : step))),
    ...(refused ? [{ key: 'refused', kind: 'refused' as const, label: null, ...nobody, state: 'now' as const }] : []),
  ];
}

export function MyApplication({ id, otherwise }: { id: number; otherwise: ReactNode }) {
  const t = useTranslation('documents');
  const arabic = useFormattingLocale() === 'ar';
  const pathname = usePathname() ?? '';
  const at = useSearchParams().get('at') ?? '';
  const none = useReviewNotes(0, false);
  const found = useFetch<Detail>(async () => {
    const { data, response } = await api.GET('/api/v1/me/form-submissions/{id}', { params: { path: { id } } });
    if (!response.ok || !data?.data) throw new Error('mine');
    return data.data;
  }, [id]);
  if (found.data === null) return found.error ? <EasyFailed onRetry={() => void found.refetch()} /> : <EasyLoading />;
  const { data: detail } = found;
  const { progress, reading } = detail;
  // Easy review is not on for this one: the page they always had.
  if (progress?.easy !== true || reading == null) return otherwise;

  const form = { ...reading, fields: detail.fields, files: detail.files ?? [], data: detail.data } as unknown as GuidedForm;
  const content = contentLanguage(form.fields.map((field) => field.label), arabic ? 'ar' : 'en');
  const sections = readingSections(form);
  const page = (to: string) => `${pathname}?id=${id}${to === '' ? '' : `&at=${to}`}`;
  const read = /^read\.(\d+)$/.exec(at);
  const n = Math.min(Math.max(1, Number(read?.[1] ?? 1)), Math.max(1, sections.length));
  const formName = localizedText(detail.form_name ?? null, arabic ? 'ar' : 'en', 'en', '') || t('subject.untitled', 'Request');

  return (
    <div data-easy-sizes="" data-slot="my-application" className="mx-auto grid w-full max-w-[53.75rem] gap-6">
      <WhereLine
        title={reading.headline ?? formName}
        by={[reading.headline ? formName : '', detail.reference ?? ''].filter(Boolean).join(arabic ? '، ' : ', ')}
        steps={applicantSteps(progress)}
        viewerId={null}
      />
      {read ? (
        <Section
          key={n}
          files={`/api/v1/me/form-submissions/${id}/files`}
          form={form}
          content={content}
          page={page}
          n={n}
          total={sections.length}
          section={sections[n - 1]}
          previous={n > 1 ? page(`read.${n - 1}`) : page('')}
          note={null}
          notes={none}
          hint=""
          last={null}
        />
      ) : (
        <WhatNow detail={detail} progress={progress} reading={page('read.1')} />
      )}
      <nav aria-label={t('easyReview.more', 'More')} className="flex flex-wrap gap-x-8 border-t border-border pt-2 text-base">
        <EasyLink href={pathname} label={t('myApplication.all', 'Everything I sent')} />
        <EasyLink href={`${page('')}&whole=1`} label={t('easyReview.whole', 'Show everything')} />
      </nav>
    </div>
  );
}

/** What happened, what is needed from them, and one way on. */
function WhatNow({ detail, progress, reading }: { detail: Detail; progress: Progress; reading: string }) {
  const t = useTranslation('documents');
  const { date } = useDateDisplay();
  const last = (kind: Progress['notes'][number]['kind']) => progress.notes.findLast((note) => note.kind === kind)?.note ?? null;
  const see = <EasyButton label={t('myApplication.see', 'See what you sent')} href={reading} />;
  const words = (title: string, text: string | null) =>
    text !== null && (
      <EasyCard>
        <h2 className="font-semibold">{title}</h2>
        <p dir="auto" className="break-words whitespace-pre-line">{text}</p>
      </EasyCard>
    );
  // Written for them along the way, without who wrote it.
  const notes = progress.notes.filter((note) => note.kind === 'note').map((note, n) => <div key={n} className="grid">{words(t('myApplication.note', 'A note for you'), note.note)}</div>);

  if (progress.can_resubmit) {
    return (
      <EasyPage wide title={t('myApplication.change', 'Something needs to change first')}>
        <p>{t('myApplication.change.line', 'Your answers and files are still there. Change only what is asked, then send it again.')}</p>
        {words(t('myApplication.change.what', 'What to change'), last('sent_back'))}
        <EasyButtons>
          <EasyButton main label={t('myApplication.change.go', 'Change it and send it again')} href={`/forms/${detail.form_id}?edit=${detail.id}`} />
          {see}
        </EasyButtons>
      </EasyPage>
    );
  }
  if (progress.state === 'not approved') {
    return (
      <EasyPage wide title={t('myApplication.refused', 'It was not approved')}>
        {words(t('myApplication.refused.why', 'Why'), last('not_approved'))}
        {notes}
        <EasyButtons>
          {see}
          <EasyButton label={t('myApplication.refused.again', 'Start a new one from this')} href={`/forms/${detail.form_id}?from=${detail.id}`} />
        </EasyButtons>
      </EasyPage>
    );
  }
  if (progress.state === 'withdrawn') {
    return (
      <EasyPage wide title={t('myApplication.withdrawn', 'This was withdrawn')}>
        <p>{t('myApplication.withdrawn.line', 'Nobody works on it any more.')}</p>
        <EasyButtons>{see}</EasyButtons>
      </EasyPage>
    );
  }
  if (progress.state === 'completed') {
    const document = progress.final_document;
    const open = document?.can_open === true && `/api/v1/me/form-submissions/${detail.id}/final-document`;
    return (
      <EasyPage wide title={progress.certificate !== null ? t('myApplication.certificate', 'Approved. Your certificate is ready') : t('myApplication.approved', 'It is approved')}>
        {words(t('easyReview.toldReady.where', 'Where it can be collected'), progress.certificate?.place ?? null)}
        {progress.certificate === null && document?.status === 'waiting' && document.to_applicant && <p>{t('myApplication.making', 'Your document is being made. It appears here when it is ready.')}</p>}
        {notes}
        <EasyButtons>
          {open !== false && (
            <EasyButton
              main={progress.certificate === null}
              icon="document"
              label={progress.certificate === null ? t('myApplication.open', 'Open your document') : t('myApplication.copy', 'Open a copy without the signature')}
              onClick={() => window.open(open, '_blank', 'noopener')}
            />
          )}
          {see}
        </EasyButtons>
      </EasyPage>
    );
  }
  // WHIT-1873: since when, so nobody opens this page every day to see if it moved. The
  // line above names the stages; with several open at once, it is at the first.
  const here = progress.stages.find((stage) => stage.status === 'current' && stage.kind !== 'finalise');
  const since = here?.since ? date(here.since) : null;
  return (
    <EasyPage wide title={t('myApplication.reading', 'Your application is being read')}>
      {since !== null && (
        <p>
          {here?.label
            ? t('myApplication.reading.since', 'It has been at “{stage}” since {date}.', { stage: here.label, date: since })
            : t('myApplication.reading.sinceHere', 'It has been at this step since {date}.', { date: since })}
        </p>
      )}
      {progress.usual_answer_days != null && (
        <p>
          {progress.usual_answer_days === 1
            ? t('myApplication.reading.usualOne', 'An answer usually takes 1 working day from when you send it.')
            : t('myApplication.reading.usual', 'An answer usually takes {count} working days from when you send it.', { count: progress.usual_answer_days })}
        </p>
      )}
      <p>{t('myApplication.reading.line', 'Nothing is needed from you now. Whity tells you when there is news.')}</p>
      {notes}
      <EasyButtons>{see}</EasyButtons>
    </EasyPage>
  );
}
