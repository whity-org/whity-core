'use client';

/**
 * One question from an assistant (WHIT-2274): what it asks and why, what it
 * suggests, what it didn't check and the best reason against its own idea, then
 * the answers as buttons. An answer can be changed until the assistant has read
 * it. "Later" takes the question out of the list until the time chosen.
 *
 * An answer approves nothing: what an assistant changes still waits in Approvals.
 */

import { useEffect, useRef, useState } from 'react';
import type { components } from '@whity/api-client';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card } from '@whity/ui/card';
import { Icon } from '@whity/ui/icon';
import { Input } from '@whity/ui/input';
import { AreaError, LoadingRows } from '@whity/ui/page-states';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { laterChoices, type LaterChoice } from '@/lib/later-choices';
import { questionAsker } from '@/lib/question-asker';
import { useWhen } from '@/lib/use-when';
import { WAITING_CHANGED_EVENT } from '@/lib/waiting-changed';

export type AgentQuestion = components['schemas']['AgentQuestion'];

const NOTE_MAX = 1000;
const WIDE = 'h-auto min-h-10 w-full whitespace-normal py-2 max-sm:min-h-12';

export function QuestionView({ id }: { id: number }) {
  const t = useTranslation('documents');
  const read = useFetch<AgentQuestion | null>(async () => {
    const { data, response } = await api.GET('/api/v1/me/agent-questions/{id}', { params: { path: { id } } });
    if (response.status === 404) return null;
    if (!response.ok || !data) throw new Error(t('question.error', 'This question could not be loaded.'));
    return data.data;
  }, [id]);

  // Answered on the phone, read by the assistant: what this page says is looked up again when the person comes back to it.
  const { refetchSilent } = read;
  useEffect(() => {
    const again = () => void refetchSilent();
    window.addEventListener('focus', again);
    window.addEventListener(WAITING_CHANGED_EVENT, again);
    return () => {
      window.removeEventListener('focus', again);
      window.removeEventListener(WAITING_CHANGED_EVENT, again);
    };
  }, [refetchSilent]);

  if (read.error !== null && read.data === null) {
    return <AreaError message={read.error} retryLabel={t('inbox.tryAgain', 'Try again')} onRetry={() => void read.refetch()} />;
  }
  if (read.loading && read.data === null) {
    return <LoadingRows label={t('inbox.notices.loading', 'Loading')} headers={[t('question.title', 'Question')]} rows={3} />;
  }
  if (read.data === null) {
    return (
      <Card className="p-4">
        <p className="text-base text-muted-foreground">{t('question.gone', 'This question is not here any more.')}</p>
      </Card>
    );
  }
  return <Question key={read.data.id} question={read.data} onChanged={refetchSilent} />;
}

type Step = 'show' | 'change' | 'later';

function Question({ question, onChanged }: { question: AgentQuestion; onChanged: () => Promise<unknown> }) {
  const t = useTranslation('documents');
  const arabic = useFormattingLocale() === 'ar';
  const dates = useDateDisplay();
  const when = useWhen();
  const [step, setStep] = useState<Step>('show');
  const [note, setNote] = useState(question.note ?? '');
  const [busy, setBusy] = useState<string | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const [now] = useState(() => Date.now());
  const said = useRef<HTMLDivElement>(null);
  const moved = useRef(false);

  const who = questionAsker(question, arabic, t('question.assistant', 'Assistant'));
  const answered = question.status === 'answered' && question.answer !== null;
  const putOff = question.status === 'open' && question.laterUntil !== null && Date.parse(question.laterUntil) > now;
  const readAt = question.readAt === null ? null : (dates.dateTime(question.readAt) ?? '');
  const asks = (question.status === 'open' && !putOff) || step === 'change';

  // The buttons pressed are gone, so the keyboard and a screen reader go on from what is said now.
  useEffect(() => {
    if (!moved.current) return;
    moved.current = false;
    said.current?.focus();
  }, [step, question]);

  const go = (next: Step) => {
    moved.current = true;
    setProblem(null);
    setStep(next);
  };

  const save = async (name: string, send: () => Promise<{ response: Response }>) => {
    setBusy(name);
    setProblem(null);
    try {
      const { response } = await send();
      if (response.ok || response.status === 409) {
        // 409: it was read, taken back or closed meanwhile. The page then says which.
        moved.current = true;
        await onChanged();
        setStep('show');
        window.dispatchEvent(new Event(WAITING_CHANGED_EVENT));
      } else setProblem(t('question.failed', 'That was not saved. Try again.'));
    } catch {
      setProblem(t('question.failed', 'That was not saved. Try again.'));
    }
    setBusy(null);
  };
  const answer = (option: number) =>
    save(`option-${option}`, () =>
      api.POST('/api/v1/me/agent-questions/{id}/answer', { params: { path: { id: question.id } }, body: { option, note: note.trim() || null } })
    );
  const later = (choice: LaterChoice) =>
    save(choice.key, () => api.POST('/api/v1/me/agent-questions/{id}/later', { params: { path: { id: question.id } }, body: { until: choice.until.toISOString() } }));

  const laterNames: Record<LaterChoice['key'], string> = {
    evening: t('question.later.evening', 'This evening'),
    tomorrow: t('question.later.tomorrow', 'Tomorrow'),
    week: t('question.later.week', 'Next week'),
  };
  // The one it suggests comes first, and is the filled button.
  const options = question.options.map((label, at) => ({ label, at })).sort((a, b) => Number(b.at === question.suggested) - Number(a.at === question.suggested));

  let after: { title: string; line: string | null; action: string | null } | null = null;
  if (!asks || step === 'later') {
    if (answered) {
      after = {
        title: t('question.sent', 'Sent: {answer}', { answer: question.options[question.answer ?? 0] ?? '' }),
        line:
          readAt === null
            ? t('question.unread', 'The assistant hasn’t read it yet, so you can still change it.')
            : readAt === ''
              ? t('question.read', 'The assistant has read it.')
              : t('question.readAt', 'The assistant read it: {when}', { when: readAt }),
        action: readAt === null ? t('question.change', 'Change my answer') : null,
      };
    } else if (putOff) {
      const back = question.laterUntil === null ? null : dates.dateTime(question.laterUntil);
      after = {
        title: back === null ? t('question.putOff', 'It comes back later') : t('question.comesBack', 'It comes back: {when}', { when: back }),
        line: t('question.goesOn', 'The assistant goes on with other work.'),
        action: t('question.now', 'Answer now'),
      };
    } else if (question.status === 'taken_back') {
      after = { title: t('question.takenBack', 'The assistant took this question back.'), line: null, action: null };
    } else if (question.status === 'closed') {
      after = { title: t('question.closed', 'This assistant no longer has access, so it can’t read an answer.'), line: null, action: null };
    }
  }

  const lines = [
    {
      label: t('question.suggest', 'I suggest:'),
      text: [question.options[question.suggested], question.suggestedWhy].filter(Boolean).join('. '),
    },
    ...(question.notChecked ? [{ label: t('question.notChecked', 'Not checked:'), text: question.notChecked }] : []),
    ...(question.against ? [{ label: t('question.against', 'Against it:'), text: question.against }] : []),
  ];
  const due = question.dueAt === null ? null : dates.dateTime(question.dueAt);

  return (
    <Card className="gap-4 p-4 text-base sm:p-5" data-testid="question">
      <p className="flex items-center gap-2 text-sm text-muted-foreground">
        <span aria-hidden="true" className="grid size-8 shrink-0 place-items-center rounded-card bg-primary-tint text-primary-tint-foreground">
          <Icon name="robot" size={16} />
        </span>
        <span>
          <bdi>{who}</bdi>
          {when(question.createdAt) !== null && ` · ${when(question.createdAt)}`}
        </span>
      </p>
      <div className="grid gap-2">
        <h2 className="text-lg font-semibold text-heading" dir="auto">
          {question.question}
        </h2>
        {question.urgent && question.status === 'open' && (
          <Badge variant="destructive" className="justify-self-start">
            {t('inbox.urgent', 'Urgent')}
          </Badge>
        )}
        {question.reason !== null && <p dir="auto">{question.reason}</p>}
        {due !== null && <p className="text-sm text-muted-foreground">{t('question.due', 'Needed by: {when}', { when: due })}</p>}
        {question.link !== null && (
          <a href={question.link} target="_blank" rel="noopener noreferrer nofollow" className="inline-flex min-h-8 items-center gap-1 justify-self-start text-link underline-offset-2 hover:underline max-sm:min-h-12">
            {t('question.link', 'Look at this first: {site}', { site: new URL(question.link).hostname })}
            <Icon name="external" size={16} />
          </a>
        )}
      </div>

      <div ref={said} tabIndex={-1} className="grid gap-4 outline-none" aria-live="polite">
        {after !== null ? (
          <>
            <div className="rounded-card bg-muted p-3">
              <p className="font-semibold" dir="auto">{after.title}</p>
              {answered && question.note !== null && <p className="text-sm" dir="auto">{t('question.yourNote', 'Your note: {note}', { note: question.note })}</p>}
              {after.line !== null && <p className="text-sm text-muted-foreground">{after.line}</p>}
            </div>
            {after.action !== null && (
              <Button variant="outline" className={WIDE} onClick={() => go('change')}>
                {after.action}
              </Button>
            )}
          </>
        ) : step === 'later' ? (
          <>
            <p className="font-medium">{t('question.later.ask', 'When should it come back?')}</p>
            <div className="grid gap-2">
              {laterChoices(new Date()).map((choice) => (
                <Button key={choice.key} variant="outline" className={WIDE} disabled={busy !== null} loading={busy === choice.key} onClick={() => void later(choice)}>
                  {laterNames[choice.key]}
                </Button>
              ))}
              <Button variant="ghost" className={WIDE} disabled={busy !== null} onClick={() => go('show')}>
                {t('question.back', 'Back')}
              </Button>
            </div>
          </>
        ) : (
          <>
            <div className="grid gap-2">
              {lines.map((line) => (
                <p key={line.label}>
                  <span className="font-semibold">{line.label}</span> <bdi>{line.text}</bdi>
                </p>
              ))}
            </div>
            <div className="grid gap-2">
              <Input
                value={note}
                maxLength={NOTE_MAX}
                // Empty, it follows the page: "auto" would put an Arabic hint on the left.
                dir={note === '' ? undefined : 'auto'}
                className="text-base max-sm:h-12"
                placeholder={t('question.note', 'Add a note (optional)')}
                aria-label={t('question.note', 'Add a note (optional)')}
                onChange={(event) => setNote(event.target.value)}
              />
              {options.map(({ label, at }) => (
                <Button key={at} variant={at === question.suggested ? 'default' : 'outline'} className={WIDE} disabled={busy !== null} loading={busy === `option-${at}`} onClick={() => void answer(at)}>
                  <bdi>{label}</bdi>
                </Button>
              ))}
              {answered ? (
                <Button variant="ghost" className={WIDE} disabled={busy !== null} onClick={() => go('show')}>
                  {t('question.back', 'Back')}
                </Button>
              ) : (
                <Button variant="ghost" className={WIDE} disabled={busy !== null} onClick={() => go('later')}>
                  {t('question.later', 'Later')}
                </Button>
              )}
            </div>
          </>
        )}
        {problem !== null && (
          <p role="alert" className="text-sm text-error-text">
            {problem}
          </p>
        )}
      </div>
    </Card>
  );
}
