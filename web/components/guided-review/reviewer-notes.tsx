'use client';

/**
 * The reviewers' notes (WHIT-1864), under the answers they are about
 * (WHIT-2156): whoever asked sends each one on to the applicant, changes its
 * words or leaves it out. What the reviewer wrote stays in the history.
 */
import { useEffect, useRef, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { useOverallWords, type RouteOpinionsState } from '@/components/documents/route-opinions';
import { useChangedSince } from '@/components/documents/route-where';
import { EasyProblem, EasyText } from '@/components/easy/easy-parts';
import { api } from '@/lib/api/client';
import { cn } from '@/lib/utils';
import { FIELD_PART, type ReadingSection } from './model';
import { NOTE_CARD } from './notes';
import { useRoutingRefusal } from '@/components/documents/use-routing-refusal';

type Opinion = components['schemas']['RouteOpinion'];
type Part = Opinion['parts'][number];
type Decision = NonNullable<Part['decision']>;

/** The server's own limit. */
const MAX_TEXT = 4000;

export interface ReviewerNote {
  opinion: Opinion;
  part: Part;
  /** From 1, in the order of the form. */
  section: number;
  /** The question it is about, or null for a whole section or the whole application. */
  field: string | null;
}

/** Every note that can still be decided about, in the order of the form: a whole section's before its questions, and the whole application's first. */
export function reviewerNotes(sections: ReadingSection[], opinions: RouteOpinionsState['data']): ReviewerNote[] {
  const at = (part: string | null): [number, number, string | null] => {
    const field = part?.startsWith(FIELD_PART) ? part.slice(FIELD_PART.length) : null;
    for (const [i, section] of sections.entries()) {
      if (field !== null) {
        const place = section.fields.findIndex((one) => one.field_key === field);
        if (place >= 0) return [i + 1, place + 1, field];
      } else if (part && section.key === part) return [i + 1, 0, null];
    }
    // The whole application, or a question that is no longer asked.
    return [1, 0, null];
  };
  return (opinions?.opinions ?? [])
    .filter((opinion) => opinion.can_decide)
    .flatMap((opinion) => (opinion.parts ?? []).map((part) => ({ opinion, part, place: at(part.part) })))
    .sort((a, b) => a.place[0] - b.place[0] || a.place[1] - b.place[1] || a.opinion.id - b.opinion.id)
    .map(({ opinion, part, place }) => ({ opinion, part, section: place[0], field: place[2] }));
}

/** "Rana Haddad answered: it needs changes." for each reviewer who answered since it last went back. */
export function useAnsweredLine(): (opinions: RouteOpinionsState['data']) => string {
  const t = useTranslation('documents');
  const words = useOverallWords();
  return (opinions) =>
    (opinions?.opinions ?? [])
      .filter((opinion) => opinion.status === 'answered' && !opinion.used)
      .map((opinion) => {
        const name = opinion.reviewer.name || t('record.person.former', 'A former member');
        return opinion.overall === null
          ? t('easyReview.answered.wrote', '{name} answered.', { name })
          : t('easyReview.answered', '{name} answered: {opinion}.', { name, opinion: words[opinion.overall] });
      })
      .join(' ');
}

export function ReviewerNoteCard({ note, n, total, current, about, reload }: { note: ReviewerNote; n: number; total: number; current: boolean; /** What it is about, when it doesn't stand under an answer. */ about: string | null; reload: () => Promise<void> }) {
  const t = useTranslation('documents');
  const whyRefused = useRoutingRefusal();
  // The page's own words, under an answer in the application's language.
  const language = useFormattingLocale() === 'ar' ? 'ar' : 'en';
  const changedSince = useChangedSince();
  const { opinion, part } = note;
  const box = useRef<HTMLElement>(null);
  // Null: the choice that stands. Otherwise what is open here.
  const [open, setOpen] = useState<'choices' | 'words' | null>(null);
  const [typed, setTyped] = useState<string | null>(null);
  const [busy, setBusy] = useState<Decision | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const text = typed ?? part.text ?? part.original;
  const name = opinion.reviewer.name || t('record.person.former', 'A former member');

  useEffect(() => {
    if (!current) return undefined;
    // After the page took its own focus and went to its top.
    const frame = requestAnimationFrame(() => {
      // Somebody already writing here keeps their place.
      if (box.current?.contains(document.activeElement)) return;
      box.current?.focus({ preventScroll: true });
      box.current?.scrollIntoView?.({ block: 'center' });
    });
    return () => cancelAnimationFrame(frame);
  }, [current]);

  async function save(chosen: Decision) {
    if (chosen === 'edited' && text.trim() === '') {
      setProblem(t('easyReview.opinions.empty', 'Write your words, or choose “Leave it out”.'));
      return;
    }
    setBusy(chosen);
    setProblem(null);
    const failed = t('opinions.failed', 'That could not be saved. Try again.');
    try {
      const { response, error } = await api.POST('/api/v1/route-opinions/{id}/note', {
        params: { path: { id: opinion.id } },
        // What it was read as: if the other coordinator chose something since, that is shown first.
        body: { decision: chosen, text: chosen === 'edited' ? text.trim() : null, part: part.part, seen: opinion.state },
      });
      if (!response.ok) setProblem(changedSince(response.status, error) ?? whyRefused(error, failed));
      await reload();
      if (response.ok) {
        setOpen(null);
        setTyped(null);
      }
    } catch {
      setProblem(failed);
    } finally {
      setBusy(null);
    }
  }

  const choosing = open === 'choices' || (open === null && part.decision === null);
  const choice = (chosen: Decision, icon: 'check' | 'close', label: string) => (
    <Button variant="outline" className="text-base" icon={icon} loading={busy === chosen} disabled={busy !== null} onClick={() => void save(chosen)}>
      {label}
    </Button>
  );
  return (
    <section
      ref={box}
      tabIndex={-1}
      lang={language}
      dir={language === 'ar' ? 'rtl' : 'ltr'}
      aria-label={t('easyReview.note.by', 'Note from {name}', { name })}
      aria-current={current ? 'true' : undefined}
      data-slot="reviewer-note"
      className={cn(NOTE_CARD, 'scroll-my-24 outline-none', current && 'ring-3 ring-warning')}
    >
      {current && <p className="text-sm">{t('easyReview.note.count', 'Note {n} of {total}', { n, total })}</p>}
      {about !== null && <p dir="auto" className="text-sm font-medium break-words">{about}</p>}
      <p className="font-semibold">
        <bdi>{name}</bdi>
      </p>
      {open === 'words' ? (
        <>
          <EasyText label={t('easyReview.opinions.yours', 'Your words')} value={text} onChange={setTyped} maxLength={MAX_TEXT} rows={3} />
          <div className="flex flex-wrap gap-3">
            {choice('edited', 'check', t('easyReview.note.saveWords', 'Save and send to the applicant'))}
            <Button variant="outline" className="text-base" disabled={busy !== null} onClick={() => (setOpen(null), setTyped(null), setProblem(null))}>
              {t('subject.cancel', 'Cancel')}
            </Button>
          </div>
        </>
      ) : (
        <p dir="auto" className="break-words whitespace-pre-line">{part.text ?? part.original}</p>
      )}
      {choosing && (
        <div className="flex flex-wrap gap-3">
          {choice('kept', 'check', t('easyReview.note.send', 'Send to the applicant'))}
          <Button variant="outline" className="text-base" icon="edit" disabled={busy !== null} onClick={() => setOpen('words')}>
            {t('easyReview.note.change', 'Change the words')}
          </Button>
          {choice('removed', 'close', t('easyReview.note.leave', 'Leave it out'))}
        </div>
      )}
      {open === null && part.decision !== null && (
        <p role="status" className="flex flex-wrap items-center gap-x-4 gap-y-1">
          <span className={cn('flex items-center gap-2 font-semibold', part.decision !== 'removed' && 'text-success-text')}>
            <Icon name={part.decision === 'removed' ? 'close' : 'check'} size={20} />
            {part.decision === 'removed' ? t('easyReview.settled.left', 'Left out') : t('easyReview.note.goes', 'Goes to the applicant')}
          </span>
          <button type="button" className="min-h-12 rounded-control font-medium text-link underline underline-offset-4 outline-none focus-visible:ring-2 focus-visible:ring-ring" onClick={() => setOpen('choices')}>
            {t('easyReview.note.other', 'Choose something else')}
          </button>
        </p>
      )}
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
    </section>
  );
}
