'use client';

/**
 * Giving an opinion on the easy pages (WHIT-1864), for somebody who was asked:
 * read the application, say what they think in one word, write a few words by
 * section, and see exactly what is sent. They are not told who applied.
 */
import { useState, type ReactNode } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { contentLanguage, localizedText, type ContentLanguage } from '@whity/ui/localized-text';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { useOverallWords, type MyOpinion } from '@/components/documents/route-opinions';
import { useChangedSince } from '@/components/documents/route-where';
import { EasyButton, EasyButtons, EasyCard, EasyLink, EasyNote, EasyPage, EasyProblem, EasyText, WHOLE_PAGE } from '@/components/easy/easy-parts';
import { api } from '@/lib/api/client';
import { REVIEWS_PATH } from '@/lib/guided-reviews';
import { saidBy } from './asking';
import { readingSections, type GuidedForm, type GuidedView, type ReadingSection } from './model';
import { useReviewNotes } from './notes';
import { Fact, PickOne, SentPage } from './parts';
import { Section } from './reading';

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
  const [typed, setTyped] = useState<Record<string, string>>({});
  const sent = opinion.status !== 'waiting';
  const notes = useReviewNotes(opinion.route_id, !sent);
  const words = useOverallWords();
  const { form } = view.subject;
  const content = contentLanguage(form.fields.map((field) => field.label), arabic ? 'ar' : 'en');
  const sections = readingSections(form);
  const asker = opinion.requested_by || t('opinions.mine.somebody', 'The person handling this');
  const due = date(opinion.due_at);
  const page = (to: string) => `${pathname}?at=${to}`;
  const formName = localizedText(view.subject.names ?? null, arabic ? 'ar' : 'en', 'en', '') || (view.subject.title ?? t('subject.untitled', 'Request'));
  const whole = t('easyReview.asWhole', 'The application as a whole');

  const boxes = boxesOf(sections, notes.notes ?? {}, content, whole).map((box) => ({ ...box, text: typed[box.part] ?? box.text }));
  const written = boxes.map((box) => ({ ...box, text: box.text.trim() })).filter((box) => box.text !== '');
  const enough = overall === 'good' || written.length > 0;
  const read = /^read\.(\d+)$/.exec(at);
  // Opened again after a reload: what they think comes first.
  const open = sent
    ? (read === null ? 'sent' : 'read')
    : !['think', 'write', 'opcheck'].includes(at) ? 'read'
    : overall === null || at === 'think' ? 'think'
    : at === 'opcheck' && enough ? 'opcheck'
    : 'write';

  let body: ReactNode;
  if (open === 'sent') {
    body = (
      <SentPage key="sent" routeId={opinion.route_id} title={t('easyReview.opinion.sentTo', 'Your opinion was sent to {who}', { who: asker })} line={t('easyReview.opinion.sent', 'Thank you. Nothing more is needed from you.')}>
        <EasyButton label={t('easyReview.readAgain', 'Read it again')} href={page('read.1')} />
      </SentPage>
    );
  } else if (open === 'think') {
    body = <Think key="think" asker={asker} message={opinion.message} overall={overall} onOverall={setOverall} page={page} last={page(`read.${sections.length}`)} />;
  } else if (open === 'write' && overall !== null) {
    body = <Write key="write" overall={overall} boxes={boxes} enough={enough} onText={(part, text) => setTyped((now) => ({ ...now, [part]: text }))} page={page} />;
  } else if (open === 'opcheck' && overall !== null) {
    body = <OpinionCheck key="opcheck" opinion={opinion} asker={asker} overall={overall} written={written} version={view.subject.version ?? null} page={page} onDone={onChanged} />;
  } else {
    const n = Math.min(Math.max(1, Number(read?.[1] ?? 1)), sections.length);
    body = (
      <Section
        key={n}
        files={`/api/v1/routes/${opinion.route_id}/files`}
        form={form}
        content={content}
        page={page}
        n={n}
        total={sections.length}
        section={sections[n - 1]}
        previous={n > 1 ? page(`read.${n - 1}`) : sent ? pathname : REVIEWS_PATH}
        notes={notes}
        hint={t('easyReview.note.hintFor', 'Write a note beside any answer. Only {name} reads your notes, once you send them.', { name: asker })}
        note={
          n === 1 && !sent ? (
            <EasyNote icon="comment">
              <span className="font-semibold">
                {due === null ? t('easyReview.state.giveOpinion', '{name} asks for your opinion', { name: asker }) : t('easyReview.state.giveOpinionBy', '{name} asks for your opinion by {date}', { name: asker, date: due })}
              </span>
              {opinion.message !== null && (
                <span dir="auto" className="mt-1 block break-words whitespace-pre-line">{opinion.message}</span>
              )}
            </EasyNote>
          ) : null
        }
        last={sent ? null : <EasyButton main label={t('easyReview.think', 'What do you think?')} href={page('think')} />}
      />
    );
  }

  return (
    <div data-easy-sizes="" data-slot="giving-opinion" className="mx-auto grid w-full max-w-[53.75rem] gap-6">
      <header className="grid border-b border-border pb-5 text-base text-foreground">
        <span className="font-semibold break-words">
          <bdi>{form.headline ?? formName}</bdi>
        </span>
        {form.headline && <span className="text-sm">{formName}</span>}
      </header>
      {body}
      {open === 'sent' && (
        <section className="grid gap-2">
          <h2 className="font-semibold">{t('easyReview.opinion.yours', 'What you sent')}</h2>
          <TheirWords
            overall={opinion.overall === null ? null : words[opinion.overall]}
            written={opinion.parts.map((part) => ({ part: part.part ?? WHOLE, title: localizedText(part.title, content.lang, 'en', part.part === WHOLE ? whole : ''), text: part.text }))}
          />
        </section>
      )}
      <nav aria-label={t('easyReview.more', 'More')} className="flex flex-wrap gap-x-8 border-t border-border pt-2 text-base">
        <EasyLink href={REVIEWS_PATH} label={t('easyReview.toList', 'Back to the list')} />
        <EasyLink href={`${pathname}?${WHOLE_PAGE}`} label={t('easyReview.whole', 'Show everything')} />
      </nav>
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
        <EasyButtons>
          <EasyButton main label={t('easyReview.toList', 'Back to the list')} href={REVIEWS_PATH} />
        </EasyButtons>
      </EasyPage>
      {whole && (
        <nav aria-label={t('easyReview.more', 'More')} className="border-t border-border pt-2 text-base">
          <EasyLink href={`${pathname}?${WHOLE_PAGE}`} label={t('easyReview.whole', 'Show everything')} />
        </nav>
      )}
    </div>
  );
}

/** A box for each section and one for the whole application, with the notes made while reading already in them. */
function boxesOf(sections: ReadingSection[], notes: Record<string, string>, content: ContentLanguage, whole: string): Written[] {
  const boxes = new Map<string, Written>();
  for (const section of sections) {
    const part = section.key ?? WHOLE;
    const text = section.fields.map((field) => notes[field.field_key]?.trim()).filter(Boolean).join('\n');
    boxes.set(part, {
      part,
      title: part === WHOLE ? whole : localizedText(section.title, content.lang, 'en', whole),
      text: [boxes.get(part)?.text, text].filter(Boolean).join('\n'),
    });
  }
  const last = boxes.get(WHOLE) ?? { part: WHOLE, title: whole, text: '' };
  boxes.delete(WHOLE);
  return [...boxes.values(), last];
}

function Think({ asker, message, overall, onOverall, page, last }: { asker: string; message: string | null; overall: Overall | null; onOverall: (overall: Overall) => void; page: (to: string) => string; last: string }) {
  const t = useTranslation('documents');
  const words = useOverallWords();
  const router = useRouter();
  const [missing, setMissing] = useState(false);
  return (
    <EasyPage wide title={t('easyReview.think', 'What do you think?')}>
      {message !== null && (
        <EasyNote icon="comment">
          <span className="font-semibold">{asker}:</span>{' '}
          <span dir="auto" className="break-words whitespace-pre-line">{message}</span>
        </EasyNote>
      )}
      <PickOne<Overall>
        stacked
        label={t('opinions.mine.label', 'Your opinion')}
        value={overall}
        onChange={onOverall}
        options={[
          { value: 'good', label: words.good, line: t('easyReview.think.good', 'Nothing has to change') },
          { value: 'changes', label: words.changes, line: t('easyReview.think.changes', 'You say what on the next page') },
          { value: 'against', label: words.against, line: t('easyReview.think.against', 'You say why on the next page') },
        ]}
      />
      <p>{t('easyReview.think.advice', 'This is advice to {name}. It doesn’t approve or refuse anything.', { name: asker })}</p>
      {missing && overall === null && <EasyProblem>{t('easyReview.think.missing', 'Choose one first.')}</EasyProblem>}
      <EasyButtons>
        <EasyButton main label={t('easyReview.continue', 'Continue')} onClick={() => (overall === null ? setMissing(true) : router.push(page('write')))} />
        <EasyButton icon="chevron-left" label={t('easyReview.toApplication', 'Back to the application')} href={last} />
      </EasyButtons>
    </EasyPage>
  );
}

function Write({ overall, boxes, enough, onText, page }: { overall: Overall; boxes: Written[]; enough: boolean; onText: (part: string, text: string) => void; page: (to: string) => string }) {
  const t = useTranslation('documents');
  const router = useRouter();
  const [missing, setMissing] = useState(false);
  return (
    <EasyPage wide title={t('easyReview.write', 'What would you like to say?')}>
      <p>
        {overall === 'good'
          ? t('easyReview.write.optional', 'Your notes are already here. You can also leave everything empty.')
          : t('easyReview.write.line', 'Your notes are already here. Write only where you have something to say.')}
      </p>
      {boxes.map((box) => (
        <EasyText key={box.part} label={box.title} value={box.text} onChange={(text) => onText(box.part, text)} maxLength={MAX_TEXT} />
      ))}
      {missing && !enough && <EasyProblem>{t('easyReview.write.missing', 'Say what or why in a few words.')}</EasyProblem>}
      <EasyButtons>
        <EasyButton main label={t('easyReview.final.check', 'Check before sending')} onClick={() => (enough ? router.push(page('opcheck')) : setMissing(true))} />
        <EasyButton icon="chevron-left" label={t('easyReview.write.back', 'Back to your opinion')} href={page('think')} />
      </EasyButtons>
    </EasyPage>
  );
}

/** Exactly what is sent, or was. */
function TheirWords({ overall, written }: { overall: string | null; written: Written[] }) {
  const t = useTranslation('documents');
  return (
    <EasyCard>
      {overall !== null && <p className="font-semibold">{overall}</p>}
      {written.length === 0 && <p>{t('easyReview.opinion.noNotes', 'No notes.')}</p>}
      {written.map((one) => (
        <div key={one.part} className="grid">
          {one.title !== '' && <p dir="auto" className="text-sm font-medium">{one.title}</p>}
          <p dir="auto" className="break-words whitespace-pre-line">{one.text}</p>
        </div>
      ))}
    </EasyCard>
  );
}

interface CheckProps {
  opinion: MyOpinion;
  asker: string;
  overall: Overall;
  written: Written[];
  version: number | null;
  page: (to: string) => string;
  onDone: () => void;
}

function OpinionCheck({ opinion, asker, overall, written, version, page, onDone }: CheckProps) {
  const t = useTranslation('documents');
  const words = useOverallWords();
  const changedSince = useChangedSince();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  async function send() {
    setBusy(true);
    setProblem(null);
    const failed = t('easyReview.check.failed', 'It was not sent. Try again.');
    try {
      const { response, error } = await api.POST('/api/v1/route-opinions/{id}/answer', {
        params: { path: { id: opinion.id } },
        // The version they read: if the applicant changed it since, they look at it first.
        body: { overall, parts: written.map(({ part, text }) => ({ part, text })), ...(version === null ? {} : { seen_version: version }) },
      });
      if (!response.ok) setProblem(changedSince(response.status, error) ?? saidBy(error, failed));
      // Sent, or somebody was first: either way it is read again.
      onDone();
    } catch {
      setProblem(failed);
    } finally {
      setBusy(false);
    }
  }

  return (
    <EasyPage wide title={t('easyReview.opcheck', 'Send your opinion to {name}?', { name: asker })}>
      <TheirWords overall={words[overall]} written={written} />
      <ul className="grid gap-3">
        <Fact icon="user">{t('easyReview.opcheck.who', 'Only {name} reads it, or whoever takes over this stage.', { name: asker })}</Fact>
        <Fact icon="lock">{t('easyReview.opcheck.applicant', 'The applicant doesn’t see it, or your name.')}</Fact>
        <Fact icon="alert">{t('easyReview.opcheck.once', 'You send it once. It can’t be changed after that.')}</Fact>
      </ul>
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
      <EasyButtons>
        <EasyButton main icon="send" label={t('where.send', 'Send to {who}', { who: asker })} loading={busy} disabled={busy} onClick={() => void send()} />
        <EasyButton icon="chevron-left" label={t('easyReview.opcheck.change', 'Change the words')} href={page('write')} />
      </EasyButtons>
    </EasyPage>
  );
}
