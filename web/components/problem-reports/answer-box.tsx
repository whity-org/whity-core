'use client';

/** Writing an answer to a problem report, by the team or by the person who sent it (WHIT-2180). */

import { useId, useState, type ReactNode } from 'react';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { charactersOver } from '@whity/ui/text-limit';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';

/** As the server counts: `ReportFacts::MAX_WORDS`. */
export const MAX_WORDS = 4000;

export function useTooLong(): (text: string) => string | null {
  const t = useTranslation('common');
  return (text) =>
    charactersOver(text, MAX_WORDS) === 0 ? null : t('problemReport.tooLong', 'Too long. The most is {max} characters. Characters to remove: {over}.', { max: MAX_WORDS, over: charactersOver(text, MAX_WORDS) });
}

export function AnswerBox({
  label,
  hint,
  sendLabel,
  showIcon = false,
  children,
  onSend,
}: {
  label: string;
  hint?: ReactNode;
  sendLabel: string;
  showIcon?: boolean;
  /** Other things to do, beside the button. */
  children?: ReactNode;
  /** Says why it was not sent, or null when it was. */
  onSend: (body: string) => Promise<string | null>;
}) {
  const t = useTranslation('common');
  const id = useId();
  const tooLong = useTooLong();
  const [body, setBody] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const wrong = tooLong(body) ?? problem;

  const send = async () => {
    if (busy || tooLong(body) !== null) return;
    if (body.trim() === '') {
      setProblem(t('problemReport.refused.empty', 'Write something first.'));
      document.getElementById(id)?.focus();
      return;
    }
    setBusy(true);
    setProblem(null);
    const why = await onSend(body);
    setBusy(false);
    if (why === null) setBody('');
    else setProblem(why);
  };

  return (
    <form
      className="grid gap-3"
      onSubmit={(event) => {
        event.preventDefault();
        void send();
      }}
    >
      <div className="grid gap-1.5">
        <label htmlFor={id} className="text-base font-semibold">
          {label}
        </label>
        <Textarea
          id={id}
          dir="auto"
          className="min-h-22 text-base md:text-base"
          value={body}
          onChange={(event) => {
            setBody(event.target.value);
            setProblem(null);
          }}
          aria-invalid={wrong !== null || undefined}
          aria-describedby={`${hint ? `${id}-hint` : ''} ${wrong !== null ? `${id}-wrong` : ''}`.trim() || undefined}
        />
        {wrong !== null && (
          <p id={`${id}-wrong`} role="alert" className="text-sm text-error-text">
            {wrong}
          </p>
        )}
        {hint && (
          <p id={`${id}-hint`} className="text-sm text-muted-foreground">
            {hint}
          </p>
        )}
      </div>
      <div className="flex flex-wrap items-center gap-3">
        <Button type="submit" loading={busy}>
          {showIcon && <Icon name="send" />}
          {sendLabel}
        </Button>
        {children}
      </div>
    </form>
  );
}
