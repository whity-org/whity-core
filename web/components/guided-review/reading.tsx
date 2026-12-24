'use client';

/** One application read section by section: its questions, answers and files, with a place for a note. */
import type { ReactNode } from 'react';
import { ContentDirection } from '@whity/ui/content-direction';
import { localizedText, type ContentLanguage } from '@whity/ui/localized-text';
import { useTranslation } from '@whity/features/i18n';
import { ReviewAnswer } from '@/components/forms/form-fill';
import type { Answer } from '@/components/forms/form-fields';
import { EasyButton, EasyButtons, EasyPage } from '@/components/easy/easy-parts';
import { FileAnswer } from './file-answer';
import { NoteBeside, type ReviewNotes } from './notes';
import { answersOf, type GuidedForm, type GuidedRoute, type GuidedView, type ReadingSection } from './model';

/** What every page about one application is made from. */
export interface Shared {
  view: GuidedView;
  route: GuidedRoute;
  form: GuidedForm;
  content: ContentLanguage;
  page: (to: string) => string;
  nameOf: (id: number | null | undefined) => string;
}

/** One of the form's own pages: each question with its answer. */
export function Section({
  files: address,
  form,
  content,
  page,
  n,
  total,
  section,
  previous,
  note,
  notes,
  hint,
  last,
}: Pick<Shared, 'form' | 'content' | 'page'> & {
  /** Where its files are read from. */
  files: string;
  notes: ReviewNotes;
  /** Who reads the notes, said once. */
  hint: string;
  n: number;
  total: number;
  section: ReadingSection | undefined;
  previous: string;
  note: ReactNode;
  last: ReactNode;
}) {
  const t = useTranslation('documents');
  const title = localizedText(section?.title ?? null, content.lang, 'en', '');
  const description = localizedText(section?.description ?? null, content.lang, 'en', '');
  const answers = answersOf(form);
  return (
    <EasyPage
      wide
      title={title || (total > 1 ? t('easyReview.sectionN', 'Section {n}', { n }) : t('easyReview.answers', 'The answers'))}
      above={total > 1 ? t('easyReview.section', 'Section {n} of {total}', { n, total }) : undefined}
    >
      {note}
      {n === 1 && notes.notes !== null && <p>{hint}</p>}
      <ContentDirection content={content} className="grid gap-4">
        {description !== '' && <p className="whitespace-pre-line">{description}</p>}
        <div className="grid gap-4">
          {(section?.fields ?? []).map((field) => {
            const files = field.field_type === 'file' ? form.files.filter((file) => file.field_key === field.field_key) : [];
            const question = localizedText(field.label, content.lang, 'en', field.field_key);
            const answer = (
              <dl key={field.field_key} className="grid content-start gap-1.5 rounded-card border border-border bg-card p-5 sm:p-6">
                <dt className="text-sm font-medium">{question}</dt>
                <dd className="min-w-0 font-semibold break-words whitespace-pre-line">
                  {files.length > 0 ? (
                    <span className="grid gap-3 pt-1 font-normal whitespace-normal">
                      {files.map((file) => (
                        <FileAnswer key={file.id} address={`${address}/${file.id}`} file={file} />
                      ))}
                    </span>
                  ) : (
                    <AnswerText form={form} content={content} fieldKey={field.field_key} value={answers[field.field_key]} />
                  )}
                </dd>
              </dl>
            );
            return notes.notes === null ? (
              answer
            ) : (
              <div key={field.field_key} className="grid gap-3 lg:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)] lg:gap-5">
                {answer}
                <NoteBeside field={field.field_key} question={question} state={notes} />
              </div>
            );
          })}
        </div>
      </ContentDirection>
      <EasyButtons>
        {n < total ? <EasyButton main label={t('easyReview.nextSection', 'Next section')} href={page(`read.${n + 1}`)} /> : last}
        <EasyButton icon="chevron-left" label={n > 1 ? t('easyReview.previousSection', 'Previous section') : t('easyReview.back', 'Back')} href={previous} />
      </EasyButtons>
    </EasyPage>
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
