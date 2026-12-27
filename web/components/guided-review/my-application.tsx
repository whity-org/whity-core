'use client';

/**
 * One application, for the person who sent it (WHIT-1867): what is needed from
 * them, where it is, and what they sent. Nobody who reads it is named, and an
 * approval is not told before the server tells it. A question about one answer
 * is answered here, without sending anything again (WHIT-2156).
 */
import { useState, type ReactNode } from 'react';
import { Button } from '@whity/ui/button';
import { usePathname, useSearchParams } from 'next/navigation';
import { contentLanguage, localizedText } from '@whity/ui/localized-text';
import { useDateDisplay } from '@whity/features/datetime';
import { useUsualAnswer } from '@whity/features/forms';
import { useFormattingLocale, useLanguageCode, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { EasyButton, EasyButtons, EasyCard, EasyFailed, EasyLink, EasyLoading, EasyPage, EasyProblem } from '@/components/easy/easy-parts';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { WhereLine } from './line';
import { numbered, readingSections, type GuidedForm, type LineStep, type ReadingSection } from './model';
import { Messages, useQuestions, Write, type QuestionsState, type RouteQuestion } from './questions';
import { Section } from './reading';
import { ReadingBar, SectionNumbers } from './sections';

type Detail = components['schemas']['FormSubmissionDetailResponse']['data'];
type Progress = components['schemas']['FormSubmissionProgress'];

/** The stages by their names, and nothing about who is there. */
export function applicantSteps(progress: Progress): LineStep[] {
  const back = progress.can_resubmit || progress.stages.some((stage) => stage.status === 'sent_back');
  const refused = progress.state === 'not approved';
  const ended = refused || progress.state === 'withdrawn';
  const steps: LineStep[] = progress.stages.map((stage) => ({
    key: `stage-${stage.position}`,
    kind: stage.kind === 'finalise' ? 'document' : 'review',
    label: stage.label,
    state: back ? 'next' : stage.status === 'done' || stage.status === 'not_approved' ? 'done' : stage.status === 'current' && !ended ? 'now' : 'next',
  }));
  // With several open at once, it is at the first.
  const now = steps.findIndex((step) => step.state === 'now');
  return [
    { key: 'sent', kind: back ? 'changes' : 'sent', label: null, state: back ? 'now' : 'done' },
    ...(refused ? steps.filter((step) => step.state === 'done') : steps.map((step, n) => (n > now && step.state === 'now' ? { ...step, state: 'next' as const } : step))),
    ...(refused ? [{ key: 'refused', kind: 'refused' as const, label: null, state: 'now' as const }] : []),
  ];
}

export function MyApplication({ id, otherwise }: { id: number; otherwise: ReactNode }) {
  const t = useTranslation('documents');
  const arabic = useFormattingLocale() === 'ar';
  const pathname = usePathname() ?? '';
  const at = useSearchParams().get('at') ?? '';
  const found = useFetch<Detail>(async () => {
    const { data, response } = await api.GET('/api/v1/me/form-submissions/{id}', { params: { path: { id } } });
    if (!response.ok || !data?.data) throw new Error('mine');
    return data.data;
  }, [id]);
  const questions = useQuestions(found.data?.progress?.route_id ?? null, found.data?.progress?.route_id != null);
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
    // One block, not a grid: the bar stays in view for as long as all of this is.
    <div data-easy-sizes="" data-slot="my-application" className="mx-auto w-full max-w-[53.75rem]">
      <div className="grid gap-6">
      <WhereLine
        title={reading.headline ?? formName}
        by={[reading.headline ? formName : '', detail.reference ?? ''].filter(Boolean).join(arabic ? '، ' : ', ')}
        steps={applicantSteps(progress)}
      />
      {read ? (
        <>
          <SectionNumbers sections={sections} n={n} counts={[]} content={content} page={page} />
          <Section key={n} files={`/api/v1/me/form-submissions/${id}/files`} form={form} content={content} n={n} total={sections.length} section={sections[n - 1]} note={null} remarks={null} />
        </>
      ) : (
        <>
          <Questions state={questions} sections={sections} reading={(at) => page(`read.${at}`)} />
          <WhatNow detail={detail} progress={progress} reading={page('read.1')} />
        </>
      )}
      <nav aria-label={t('easyReview.more', 'More')} className="flex flex-wrap gap-x-8 border-t border-border pt-2 text-base">
        <EasyLink href={pathname} label={t('myApplication.all', 'Everything I sent')} />
        <EasyLink href={`${page('')}&whole=1`} label={t('easyReview.whole', 'Show everything')} />
      </nav>
      </div>
      {read && (
        <ReadingBar
          back={{ label: n > 1 ? t('easyReview.previousSection', 'Previous section') : t('easyReview.back', 'Back'), href: n > 1 ? page(`read.${n - 1}`) : page(''), icon: 'chevron-left' }}
          main={n < sections.length ? { label: t('easyReview.nextSection', 'Next section'), href: page(`read.${n + 1}`) } : null}
        />
      )}
    </div>
  );
}

/** What was asked about their answers: the open ones first, each answered in place. */
function Questions({ state, sections, reading }: { state: QuestionsState; sections: ReadingSection[]; reading: (section: number) => string }) {
  const t = useTranslation('documents');
  const asked = [...(state.data?.questions ?? [])].sort((a, b) => Number(b.open) - Number(a.open));
  if (asked.length === 0) return null;
  return (
    <section data-slot="my-questions" className="grid gap-4">
      <h2 className="text-lg font-semibold text-heading">{asked.some((one) => one.waits_for_applicant) ? t('myApplication.question', 'You have a question to answer') : t('myApplication.questions', 'Questions about your answers')}</h2>
      {asked.map((one) => {
        const at = sections.findIndex((section) => section.fields.some((field) => field.field_key === one.field));
        return <OneQuestion key={one.id} state={state} question={one} href={at < 0 ? null : reading(at + 1)} />;
      })}
    </section>
  );
}

function OneQuestion({ state, question, href }: { state: QuestionsState; question: RouteQuestion; href: string | null }) {
  const t = useTranslation('documents');
  const language = useLanguageCode();
  const [text, setText] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [number, about] = numbered(localizedText(question.title, language, 'en', ''));

  async function send() {
    setBusy(true);
    const wrong = await state.send(() => api.POST('/api/v1/route-questions/{id}/messages', { params: { path: { id: question.id } }, body: { text: text.trim() } }));
    setBusy(false);
    setProblem(wrong);
    if (wrong === null) setText('');
  }

  return (
    <EasyCard>
      <h3 dir="auto" className="font-semibold break-words">
        {number !== '' && <span className="text-link">{number}</span>} {about}
      </h3>
      <Messages question={question} />
      {question.open ? (
        <>
          <Write label={t('myApplication.answer', 'Your answer')} value={text} onChange={setText} />
          {problem !== null && <EasyProblem>{problem}</EasyProblem>}
          <div className="flex flex-wrap gap-3">
            <Button className="mb-0 ml-0 min-h-12 px-6 text-base" loading={busy} disabled={busy || text.trim() === ''} onClick={() => void send()}>
              {t('easyReview.chat.send', 'Send')}
            </Button>
          </div>
          <p className="text-sm">{t('myApplication.answer.line', 'Your application stays as it is. You don’t have to send it again.')}</p>
        </>
      ) : (
        <p className="font-medium">{t('easyReview.chat.closed', 'This question is closed')}</p>
      )}
      {href !== null && <EasyLink href={href} label={t('myApplication.seeAnswer', 'See your answer in the form')} />}
    </EasyCard>
  );
}

/** What happened, what is needed from them, and one way on. */
function WhatNow({ detail, progress, reading }: { detail: Detail; progress: Progress; reading: string }) {
  const t = useTranslation('documents');
  const { date } = useDateDisplay();
  const usual = useUsualAnswer();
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
  const expect = progress.longer_than_usual === true ? t('myApplication.reading.longer', 'This is taking longer than usual.') : usual(progress.usual_answer_days);
  return (
    <EasyPage wide title={t('myApplication.reading', 'Your application is being read')}>
      {since !== null && (
        <p>
          {here?.label
            ? t('myApplication.reading.since', 'It has been at “{stage}” since {date}.', { stage: here.label, date: since })
            : t('myApplication.reading.sinceHere', 'It has been at this step since {date}.', { date: since })}
        </p>
      )}
      {expect !== null && <p>{expect}</p>}
      <p>{t('myApplication.reading.line', 'Nothing is needed from you now. Whity tells you when there is news.')}</p>
      {notes}
      <EasyButtons>{see}</EasyButtons>
    </EasyPage>
  );
}
