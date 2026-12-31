'use client';

/**
 * A short question to the applicant about one answer (WHIT-2156), under that
 * answer. The application stays where it is and the answer doesn't change.
 * Only whoever handles it and the applicant read it, never a reviewer.
 */
import { useCallback, useEffect, useId, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { EasyProblem } from '@/components/easy/easy-parts';
import { api } from '@/lib/api/client';
import { cn } from '@/lib/utils';
import { useRoutingRefusal } from '@/components/documents/use-routing-refusal';

export type RouteQuestions = components['schemas']['RouteQuestionsResponse']['data'];
export type RouteQuestion = RouteQuestions['questions'][number];

/** The server's own limit. */
const MAX_TEXT = 2000;
/** While an answer is waited for, it is looked for this often. */
const LOOK_MS = 20_000;

type Answered = Promise<{ response: Response; error?: unknown }>;

export interface QuestionsState {
  data: RouteQuestions | null;
  reload: () => Promise<void>;
  /** What went wrong, or null once it is sent and shown. */
  send: (call: () => Answered) => Promise<string | null>;
}

export function useQuestions(routeId: number | null, wanted: boolean): QuestionsState {
  const t = useTranslation('documents');
  const whyRefused = useRoutingRefusal();
  const [data, setData] = useState<RouteQuestions | null>(null);
  const reload = useCallback(async () => {
    if (!wanted || routeId === null) return;
    try {
      const { data: body, response } = await api.GET('/api/v1/routes/{routeId}/questions', { params: { path: { routeId } } });
      if (response.ok && body?.data) setData(body.data);
    } catch {
      // Reading goes on without them.
    }
  }, [routeId, wanted]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- the fetch on mount is the effect
    void reload();
  }, [reload]);

  const live = data?.questions.some((one) => one.open) === true;
  useEffect(() => {
    if (!live) return undefined;
    const look = () => document.visibilityState === 'visible' && void reload();
    const timer = setInterval(look, LOOK_MS);
    document.addEventListener('visibilitychange', look);
    return () => {
      clearInterval(timer);
      document.removeEventListener('visibilitychange', look);
    };
  }, [live, reload]);

  const send = useCallback(
    async (call: () => Answered) => {
      const failed = t('easyReview.check.failed', 'It was not sent. Try again.');
      try {
        const { response, error } = await call();
        // Closed or answered since: what stands now is shown under the reason.
        await reload();
        return response.ok ? null : whyRefused(error, failed);
      } catch {
        return failed;
      }
    },
    [reload, t, whyRefused],
  );
  return { data: wanted ? data : null, reload, send };
}

/** The newest conversation about one answer: the open one, else the last. */
export function questionAbout(questions: RouteQuestions | null, field: string): RouteQuestion | null {
  const about = questions?.questions.filter((one) => one.field === field) ?? [];
  return about.find((one) => one.open) ?? about.at(-1) ?? null;
}

interface Props {
  state: QuestionsState;
  routeId: number;
  field: string;
  question: RouteQuestion | null;
  /** The words the note under the same answer starts with. Null where no note is written. */
  onNote: ((text: string) => void) | null;
  onCancel: () => void;
}

/** For whoever handles the application. */
export function QuestionChat({ state, routeId, field, question, onNote, onCancel }: Props) {
  const t = useTranslation('documents');
  // The page's own words, under an answer in the application's language.
  const language = useFormattingLocale() === 'ar' ? 'ar' : 'en';
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [text, setText] = useState('');
  const who = state.data?.applicant || t('easyReview.theApplicant', 'the applicant');
  const open = question === null || question.open;
  const mayWrite = open && state.data?.can_ask === true;

  async function run(call: () => Answered, after: () => void) {
    setBusy(true);
    const wrong = await state.send(call);
    setBusy(false);
    setProblem(wrong);
    if (wrong === null) after();
  }
  const words = text.trim();
  const mine = question?.messages.filter((one) => !one.from_applicant).at(-1)?.text ?? '';

  return (
    <section lang={language} dir={language === 'ar' ? 'rtl' : 'ltr'} aria-label={t('easyReview.chat.title', 'Chat with {who} about this answer', { who })} data-slot="question-chat" className="grid gap-3 rounded-card border border-primary/40 bg-primary-tint p-4">
      <h3 className="font-semibold">{t('easyReview.chat.title', 'Chat with {who} about this answer', { who })}</h3>
      {question !== null && <Messages question={question} />}
      {question !== null && !open && (
        <p className="flex items-center gap-2 font-medium">
          <Icon name="check" size={20} />
          {question.answered ? t('easyReview.settled.chat', 'Answered in chat') : t('easyReview.chat.closed', 'This question is closed')}
        </p>
      )}
      {mayWrite && (
        <>
          <Write label={t('easyReview.chat.write', 'Write to {who}', { who })} value={text} onChange={setText} focus={question === null} />
          {problem !== null && <EasyProblem>{problem}</EasyProblem>}
          <div className="flex flex-wrap gap-3">
            <Button
              className="mb-0 ml-0 text-base"
              loading={busy}
              disabled={busy || words === ''}
              onClick={() =>
                void run(
                  () =>
                    question === null
                      ? api.POST('/api/v1/routes/{routeId}/questions', { params: { path: { routeId } }, body: { field, text: words } })
                      : api.POST('/api/v1/route-questions/{id}/messages', { params: { path: { id: question.id } }, body: { text: words } }),
                  () => {
                    setText('');
                    // It is open now, and shown from what the server says.
                    if (question === null) onCancel();
                  },
                )
              }
            >
              {t('easyReview.chat.send', 'Send')}
            </Button>
            {onNote !== null && (words !== '' || mine !== '') && (
              <Button variant="outline" className="text-base" icon="edit" onClick={() => onNote(words || mine)}>
                {t('easyReview.chat.toNote', 'Make it a note')}
              </Button>
            )}
            {question === null ? (
              <Button variant="outline" className="text-base" onClick={onCancel}>
                {t('subject.cancel', 'Cancel')}
              </Button>
            ) : (
              <Button variant="outline" className="text-base" icon="check" disabled={busy} onClick={() => void run(() => api.POST('/api/v1/route-questions/{id}/close', { params: { path: { id: question.id } } }), onCancel)}>
                {t('easyReview.chat.close', 'Close the question')}
              </Button>
            )}
          </div>
          <p className="text-sm">
            {t('easyReview.chat.only', 'Only you and {who} see this. The answer in the form does not change.', { who })}
            {question === null && state.data?.emailed === true && ` ${t('easyReview.chat.emailed', '{who} gets an email.', { who })}`}
          </p>
        </>
      )}
    </section>
  );
}

export function Messages({ question }: { question: RouteQuestion }) {
  const t = useTranslation('documents');
  const comma = useFormattingLocale() === 'ar' ? '، ' : ', ';
  const { dateTime } = useDateDisplay();
  return (
    <ol className="grid gap-2.5" aria-live="polite">
      {question.messages.map((one) => (
        <li key={one.id} className={cn('grid max-w-[85%] gap-0.5 rounded-card border px-4 py-2.5', one.mine ? 'justify-self-end border-primary bg-primary text-primary-foreground' : 'justify-self-start border-border bg-card')}>
          <span dir="auto" className="break-words whitespace-pre-line">{one.text}</span>
          <span className="text-2xs">{[one.mine ? t('easyReview.chat.you', 'You') : (one.name ?? t('easyReview.chat.office', 'The office')), dateTime(one.at)].filter(Boolean).join(comma)}</span>
        </li>
      ))}
    </ol>
  );
}

export function Write({ label, value, onChange, focus = false }: { label: string; value: string; onChange: (text: string) => void; focus?: boolean }) {
  const id = useId();
  return (
    <div className="grid gap-1.5">
      <label htmlFor={id} className="text-sm font-medium">{label}</label>
      <textarea
        id={id}
        rows={2}
        dir="auto"
        // The person pressed "Ask the applicant": the box is what they asked for.
        autoFocus={focus}
        value={value}
        maxLength={MAX_TEXT}
        onChange={(event) => onChange(event.target.value)}
        className="w-full rounded-control border border-input bg-card px-4 py-3 text-base outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring"
      />
    </div>
  );
}
