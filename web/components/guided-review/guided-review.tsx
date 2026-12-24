'use client';

/**
 * The easy review pages (WHIT-1858): one application read section by section in
 * large text, with where it is over every page. They are the first page of a
 * route whose template has them on; "Show everything" opens the ordinary one,
 * on the same address with `whole=1`.
 *
 * Which page is open is in the address, so the browser's Back works.
 */
import type { ReactNode } from 'react';
import { usePathname, useSearchParams } from 'next/navigation';
import { ContentDirection } from '@whity/ui/content-direction';
import { contentLanguage, localizedText, type ContentLanguage } from '@whity/ui/localized-text';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { RouteWhereLine, useRouteWhere, useWhereText } from '@/components/documents/route-where';
import { useRouteOpinions } from '@/components/documents/route-opinions';
import { ReviewAnswer } from '@/components/forms/form-fill';
import type { Answer } from '@/components/forms/form-fields';
import { EasyButton, EasyButtons, EasyLink, EasyNote, EasyPage, WHOLE_PAGE } from '@/components/easy/easy-parts';
import { useCounted } from '@/lib/easy-words';
import { REVIEWS_PATH } from '@/lib/guided-reviews';
import { FileAnswer } from './file-answer';
import { WhereLine } from './line';
import { answersOf, arrival, lastSentBack, lineSteps, readingSections, type GuidedForm, type GuidedRoute, type GuidedView } from './model';

interface Props {
  view: GuidedView & { subject: { form: GuidedForm } };
  route: GuidedRoute;
  viewerId: number | null;
  version: number;
  onChanged: () => void;
}

export function GuidedReview({ view, route, viewerId, version, onChanged }: Props) {
  const t = useTranslation('documents');
  const arabic = useFormattingLocale() === 'ar';
  const pathname = usePathname() ?? '';
  const at = useSearchParams().get('at') ?? '';
  const opinions = useRouteOpinions(route, viewerId, version);
  const where = useRouteWhere(route.id, version);
  const { form } = view.subject;
  const content = contentLanguage(form.fields.map((field) => field.label), arabic ? 'ar' : 'en');
  const sections = readingSections(form);

  const nameOf = (id: number | null | undefined) => (id == null ? '' : view.people[String(id)] || t('record.person.former', 'A former member'));
  const formName = view.subject.title ?? t('subject.untitled', 'Request');
  const applicant = view.subject.author_profile_id != null ? nameOf(view.subject.author_profile_id) : '';
  const page = (to: string) => `${pathname}?at=${to}`;

  const mine = route.my_item ?? null;
  const came = arrival(route);
  const changed = mine !== null && came?.action === 'resubmitted' && route.changes.changes.length > 0;
  const read = /^read\.(\d+)$/.exec(at);
  const first = mine === null ? 'where' : changed ? 'changed' : 'read';
  const open = read ? 'read' : at === 'changed' && route.changes.changes.length > 0 ? 'changed' : first;
  const shared = { view, route, form, content, page, nameOf };

  let body: ReactNode;
  if (open === 'where') {
    body = <WhereItIs {...shared} where={where.data} onChanged={onChanged} />;
  } else if (open === 'changed') {
    body = <Changed {...shared} next={<Onward route={route} pathname={pathname} />} />;
  } else {
    const n = Math.min(Math.max(1, Number(read?.[1] ?? 1)), sections.length);
    body = (
      <Section
        key={n}
        {...shared}
        n={n}
        section={sections[n - 1]}
        total={sections.length}
        previous={n > 1 ? page(`read.${n - 1}`) : mine === null || changed ? pathname : REVIEWS_PATH}
        note={
          n === 1 && mine !== null && came?.action === 'returned' && came.note ? (
            <EasyNote icon="undo">
              <span className="font-semibold">{t('easyReview.returnedBy', 'Returned by {name}:', { name: nameOf(came.actor_profile_id) })}</span>{' '}
              <span dir="auto" className="whitespace-pre-line">{came.note}</span>
            </EasyNote>
          ) : null
        }
        last={mine === null ? null : <Onward route={route} pathname={pathname} />}
      />
    );
  }

  return (
    <div data-easy-sizes="" data-slot="guided-review" className="mx-auto grid w-full max-w-[53.75rem] gap-6">
      <WhereLine
        title={form.headline ?? formName}
        by={[applicant, form.headline ? formName : ''].filter(Boolean).join(arabic ? '، ' : ', ')}
        steps={lineSteps(view, route, viewerId, opinions.data, where.data)}
        viewerId={viewerId}
      />
      {mine?.on_behalf_of != null && (
        <EasyNote icon="user">{t('easyReview.standIn', '{name} is away, so this waits for you.', { name: mine.on_behalf_of })}</EasyNote>
      )}
      {body}
      <nav aria-label={t('easyReview.more', 'More')} className="flex flex-wrap gap-x-8 border-t border-border pt-2 text-base">
        <EasyLink href={REVIEWS_PATH} label={t('easyReview.toList', 'Back to the list')} />
        <EasyLink href={`${pathname}?${WHOLE_PAGE}`} label={t('easyReview.whole', 'Show everything')} />
      </nav>
    </div>
  );
}

interface Shared {
  view: GuidedView;
  route: GuidedRoute;
  form: GuidedForm;
  content: ContentLanguage;
  page: (to: string) => string;
  nameOf: (id: number | null | undefined) => string;
}

/** On to what happens with it, which is on the ordinary page for now. */
function Onward({ route, pathname }: { route: GuidedRoute; pathname: string }) {
  const t = useTranslation('documents');
  const decides = route.steps.find((step) => step.id === route.my_item?.step_id)?.decision === true;
  return <EasyButton main label={decides ? t('easyReview.toDecision', 'To the decision') : t('easyReview.whatNow', 'What should happen now?')} href={`${pathname}?${WHOLE_PAGE}`} />;
}

/** One of the form's own pages: each question with its answer. */
function Section({ route, form, content, page, n, total, section, previous, note, last }: Shared & { n: number; total: number; section: ReturnType<typeof readingSections>[number]; previous: string; note: ReactNode; last: ReactNode }) {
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
      <ContentDirection content={content} className="grid gap-4">
        {description !== '' && <p className="whitespace-pre-line">{description}</p>}
        <dl className="grid gap-4">
          {(section?.fields ?? []).map((field) => {
            const files = field.field_type === 'file' ? form.files.filter((file) => file.field_key === field.field_key) : [];
            return (
              <div key={field.field_key} className="grid gap-1.5 rounded-card border border-border bg-card p-5 sm:p-6">
                <dt className="text-sm font-medium">{localizedText(field.label, content.lang, 'en', field.field_key)}</dt>
                <dd className="min-w-0 font-semibold break-words whitespace-pre-line">
                  {files.length > 0 ? (
                    <span className="grid gap-3 pt-1 font-normal whitespace-normal">
                      {files.map((file) => (
                        <FileAnswer key={file.id} routeId={route.id} file={file} />
                      ))}
                    </span>
                  ) : (
                    <AnswerText form={form} content={content} fieldKey={field.field_key} value={answers[field.field_key]} />
                  )}
                </dd>
              </div>
            );
          })}
        </dl>
      </ContentDirection>
      <EasyButtons>
        {n < total ? <EasyButton main label={t('easyReview.nextSection', 'Next section')} href={page(`read.${n + 1}`)} /> : last}
        <EasyButton icon="chevron-left" label={n > 1 ? t('easyReview.previousSection', 'Previous section') : t('easyReview.back', 'Back')} href={previous} />
      </EasyButtons>
    </EasyPage>
  );
}

/** People and units by name; one that is gone is never its number. */
function AnswerText({ form, content, fieldKey, value }: { form: GuidedForm; content: ContentLanguage; fieldKey: string; value: Answer | undefined }) {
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

/** What the applicant changed after it was sent back: before and now. */
function Changed({ route, form, content, page, next }: Shared & { next: ReactNode }) {
  const t = useTranslation('documents');
  const counted = useCounted();
  const asked = lastSentBack(route);
  const { changes } = route.changes;
  const n = changes.length;
  return (
    <EasyPage wide title={t('easyReview.changed', 'What changed since you sent it back')}>
      <p>
        {counted(n, {
          one: t('easyReview.changed.one', '1 answer changed. The rest is as you read it.'),
          two: t('easyReview.changed.two', '2 answers changed. The rest is as you read it.'),
          few: t('easyReview.changed.few', '{n} answers changed. The rest is as you read it.', { n }),
          other: t('easyReview.changed.other', '{n} answers changed. The rest is as you read it.', { n }),
        })}
      </p>
      {asked !== null && (
        <section className="grid gap-1.5 rounded-card border border-border bg-card p-5 sm:p-6">
          <h2 className="text-sm font-medium">{t('easyReview.youAsked', 'What was asked for')}</h2>
          <p dir="auto" className="whitespace-pre-line">{asked.note}</p>
        </section>
      )}
      <ContentDirection content={content} className="grid gap-4">
        {changes.map((change) => {
          const field = form.fields.find((one) => one.field_key === change.key);
          const line = (value: unknown) => <AnswerText form={form} content={content} fieldKey={change.key} value={value as Answer | undefined} />;
          return (
            <section key={change.key} className="grid gap-4 rounded-card border border-border bg-card p-5 sm:p-6">
              <h2 className="font-semibold">{localizedText(field?.label ?? null, content.lang, 'en', change.key)}</h2>
              <dl className="grid gap-3.5">
                <div className="grid">
                  <dt className="text-sm font-medium">{t('easyReview.before', 'Before')}</dt>
                  <dd className="min-w-0 break-words whitespace-pre-line">{line(change.before)}</dd>
                </div>
                <div className="grid rounded-control bg-success-tint px-4 py-3.5">
                  <dt className="text-sm font-medium">{t('easyReview.now', 'Now')}</dt>
                  <dd className="min-w-0 font-semibold break-words whitespace-pre-line">{line(change.after)}</dd>
                </div>
              </dl>
            </section>
          );
        })}
      </ContentDirection>
      <EasyButtons>
        {next}
        <EasyButton label={t('easyReview.readAll', 'Read it all again')} href={page('read.1')} />
      </EasyButtons>
    </EasyPage>
  );
}

/** For somebody it is not waiting on: who has it, and taking it back while that is possible. */
function WhereItIs({ route, page, where, onChanged }: Shared & { where: ReturnType<typeof useRouteWhere>['data']; onChanged: () => void }) {
  const t = useTranslation('documents');
  const whereText = useWhereText();
  return (
    <EasyPage wide title={t('easyReview.notYours', 'This is not waiting for you')}>
      {where?.now != null && (where.take_back !== null || where.can_ask_return === true ? <RouteWhereLine routeId={route.id} where={where} steps={route.steps} onChanged={onChanged} /> : <p>{whereText(where.now)}</p>)}
      <EasyButtons>
        <EasyButton main label={t('easyReview.toList', 'Back to the list')} href={REVIEWS_PATH} />
        <EasyButton label={t('easyReview.readAgain', 'Read it again')} href={page('read.1')} />
      </EasyButtons>
    </EasyPage>
  );
}
