'use client';

/**
 * A template's questions, one at a time (WHIT-1488, design section 44 §12 P6):
 * the same for the team starting a proposal and for a customer answering from
 * their link. One answer or several, Back keeps what was chosen, and the last
 * step is whatever the page adds (a customer's name and note).
 *
 * A question can show a short animation from the brand team; without one it is
 * the words alone.
 */

import { useEffect, useRef, useState, type ReactNode } from 'react';
import { usePublicText } from '@/components/proposals/public-proposal';
import { UserText } from '@/components/ui/user-text';
import { questionScene } from '@/lib/proposals/question-scenes';
import type { components } from '@whity/api-client';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Lottie } from '@whity/ui/lottie';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { useTranslation } from '@whity/features/i18n';

export type GuidedQuestion = components['schemas']['PublicProposalQuestions']['questions'][number];
/** Question key => the keys of its chosen answers. */
export type GuidedAnswers = Record<string, string[]>;

export function GuidedQuestions({
  questions,
  doneLabel,
  busy,
  problem,
  last,
  onBack,
  onDone,
}: {
  questions: GuidedQuestion[];
  /** The last step's button: the one thing finishing does. */
  doneLabel: string;
  busy: boolean;
  /** What stopped it from finishing. */
  problem: string | null;
  /** A step after the questions. */
  last?: { title: string; body: ReactNode };
  /** Leaves from the first question; without it the first has no Back. */
  onBack?: () => void;
  onDone: (answers: GuidedAnswers) => void;
}) {
  const t = useTranslation('auth');
  const text = usePublicText();
  const [step, setStep] = useState(0);
  const [answers, setAnswers] = useState<GuidedAnswers>({});
  const [missing, setMissing] = useState(false);
  const heading = useRef<HTMLHeadingElement>(null);
  const moved = useRef(false);
  const steps = questions.length + (last ? 1 : 0);
  const question = questions[step];
  const isLast = step === steps - 1;

  // A new step is read out from its question, not from the button just pressed.
  useEffect(() => {
    if (moved.current) heading.current?.focus();
  }, [step]);

  const go = (next: number) => {
    moved.current = true;
    setMissing(false);
    setStep(next);
  };
  const choose = (chosen: string[]) => {
    setMissing(false);
    setAnswers((a) => ({ ...a, [question.key]: chosen }));
  };
  const next = () => {
    if (question?.required && (answers[question.key] ?? []).length === 0) {
      setMissing(true);
      return;
    }
    if (isLast) onDone(Object.fromEntries(Object.entries(answers).filter(([, chosen]) => chosen.length > 0)));
    else go(step + 1);
  };

  const id = `guided-${step}`;
  const scene = questionScene(question?.animation);
  const chosen = question ? (answers[question.key] ?? []) : [];
  const answerClass = (on: boolean) =>
    `flex min-h-12 cursor-pointer items-start gap-3 rounded-md border px-4 py-3 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-ring ${on ? 'border-primary bg-primary/5' : 'border-border hover:bg-muted'}`;
  const words = (answer: GuidedQuestion['answers'][number]) => (
    <span className="min-w-0">
      <UserText className="block text-sm font-medium">{text(answer.text)}</UserText>
      {text(answer.hint) !== '' && <UserText className="block text-sm text-muted-foreground">{text(answer.hint)}</UserText>}
    </span>
  );

  return (
    <form
      className="space-y-5"
      data-testid="guided-questions"
      onSubmit={(e) => {
        e.preventDefault();
        next();
      }}
    >
      <div className="space-y-2">
        <p className="text-sm text-muted-foreground">{t('guided.step', 'Step {step} of {all}', { step: step + 1, all: steps })}</p>
        <div className="h-1.5 overflow-hidden rounded-full bg-muted" aria-hidden="true">
          <div className="h-full rounded-full bg-primary" style={{ width: `${((step + 1) / steps) * 100}%` }} />
        </div>
      </div>

      {scene && <Lottie key={question.key} name={scene} className="mx-auto h-[135px] w-[200px]" />}

      <div className="space-y-1">
        <h2 ref={heading} id={id} tabIndex={-1} className="text-lg font-semibold outline-none">
          {question ? <UserText>{text(question.text)}</UserText> : last?.title}
        </h2>
        {question && text(question.hint) !== '' && <UserText className="block text-sm text-muted-foreground">{text(question.hint)}</UserText>}
        {question?.kind === 'several' && <p className="text-sm text-muted-foreground">{t('guided.several', 'Choose as many as you like.')}</p>}
      </div>

      {!question ? (
        last?.body
      ) : question.kind === 'one' ? (
        <RadioGroup aria-labelledby={id} value={chosen[0] ?? ''} onValueChange={(v) => choose([v])} className="gap-2">
          {question.answers.map((answer) => (
            <label key={answer.key} className={answerClass(chosen[0] === answer.key)}>
              <RadioGroupItem value={answer.key} className="mt-1" />
              {words(answer)}
            </label>
          ))}
        </RadioGroup>
      ) : (
        <div role="group" aria-labelledby={id} className="grid gap-2">
          {question.answers.map((answer) => {
            const on = chosen.includes(answer.key);
            return (
              <label key={answer.key} className={answerClass(on)}>
                <Checkbox className="mt-1" checked={on} onCheckedChange={(v) => choose(v === true ? [...chosen, answer.key] : chosen.filter((k) => k !== answer.key))} />
                {words(answer)}
              </label>
            );
          })}
        </div>
      )}

      {(missing || problem) && (
        <Alert variant="destructive">
          <AlertDescription>{missing ? t('guided.missing', 'Choose an answer to go on.') : problem}</AlertDescription>
        </Alert>
      )}

      <div className="flex flex-wrap justify-between gap-2">
        {step > 0 || onBack ? (
          <Button type="button" variant="outline" disabled={busy} onClick={() => (step > 0 ? go(step - 1) : onBack?.())}>
            {t('guided.back', 'Back')}
          </Button>
        ) : (
          <span />
        )}
        <Button type="submit" loading={busy} data-testid="guided-next">
          {isLast ? doneLabel : t('guided.next', 'Next')}
        </Button>
      </div>
    </form>
  );
}
