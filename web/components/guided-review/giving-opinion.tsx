'use client';

/**
 * Giving an opinion on the easy pages (WHIT-1864), for somebody who was asked:
 * read the application with their notes under the answers, then say what they
 * think on one page and send it (WHIT-2156). They are not told who applied.
 */
import { useState, type ReactNode } from 'react';
import { usePathname, useSearchParams } from 'next/navigation';
import { contentLanguage, localizedText } from '@whity/ui/localized-text';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { useOverallWords, type MyOpinion } from '@/components/documents/route-opinions';
import { useChangedSince } from '@/components/documents/route-where';
import { EasyButton, EasyCard, EasyLink, EasyNote, EasyPage, EasyProblem, EasyText, WHOLE_PAGE } from '@/components/easy/easy-parts';
import { api } from '@/lib/api/client';
import { useCounted } from '@/lib/easy-words';
import { REVIEWS_PATH } from '@/lib/guided-reviews';
import { onlyPraise } from '@/lib/only-praise';
import { ReviewHead } from './head';
import { FIELD_PART, numbered, readingSections, type GuidedForm, type GuidedView } from './model';
import { NOTE_CARD, useReviewNotes } from './notes';
import { OnPaper } from './papers';
import { Buttons, PickOne, SentPage } from './parts';
import { Section } from './reading';
import { ReadingBar, SectionNumbers } from './sections';
import { useNotesCounted } from '@/lib/notes-counted';
import { useRoutingRefusal } from '@/components/documents/use-routing-refusal';

type Overall = NonNullable<MyOpinion['overall']>;

/** The server's own limit, and its key for the application as a whole. */
const MAX_TEXT = 4000;
const WHOLE = '';

interface Written {
  part: string;
  title: string;
  text: string;
}

export function GivingOpinion({ view, opinion, onChanged }: { view: GuidedView & { subject: { form: GuidedForm } }; opinion: MyOpinion; onChanged: () => void }) {
  const t = useTranslation('documents');
  const arabic = useFormattingLocale() === 'ar';
  const { date } = useDateDisplay();
  const pathname = usePathname() ?? '';
  const at = useSearchParams().get('at') ?? '';
  // Kept over the pages that ask for it and show it.
  const [overall, setOverall] = useState<Overall | null>(null);
  const [more, setMore] = useState('');
  const sent = opinion.status !== 'waiting';
  const notes = useReviewNotes(opinion.route_id, !sent);
  const words = useOverallWords();
  const notesCounted = useNotesCounted();
  const { form } = view.subject;
  const content = contentLanguage(form.fields.map((field) => field.label), arabic ? 'ar' : 'en');
  const sections = readingSections(form);
  const asker = opinion.requested_by || t('opinions.mine.somebody', 'The person handling this');
  const due = date(opinion.due_at);
  const page = (to: string) => `${pathname}?at=${to}`;
  const formName = localizedText(view.subject.names ?? null, arabic ? 'ar' : 'en', 'en', '') || (view.subject.title ?? t('subject.untitled', 'Request'));
  const whole = t('easyReview.asWhole', 'The application as a whole');

  // Each note with the question it is about, in the order of the form.
  const written: Written[] = sections.flatMap((section) =>
    section.fields.flatMap((field) => {
      const text = notes.notes?.[field.field_key]?.trim() ?? '';
      return text === '' ? [] : [{ part: `${FIELD_PART}${field.field_key}`, title: localizedText(field.label, content.lang, 'en', field.field_key), text }];
    }),
  );
  const read = /^read\.(\d+)$/.exec(at);
  const open = sent ? (read === null ? 'sent' : 'read') : at === 'think' ? 'think' : 'read';
  const asked = due === null ? t('easyReview.state.giveOpinion', '{name} asks for your opinion', { name: asker }) : t('easyReview.state.giveOpinionBy', '{name} asks for your opinion by {date}', { name: asker, date: due });

  let body: ReactNode;
  let bar: ReactNode = null;
  if (open === 'sent') {
    body = (
      <SentPage key="sent" routeId={opinion.route_id} title={t('easyReview.opinion.sentTo', 'Your opinion was sent to {who}', { who: asker })} line={t('easyReview.opinion.sent', 'Thank you. Nothing more is needed from you.')}>
        <EasyButton label={t('easyReview.readAgain', 'Read it again')} href={page('read.1')} />
      </SentPage>
    );
  } else if (open === 'think') {
    body = (
      <Think
        key="think"
        opinion={opinion}
        asker={asker}
        overall={overall}
        onOverall={setOverall}
        written={written}
        more={more}
        onMore={setMore}
        saved={notes.settled}
        version={view.subject.version ?? null}
        last={page('read.1')}
        onDone={onChanged}
      />
    );
  } else {
    const n = Math.min(Math.max(1, Number(read?.[1] ?? 1)), sections.length);
    const counts = sections.map((section) => section.fields.filter((field) => (notes.notes?.[field.field_key] ?? '').trim() !== '').length);
    const only = t('easyReview.note.onlyFor', 'Only {name} reads it, after you send it.', { name: asker });
    body = (
      <>
        <SectionNumbers sections={sections} n={n} counts={counts} content={content} page={page} />
        <Section
          key={n}
          files={`/api/v1/routes/${opinion.route_id}/files`}
          form={form}
          content={content}
          n={n}
          total={sections.length}
          section={sections[n - 1]}
          remarks={
            sent
              ? null
              : { routeId: opinion.route_id, notes, words: { saved: t('easyReview.note.savedFor', 'Saved. Only {name} reads it, after you send it.', { name: asker }), before: only }, reviewers: [], current: null, reload: async () => {}, questions: null }
          }
          note={
            n === 1 && !sent && opinion.message !== null ? (
              <EasyNote icon="comment">
                <span className="font-semibold">{asker}:</span>{' '}
                <span dir="auto" className="break-words whitespace-pre-line">{opinion.message}</span>
              </EasyNote>
            ) : null
          }
        />
      </>
    );
    const think = { label: t('easyReview.giveOpinion', 'Give your opinion'), href: page('think') };
    const after = n < sections.length ? { label: t('easyReview.nextSection', 'Next section'), href: page(`read.${n + 1}`) } : null;
    bar = (
      <ReadingBar
        back={n > 1 ? { label: t('easyReview.previousSection', 'Previous section'), href: page(`read.${n - 1}`), icon: 'chevron-left', wide: !sent } : { label: t('easyReview.back', 'Back'), href: sent ? pathname : REVIEWS_PATH, icon: 'chevron-left', wide: !sent }}
        count={sent || written.length === 0 ? null : t('easyReview.notes.written', '{notes} written', { notes: notesCounted(written.length) })}
        main={after ?? (sent ? null : think)}
        other={after === null || sent ? null : think}
      />
    );
  }

  return (
    // One block, not a grid: the bar stays in view for as long as all of this is.
    <div data-easy-sizes="" data-slot="giving-opinion" className="mx-auto w-full max-w-[53.75rem]">
      <div className="grid gap-6">
        <ReviewHead title={form.headline ?? formName} by={form.headline ? formName : ''} now={sent ? null : asked} />
        {body}
        {open === 'sent' && (
          <section className="grid gap-2">
            <h2 className="font-semibold">{t('easyReview.opinion.yours', 'What you sent')}</h2>
            <EasyCard>
              {opinion.overall !== null && <p className="font-semibold">{words[opinion.overall]}</p>}
              <TheirNotes written={opinion.parts.map((part) => ({ part: part.part ?? WHOLE, title: localizedText(part.title, content.lang, 'en', part.part === WHOLE ? whole : ''), text: part.text }))} />
            </EasyCard>
          </section>
        )}
        <nav aria-label={t('easyReview.more', 'More')} className="flex flex-wrap gap-x-8 border-t border-border pt-2 text-base">
          <EasyLink href={REVIEWS_PATH} label={t('easyReview.toList', 'Back to the list')} />
          <EasyLink href={`${pathname}?${WHOLE_PAGE}`} label={t('easyReview.whole', 'Show everything')} />
          {!sent && <OnPaper routeId={opinion.route_id} />}
        </nav>
      </div>
      {bar}
    </div>
  );
}

/** Asked once, and no longer (WHIT-1871): what the button in their email opens then. */
export function OpinionEnded({ how, whole }: { how: 'cancelled' | 'moved_on'; whole: boolean }) {
  const t = useTranslation('documents');
  const pathname = usePathname() ?? '';
  return (
    <div data-easy-sizes="" data-slot="opinion-ended" className="mx-auto grid w-full max-w-[53.75rem] gap-6">
      <EasyPage title={how === 'cancelled' ? t('easyReview.opinionEnded.takenBack', 'This request was taken back') : t('easyReview.opinionEnded', 'Your opinion is no longer needed')}>
        <p>
          {how === 'cancelled'
            ? t('easyReview.opinionEnded.takenBackLine', 'Your opinion is no longer needed. There is nothing you need to do.')
            : t('easyReview.opinionEnded.line', 'The application went on without it. There is nothing you need to do.')}
        </p>
        <Buttons>
          <EasyButton main label={t('easyReview.toList', 'Back to the list')} href={REVIEWS_PATH} />
        </Buttons>
      </EasyPage>
      {whole && (
        <nav aria-label={t('easyReview.more', 'More')} className="border-t border-border pt-2 text-base">
          <EasyLink href={`${pathname}?${WHOLE_PAGE}`} label={t('easyReview.whole', 'Show everything')} />
        </nav>
      )}
    </div>
  );
}

/** Each note under what it is about. */
function TheirNotes({ written }: { written: Written[] }) {
  const t = useTranslation('documents');
  if (written.length === 0) return <p>{t('easyReview.opinion.noNotes', 'No notes.')}</p>;
  return (
    <ul className="grid gap-3">
      {written.map((one, i) => {
        const [number, about] = numbered(one.title);
        return (
          <li key={`${one.part}.${i}`} className="grid gap-0.5">
            {one.title !== '' && (
              <span dir="auto" className="text-sm font-medium break-words">
                {number !== '' && <span className="text-link">{number}</span>} {about}
              </span>
            )}
            <span dir="auto" className="break-words whitespace-pre-line">{one.text}</span>
          </li>
        );
      })}
    </ul>
  );
}

interface ThinkProps {
  opinion: MyOpinion;
  asker: string;
  overall: Overall | null;
  onOverall: (overall: Overall) => void;
  written: Written[];
  /** About the application as a whole. */
  more: string;
  onMore: (text: string) => void;
  saved: () => Promise<void>;
  version: number | null;
  last: string;
  onDone: () => void;
}

/** What they think, what goes with it, and sending it: one page. */
function Think({ opinion, asker, overall, onOverall, written: all, more, onMore, saved, version, last, onDone }: ThinkProps) {
  const t = useTranslation('documents');
  const whyRefused = useRoutingRefusal();
  const counted = useCounted();
  const words = useOverallWords();
  const changedSince = useChangedSince();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  // Chose that nothing has to change, and wrote notes: asked once which it is.
  const [asks, setAsks] = useState(false);
  // "Good" under an answer says what the choice says, so it isn't a note.
  const written = all.filter((one) => !onlyPraise(one.text));
  const praised = all.length > written.length;
  const extra = onlyPraise(more) ? '' : more.trim();
  const n = written.length;

  async function send(chosen: Overall | null = overall, sure = false) {
    if (chosen === null) {
      setProblem(t('easyReview.think.missing', 'Choose one first.'));
      return;
    }
    if (chosen !== 'good' && n === 0 && extra === '') {
      setProblem(t('easyReview.write.missing', 'Say what or why in a few words.'));
      return;
    }
    if (chosen === 'good' && !sure && (n > 0 || extra !== '')) {
      setProblem(null);
      setAsks(true);
      return;
    }
    setBusy(true);
    setProblem(null);
    const failed = t('easyReview.check.failed', 'It was not sent. Try again.');
    try {
      await saved();
      const parts = [...written.map(({ part, text }) => ({ part, text })), ...(extra === '' ? [] : [{ part: WHOLE, text: extra }])];
      const { response, error } = await api.POST('/api/v1/route-opinions/{id}/answer', {
        params: { path: { id: opinion.id } },
        // The version they read: if the applicant changed it since, they look at it first.
        body: { overall: chosen, parts, ...(version === null ? {} : { seen_version: version }) },
      });
      if (!response.ok) setProblem(changedSince(response.status, error) ?? whyRefused(error, failed));
      // Sent, or somebody was first: either way it is read again.
      onDone();
    } catch {
      setProblem(failed);
    } finally {
      setBusy(false);
    }
  }

  return (
    <EasyPage wide title={t('easyReview.think', 'What do you think?')}>
      <PickOne<Overall>
        label={t('opinions.mine.label', 'Your opinion')}
        value={overall}
        onChange={(chosen) => {
          setProblem(null);
          setAsks(false);
          onOverall(chosen);
        }}
        options={[
          { value: 'good', label: words.good, line: t('easyReview.think.good', 'It can go ahead as it is') },
          { value: 'changes', label: words.changes, line: n > 0 ? t('easyReview.think.changes', 'Your notes say what') : t('easyReview.think.changesBelow', 'Say what below') },
          { value: 'against', label: words.against, line: t('easyReview.think.against', 'Say why below') },
        ]}
      />
      {n > 0 && (
        <section className={NOTE_CARD}>
          <h2 className="font-semibold">
            {counted(n, {
              one: t('easyReview.think.with.one', 'Your note goes with it'),
              two: t('easyReview.think.with.two', 'Your 2 notes go with it'),
              few: t('easyReview.think.with.few', 'Your {n} notes go with it', { n }),
              other: t('easyReview.think.with.other', 'Your {n} notes go with it', { n }),
            })}
          </h2>
          <TheirNotes written={written} />
        </section>
      )}
      {praised && <p>{t('easyReview.think.praise', 'A note that only says “Good” is not sent as a note. Your choice above says it.')}</p>}
      <EasyText label={t('easyReview.back.else', 'Anything else?')} hint={t('easyReview.mayBeEmpty', 'You can leave it empty.')} value={more} onChange={onMore} maxLength={MAX_TEXT} />
      <p>{t('easyReview.think.who', 'Only {name} reads this. The applicant does not see your name. You send it once.', { name: asker })}</p>
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
      {asks && (
        <section role="group" aria-label={t('easyReview.think.sure', 'Does the applicant have to change something?')} className={NOTE_CARD}>
          <p className="font-semibold">{t('easyReview.think.sure', 'Does the applicant have to change something?')}</p>
          <p>{t('easyReview.think.sure.line', 'You chose “{choice}”, and you also wrote something.', { choice: words.good })}</p>
          <Buttons>
            <EasyButton
              label={t('easyReview.think.sure.yes', 'Yes, it needs changes')}
              disabled={busy}
              onClick={() => {
                setAsks(false);
                onOverall('changes');
                void send('changes');
              }}
            />
            <EasyButton label={t('easyReview.think.sure.no', 'No, send it as it is')} disabled={busy} onClick={() => void send('good', true)} />
          </Buttons>
        </section>
      )}
      <Buttons>
        <EasyButton main icon="send" label={t('where.send', 'Send to {who}', { who: asker })} loading={busy} disabled={busy} onClick={() => void send()} />
        <EasyButton icon="chevron-left" label={t('easyReview.toApplication', 'Back to the application')} href={last} />
      </Buttons>
    </EasyPage>
  );
}
