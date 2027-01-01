'use client';

/**
 * One application read section by section (WHIT-1858): each question on its own
 * strip with its answer under it, and under that whatever was said about it
 * (WHIT-2156): a reviewer's note, the reader's own, a question to the applicant.
 */
import { useState, type ReactNode } from 'react';
import { ContentDirection } from '@whity/ui/content-direction';
import { Icon, type IconName } from '@whity/ui/icon';
import { localizedText, type ContentLanguage } from '@whity/ui/localized-text';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { ReviewAnswer, type FillableField } from '@/components/forms/form-fill';
import type { Answer } from '@/components/forms/form-fields';
import { EasyPage } from '@/components/easy/easy-parts';
import { FileAnswer } from './file-answer';
import { answersOf, numbered, type GuidedForm, type GuidedRoute, type GuidedView, type ReadingSection } from './model';
import { OwnNote, type NoteWords, type ReviewNotes } from './notes';
import { QuestionChat, questionAbout, type QuestionsState } from './questions';
import { ReviewerNoteCard, type ReviewerNote } from './reviewer-notes';

/** What every page about one application is made from. */
export interface Shared {
  view: GuidedView;
  route: GuidedRoute;
  form: GuidedForm;
  content: ContentLanguage;
  page: (to: string) => string;
  nameOf: (id: number | null | undefined) => string;
}

/** What can be said about the answers while they are read. */
export interface Remarks {
  routeId: number;
  notes: ReviewNotes;
  words: NoteWords;
  /** All of them, for "Note 2 of 3". */
  reviewers: ReviewerNote[];
  /** The one "Next note" went to, from 1. */
  current: number | null;
  reload: () => Promise<void>;
  questions: QuestionsState | null;
}

/** One of the form's own pages: each question with its answer. */
export function Section({ files, form, content, n, total, section, note, remarks }: Pick<Shared, 'form' | 'content'> & {
  /** Where its files are read from. */
  files: string;
  n: number;
  total: number;
  section: ReadingSection | undefined;
  note: ReactNode;
  remarks: Remarks | null;
}) {
  const t = useTranslation('documents');
  const title = localizedText(section?.title ?? null, content.lang, 'en', '');
  const description = localizedText(section?.description ?? null, content.lang, 'en', '');
  const whole = remarks?.reviewers.flatMap((one, i) => (one.section === n && one.field === null ? [{ one, i }] : [])) ?? [];
  return (
    <EasyPage wide title={title || (total > 1 ? t('easyReview.sectionN', 'Section {n}', { n }) : t('easyReview.answers', 'The answers'))}>
      {note}
      {remarks !== null &&
        whole.map(({ one, i }) => (
          <ReviewerNoteCard
            key={`${one.opinion.id}.${one.part.part}`}
            note={one}
            n={i + 1}
            total={remarks.reviewers.length}
            current={remarks.current === i + 1}
            about={localizedText(one.part.title, content.lang, 'en', '') || t('easyReview.asWhole', 'The application as a whole')}
            reload={remarks.reload}
          />
        ))}
      <ContentDirection content={content} className="grid gap-5">
        {description !== '' && <p className="whitespace-pre-line">{description}</p>}
        {(section?.fields ?? []).map((field) => (
          <Asked key={field.field_key} field={field} files={files} form={form} content={content} remarks={remarks} />
        ))}
      </ContentDirection>
    </EasyPage>
  );
}

/** One question: its words, its answer, and what was said about it. */
function Asked({ field, files: address, form, content, remarks }: Pick<Shared, 'form' | 'content'> & { field: FillableField; files: string; remarks: Remarks | null }) {
  const t = useTranslation('documents');
  const language = useFormattingLocale() === 'ar' ? 'ar' : 'en';
  // Opened here by the person: the box takes the focus.
  const [writing, setWriting] = useState(false);
  const [asking, setAsking] = useState(false);
  const key = field.field_key;
  const question = localizedText(field.label, content.lang, 'en', key);
  const [number, words] = numbered(question);
  const files = field.field_type === 'file' ? form.files.filter((file) => file.field_key === key) : [];
  const notes = remarks?.notes ?? null;
  const mine = notes?.notes?.[key] ?? '';
  const noted = notes?.notes != null && (writing || mine !== '' || notes.saving[key] === 'failed');
  const chat = questionAbout(remarks?.questions?.data ?? null, key);
  const mayAsk = remarks?.questions?.data?.can_ask === true && !asking && chat?.open !== true;
  const mayNote = notes?.notes != null && !noted;
  const action = (icon: IconName, label: string, onClick: () => void) => (
    <button type="button" onClick={onClick} className="flex min-h-12 items-center gap-2 rounded-control font-medium text-link outline-none hover:underline focus-visible:ring-2 focus-visible:ring-ring">
      <Icon name={icon} size={20} />
      {label}
    </button>
  );
  return (
    <section role="group" aria-label={question} data-slot="asked" className="grid grid-cols-[minmax(0,1fr)] overflow-hidden rounded-card border border-border bg-card sm:grid-cols-[minmax(0,1fr)_auto]">
      <h2 className="flex items-center gap-3 border-b border-border bg-primary-tint px-5 py-3 font-semibold sm:col-start-1 sm:row-start-1">
        {number !== '' && <span className="shrink-0 text-link">{number}</span>}
        <span className="min-w-0 break-words">{words}</span>
      </h2>
      <div data-slot="answer" data-private="" className="min-w-0 px-5 py-4 text-lg break-words whitespace-pre-line sm:col-span-2 sm:row-start-2">
        {files.length > 0 ? (
          <span className="grid gap-3 text-base whitespace-normal">
            {files.map((file) => (
              <FileAnswer key={file.id} address={`${address}/${file.id}`} file={file} />
            ))}
          </span>
        ) : (
          <AnswerText form={form} content={content} fieldKey={key} value={answersOf(form)[key]} />
        )}
      </div>
      {(mayAsk || mayNote) && (
        <div lang={language} dir={language === 'ar' ? 'rtl' : 'ltr'} className="flex flex-wrap items-center gap-x-6 px-5 max-sm:pb-2 sm:col-start-2 sm:row-start-1 sm:flex-nowrap sm:border-b sm:border-border sm:bg-primary-tint">
          {mayAsk && action('comment', t('easyReview.chat.ask', 'Ask the applicant'), () => setAsking(true))}
          {mayNote && action('edit', t('easyReview.note.write', 'Add a note'), () => setWriting(true))}
        </div>
      )}
      {remarks !== null && (
        <div className="grid gap-4 px-5 pb-5 empty:hidden sm:col-span-2">
          {remarks.reviewers.map((one, i) =>
            one.field === key ? (
              <ReviewerNoteCard key={`${one.opinion.id}.${one.part.part}`} note={one} n={i + 1} total={remarks.reviewers.length} current={remarks.current === i + 1} about={null} reload={remarks.reload} />
            ) : null,
          )}
          {noted && <OwnNote field={key} state={remarks.notes} words={remarks.words} focus={writing} />}
          {remarks.questions !== null && (asking || chat !== null) && (
            <QuestionChat
              // A closed one stays to be read until a new one is asked.
              key={asking && chat?.open !== true ? 'new' : chat?.id}
              state={remarks.questions}
              routeId={remarks.routeId}
              field={key}
              question={asking && chat?.open !== true ? null : chat}
              onCancel={() => setAsking(false)}
              onNote={
                remarks.notes.notes === null
                  ? null
                  : (text) => {
                      remarks.notes.change(key, mine === '' ? text : `${mine}\n${text}`);
                      setWriting(true);
                    }
              }
            />
          )}
        </div>
      )}
    </section>
  );
}

/** People and units by name; one that is gone is never its number. */
export function AnswerText({ form, content, fieldKey, value }: { form: GuidedForm; content: ContentLanguage; fieldKey: string; value: Answer | undefined }) {
  const t = useTranslation('documents');
  const field = form.fields.find((one) => one.field_key === fieldKey);
  if (field === undefined) return null;
  const names = form.references?.[field.field_type];
  if ((field.field_type === 'profile_ref' || field.field_type === 'ou_ref') && value !== undefined && value !== '' && !names?.some((one) => one.value === String(value))) {
    return <>{field.field_type === 'profile_ref' ? t('record.person.former', 'A former member') : t('easyReview.unitGone', 'A unit that no longer exists')}</>;
  }
  const shown = typeof value === 'number' ? String(value) : (value ?? undefined);
  return (
    <span dir="auto">
      <ReviewAnswer
        field={field}
        value={shown}
        preferArabic={content.lang === 'ar'}
        references={form.references}
        knownFiles={Object.fromEntries(form.files.map((file) => [String(file.id), { filename: file.filename, byte_size: file.byte_size ?? 0 }]))}
      />
    </span>
  );
}
