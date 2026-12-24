'use client';

/**
 * The reviewers' opinions (WHIT-1864), for whoever asked: one note at a time,
 * to keep, edit or remove. What the reviewer wrote stays in the history.
 */
import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { Icon } from '@whity/ui/icon';
import { ContentDirection } from '@whity/ui/content-direction';
import { localizedText } from '@whity/ui/localized-text';
import { useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { useOverallWords, type RouteOpinionsState } from '@/components/documents/route-opinions';
import { useChangedSince } from '@/components/documents/route-where';
import { EasyButton, EasyButtons, EasyCard, EasyFailed, EasyLink, EasyLoading, EasyPage, EasyProblem, EasyText } from '@/components/easy/easy-parts';
import { api } from '@/lib/api/client';
import { REVIEWS_PATH } from '@/lib/guided-reviews';
import { saidBy } from './asking';
import { answersOf, readingSections } from './model';
import { PickOne } from './parts';
import { AnswerText, type Shared } from './reading';

type Opinion = components['schemas']['RouteOpinion'];
type Part = Opinion['parts'][number];
type Decision = NonNullable<Part['decision']>;
type Reading = Pick<Shared, 'form' | 'content' | 'page'>;

/** The server's own limit. */
const MAX_TEXT = 4000;

/** Every note that can still be decided about, one opinion after the other. */
function notesOf(opinions: RouteOpinionsState['data']): { opinion: Opinion; part: Part }[] {
  return (opinions?.opinions ?? []).filter((opinion) => opinion.can_decide).flatMap((opinion) => (opinion.parts ?? []).map((part) => ({ opinion, part })));
}

/** Each reviewer's answer in one line, once somebody answered. */
export function WhatTheyThink({ opinions, again }: { opinions: RouteOpinionsState['data']; again: string | null }) {
  const t = useTranslation('documents');
  const words = useOverallWords();
  const given = (opinions?.opinions ?? []).filter((opinion) => opinion.status === 'answered' && !opinion.used);
  if (given.length === 0) return null;
  return (
    <EasyCard>
      <h2 className="font-semibold">{t('easyReview.theyThink', 'What the reviewers think')}</h2>
      <ul className="grid gap-3">
        {given.map((opinion) => (
          <li key={opinion.id} className="grid">
            <bdi className="text-sm font-medium">{opinion.reviewer.name || t('record.person.former', 'A former member')}</bdi>
            <span>{opinion.overall ? words[opinion.overall] : t('easyReview.theyThink.wrote', 'Sent you a note')}</span>
          </li>
        ))}
      </ul>
      {again !== null && notesOf(opinions).length > 0 && <EasyLink href={again} label={t('easyReview.theyThink.again', 'Read their notes again')} />}
    </EasyCard>
  );
}

export function Opinions({ at, form, content, page, opinions }: Reading & { at: string; opinions: RouteOpinionsState }) {
  const t = useTranslation('documents');
  if (opinions.data === null) return opinions.failed ? <EasyFailed onRetry={() => void opinions.reload()} /> : <EasyLoading />;
  const notes = notesOf(opinions.data);
  if (notes.length === 0) {
    return (
      <EasyPage wide title={t('easyReview.opinions.none', 'No note needs you')}>
        <WhatTheyThink opinions={opinions.data} again={null} />
        <EasyButtons>
          <EasyButton main label={t('easyReview.whatNow', 'What should happen now?')} href={page('choose')} />
          <EasyButton label={t('easyReview.summary.read', 'Read the application')} href={page('read.1')} />
        </EasyButtons>
      </EasyPage>
    );
  }
  const asked = Number(at.split('.')[1] ?? 0);
  // Opened without a number: the first one that still needs them.
  const n = asked > 0 ? Math.min(asked, notes.length) : Math.max(1, notes.findIndex(({ part }) => part.decision === null) + 1);
  const { opinion, part } = notes[n - 1];
  return <OneNote key={`${opinion.id}.${part.part}`} n={n} total={notes.length} opinion={opinion} part={part} form={form} content={content} page={page} reload={opinions.reload} />;
}

function OneNote({ n, total, opinion, part, form, content, page, reload }: Reading & { n: number; total: number; opinion: Opinion; part: Part; reload: () => Promise<void> }) {
  const t = useTranslation('documents');
  const words = useOverallWords();
  const router = useRouter();
  const changedSince = useChangedSince();
  const [picked, setPicked] = useState<Decision | null>(null);
  const [typed, setTyped] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  // What stands now, until something else is chosen here.
  const decision = picked ?? part.decision;
  const text = typed ?? part.text ?? part.original;
  const title = localizedText(part.title, content.lang, 'en', '');
  const section = readingSections(form).find((one) => one.key !== null && one.key === part.part);
  const answers = answersOf(form);
  const next = n < total ? page(`opinions.${n + 1}`) : page('choose');

  async function save(chosen: Decision) {
    setBusy(true);
    setProblem(null);
    const failed = t('opinions.failed', 'That could not be saved. Try again.');
    try {
      const { response, error } = await api.POST('/api/v1/route-opinions/{id}/note', {
        params: { path: { id: opinion.id } },
        // What it was read as: if the other coordinator chose something since, that is shown first.
        body: { decision: chosen, text: chosen === 'edited' ? text.trim() : null, part: part.part, seen: opinion.state },
      });
      if (!response.ok) {
        const changed = changedSince(response.status, error);
        setProblem(changed ?? saidBy(error, failed));
        // Shows what the other one chose; the words typed here stay.
        if (changed !== null) setPicked(null);
      }
      await reload();
      if (response.ok) router.push(next);
    } catch {
      setProblem(failed);
    } finally {
      setBusy(false);
    }
  }

  function goOn() {
    if (decision === null) setProblem(t('easyReview.opinions.missing', 'Choose Keep, Edit or Remove.'));
    else if (decision === 'edited' && text.trim() === '') setProblem(t('easyReview.opinions.empty', 'Write your words, or choose Remove.'));
    else if (decision === part.decision && (decision !== 'edited' || text.trim() === part.text)) router.push(next);
    else void save(decision);
  }

  return (
    <EasyPage
      wide
      above={t('easyReview.opinions.count', 'Note {n} of {total} from the reviewers', { n, total })}
      title={title === '' ? t('easyReview.opinions.whole', 'A note about the application as a whole') : t('easyReview.opinions.about', 'A note about “{section}”', { section: title })}
    >
      <EasyCard>
        <div className="grid border-b border-border pb-3">
          <bdi className="font-semibold">{opinion.reviewer.name || t('record.person.former', 'A former member')}</bdi>
          {opinion.overall && <span className="text-sm">{t('easyReview.opinions.overall', 'Overall: {opinion}', { opinion: words[opinion.overall] })}</span>}
        </div>
        <p dir="auto" className="break-words whitespace-pre-line">{part.original}</p>
      </EasyCard>
      {section !== undefined && (
        <details className="group rounded-card border border-border bg-card">
          <summary className="flex min-h-14 cursor-pointer list-none items-center justify-between gap-3 rounded-card px-5 py-3 font-semibold outline-none focus-visible:ring-2 focus-visible:ring-ring [&::-webkit-details-marker]:hidden">
            {t('easyReview.opinions.application', 'What the application says')}
            <Icon name="chevron-down" size={24} className="group-open:rotate-180" />
          </summary>
          <ContentDirection content={content}>
            <dl className="grid gap-4 border-t border-border p-5">
              {section.fields.map((field) => (
                <div key={field.field_key} className="grid">
                  <dt className="text-sm font-medium">{localizedText(field.label, content.lang, 'en', field.field_key)}</dt>
                  <dd className="min-w-0 break-words whitespace-pre-line">
                    <AnswerText form={form} content={content} fieldKey={field.field_key} value={answers[field.field_key]} />
                  </dd>
                </div>
              ))}
            </dl>
          </ContentDirection>
        </details>
      )}
      <section className="grid gap-3">
        <h2 className="font-semibold">{t('easyReview.opinions.what', 'What do you want to do with this note?')}</h2>
        <PickOne<Decision>
          label={t('easyReview.opinions.what', 'What do you want to do with this note?')}
          value={decision}
          onChange={(value) => {
            setProblem(null);
            setPicked(value);
          }}
          options={[
            { value: 'kept', label: t('opinions.keep', 'Keep'), line: t('easyReview.opinions.keep', 'As it is written') },
            { value: 'edited', label: t('opinions.edit', 'Edit'), line: t('easyReview.opinions.edit', 'In your words') },
            { value: 'removed', label: t('opinions.remove', 'Remove'), line: t('easyReview.opinions.remove', 'Don’t use it') },
          ]}
        />
      </section>
      {decision === 'edited' && <EasyText label={t('easyReview.opinions.yours', 'Your words')} value={text} onChange={setTyped} maxLength={MAX_TEXT} />}
      <p>{t('easyReview.opinions.where', 'Notes you keep go to the applicant only if you send the application back. They never see the reviewer’s name.')}</p>
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
      <EasyButtons>
        <EasyButton main label={n < total ? t('easyReview.opinions.next', 'Next note') : t('easyReview.whatNow', 'What should happen now?')} loading={busy} disabled={busy} onClick={goOn} />
        <EasyButton icon="chevron-left" label={n > 1 ? t('easyReview.opinions.previous', 'Previous note') : t('easyReview.toList', 'Back to the list')} href={n > 1 ? page(`opinions.${n - 1}`) : REVIEWS_PATH} />
      </EasyButtons>
    </EasyPage>
  );
}
