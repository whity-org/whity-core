'use client';

/**
 * Sending an application back to the applicant for changes (WHIT-1865): the
 * reader's own notes and the reviewers' notes they kept, section by section,
 * to change here; then the email word for word. No reviewer is named.
 */
import { useMemo, useState } from 'react';
import { useRouter } from 'next/navigation';
import { localizedText, type ContentLanguage } from '@whity/ui/localized-text';
import { useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import type { RouteOpinionsState } from '@/components/documents/route-opinions';
import { useChangedSince } from '@/components/documents/route-where';
import { EasyButton, EasyCard, EasyFailed, EasyLink, EasyLoading, EasyNote, EasyPage, EasyProblem, EasyText } from '@/components/easy/easy-parts';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { FIELD_PART, readingSections, type GuidedForm, type GuidedRoute, type TrailEvent } from './model';
import { Buttons, EmailCard, Fact, Quoted } from './parts';
import { SettledSummary, type Settled } from './settled';
import { useRoutingRefusal } from '@/components/documents/use-routing-refusal';

type Letter = components['schemas']['GuidedReviewSendBackResponse']['data'];

/** The server's own limit for a note. */
const MAX_NOTE = 4000;
/** What is written under everything else, in the same record as the parts. */
export const ANYTHING_ELSE = 'else';

export interface LetterPart {
  key: string;
  /** The question or the section it is about; empty for the application as a whole. */
  about: string;
  text: string;
}

/** Everything that would go to the applicant, in the order of the form. `changed` is what was typed here since. */
export function useLetter(form: GuidedForm, content: ContentLanguage, notes: Record<string, string> | null, opinions: RouteOpinionsState['data'], changed: Record<string, string>): LetterPart[] {
  return useMemo(() => {
    const kept = (opinions?.opinions ?? [])
      .filter((opinion) => !opinion.used)
      .flatMap((opinion) => (opinion.parts ?? []).filter((part) => part.decision === 'kept' || part.decision === 'edited').map((part) => ({ part, key: `opinion.${opinion.id}.${part.part}` })));
    const from = (part: string | null) => kept.filter((one) => (one.part.part || null) === part).map(({ part: one, key }) => ({ key, about: localizedText(one.title, content.lang, 'en', ''), text: one.text ?? '' }));
    const sections = readingSections(form);
    const keys = new Set([...sections.map((section) => section.key), ...sections.flatMap((section) => section.fields.map((field) => `${FIELD_PART}${field.field_key}`))]);
    const parts: LetterPart[] = [
      ...sections.flatMap((section) => [
        ...(section.key === null ? [] : from(section.key)),
        ...section.fields.flatMap((field) => {
          const about = localizedText(field.label, content.lang, 'en', field.field_key);
          const text = notes?.[field.field_key]?.trim() ?? '';
          return [...from(`${FIELD_PART}${field.field_key}`).map((part) => ({ ...part, about })), ...(text === '' ? [] : [{ key: `note.${field.field_key}`, about, text }])];
        }),
      ]),
      // A section that is no longer asked, then the application as a whole.
      ...kept.filter(({ part }) => part.part && !keys.has(part.part)).map(({ part, key }) => ({ key, about: localizedText(part.title, content.lang, 'en', ''), text: part.text ?? '' })),
      ...from(null),
    ];
    return parts.map((part) => ({ ...part, text: changed[part.key] ?? part.text }));
  }, [form, content.lang, notes, opinions, changed]);
}

/** The letter as one text, as it stands in the email. A part left empty is not in it. */
export function letterText(parts: LetterPart[], other: string): string {
  return [...parts, { about: '', text: other }]
    .filter((part) => part.text.trim() !== '')
    // Two about one question stand under its name once.
    .map((part, i, all) => [i > 0 && all[i - 1].about === part.about ? '' : part.about, part.text.trim()].filter(Boolean).join('\n'))
    .join('\n\n');
}

interface Props {
  page: (to: string) => string;
  parts: LetterPart[];
  text: string;
  other: string;
  undecided: number;
  who: string;
  /** The return that brought it here: its words are for the reader, and go on only when they say so. */
  returned: TrailEvent | null;
  nameOf: (id: number | null | undefined) => string;
  settled: Settled | null;
  content: ContentLanguage;
  onWrite: (key: string, text: string) => void;
}

export function SendBack({ page, parts, text, other, undecided, who, returned, nameOf, settled, content, onWrite }: Props) {
  const t = useTranslation('documents');
  const router = useRouter();
  const [tried, setTried] = useState(false);
  const empty = text.trim() === '';
  const long = text.length > MAX_NOTE;
  const comment = returned?.note?.trim() ?? '';
  return (
    <EasyPage wide title={t('easyReview.back.title', 'Send it back to {who}', { who })}>
      <SettledSummary settled={settled} content={content} />
      {undecided > 0 && (
        <div className="grid">
          <EasyNote icon="comment">{t('easyReview.back.undecided', 'Some of the reviewers’ notes are not here. You have not decided about them yet.')}</EasyNote>
          <EasyLink href={page('opinions')} label={t('easyReview.undecided.read', 'Read them')} />
        </div>
      )}
      {comment !== '' && (
        <EasyCard>
          <h2 className="font-semibold">{t('easyReview.back.comment', 'What {name} wrote to you', { name: nameOf(returned?.actor_profile_id) })}</h2>
          <Quoted>{comment}</Quoted>
          {text.includes(comment) ? (
            <p role="status">{t('easyReview.back.comment.in', 'It is in your letter below. You can change it there.')}</p>
          ) : (
            <>
              <p>{t('easyReview.back.comment.unseen', '{who} does not see this unless you add it.', { who })}</p>
              <EasyButton icon="plus" label={t('easyReview.back.comment.add', 'Add it to the letter')} onClick={() => onWrite(ANYTHING_ELSE, [other.trim(), comment].filter(Boolean).join('\n\n'))} />
            </>
          )}
        </EasyCard>
      )}
      {parts.length > 0 && (
        <section className="grid gap-1">
          <h2 className="text-lg font-semibold">{t('easyReview.back.reads', 'What {who} will read', { who })}</h2>
          <p>{t('easyReview.back.line', 'You can change the words here. Empty a box to leave it out.')}</p>
        </section>
      )}
      {parts.map((part) => (
        <EasyText key={part.key} label={part.about || t('easyReview.asWhole', 'The application as a whole')} value={part.text} onChange={(words) => onWrite(part.key, words)} maxLength={MAX_NOTE} />
      ))}
      <EasyText
        label={parts.length > 0 ? t('easyReview.back.else', 'Anything else?') : t('easyReview.back.what', 'What to change')}
        hint={parts.length > 0 ? t('easyReview.mayBeEmpty', 'You can leave it empty.') : undefined}
        value={other}
        onChange={(words) => onWrite(ANYTHING_ELSE, words)}
        maxLength={MAX_NOTE}
      />
      <p>{t('easyReview.back.names', '{who} does not see who wrote a note.', { who })}</p>
      {tried && empty && <EasyProblem>{t('easyReview.back.missing', 'Say what to change in a few words.')}</EasyProblem>}
      {long && <EasyProblem>{t('easyReview.back.long', 'This is too long for one letter. Shorten it by {n} characters.', { n: text.length - MAX_NOTE })}</EasyProblem>}
      <Buttons>
        <EasyButton main label={t('easyReview.final.check', 'Check before sending')} onClick={() => (empty || long ? setTried(true) : router.push(page('backcheck')))} />
        <EasyButton icon="chevron-left" label={t('easyReview.toChoices', 'Back to the choices')} href={page('choose')} />
      </Buttons>
    </EasyPage>
  );
}

interface CheckProps {
  route: GuidedRoute;
  page: (to: string) => string;
  version: number;
  who: string;
  text: string;
  onSent: () => void;
  onRefused: () => void;
}

/** The email word for word, and that it can't be taken back. */
export function SendBackCheck({ route, page, version, who, text, onSent, onRefused }: CheckProps) {
  const t = useTranslation('documents');
  const whyRefused = useRoutingRefusal();
  const changedSince = useChangedSince();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const shown = useFetch<Letter>(async () => {
    const { data, response } = await api.GET('/api/v1/routes/{routeId}/send-back', { params: { path: { routeId: route.id } } });
    if (!response.ok || !data?.data) throw new Error('send-back');
    return data.data;
  }, [route.id, version]);
  if (shown.data === null) return shown.error ? <EasyFailed onRetry={() => void shown.refetch()} /> : <EasyLoading />;
  const { emailed, email } = shown.data;

  async function send() {
    setBusy(true);
    setProblem(null);
    const failed = t('easyReview.check.failed', 'It was not sent. Try again.');
    try {
      const { response, error } = await api.POST('/api/v1/routes/{routeId}/actions', {
        params: { path: { routeId: route.id } },
        // What it was read as: if somebody changed it since, that is shown first.
        body: { action: 'sent_back', note: text, ...(route.state === undefined ? {} : { seen: route.state }) },
      });
      if (response.ok) {
        onSent();
        return;
      }
      setProblem(changedSince(response.status, error) ?? whyRefused(error, failed));
      onRefused();
    } catch {
      setProblem(failed);
    } finally {
      setBusy(false);
    }
  }

  return (
    <EasyPage wide title={t('easyReview.backcheck', 'Send it back to {who}?', { who })}>
      {emailed ? (
        <EmailCard to={who} language={email.language} subject={email.subject} button={email.button}>
          <p className="font-semibold">{email.heading}</p>
          <p className="break-words">
            {email.before}
            <strong className="font-semibold">
              <bdi>{email.title}</bdi>
            </strong>
            {email.after}
          </p>
          <Quoted>{text}</Quoted>
          <p className="text-sm">{email.footnote}</p>
        </EmailCard>
      ) : (
        <Quoted>{text}</Quoted>
      )}
      <ul className="grid gap-3">
        {!emailed && <Fact icon="mail">{t('easyReview.backcheck.noEmail', 'No email goes to {who}. They find it when they open Whity.', { who })}</Fact>}
        <Fact icon="user">{t('easyReview.backcheck.names', 'No reviewer is named.')}</Fact>
        <Fact icon="flag">{t('easyReview.backcheck.again', 'When it is sent again, it comes to you first.')}</Fact>
        <Fact icon="alert">{t('easyReview.backcheck.once', 'This can’t be taken back: the applicant is told at once.')}</Fact>
      </ul>
      {problem !== null && <EasyProblem>{problem}</EasyProblem>}
      <Buttons>
        <EasyButton main icon="undo" label={t('easyReview.backcheck.send', 'Send back to {who}', { who })} loading={busy} disabled={busy} onClick={() => void send()} />
        <EasyButton icon="chevron-left" label={t('easyReview.opcheck.change', 'Change the words')} href={page('back')} />
      </Buttons>
    </EasyPage>
  );
}
