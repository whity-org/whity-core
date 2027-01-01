'use client';

/**
 * The report (WHIT-2180, `TplReportProblem`): what went wrong in the person's
 * words, the covered picture, and everything else that goes, in plain words.
 * What it shows is the object and the file that Send sends. Whatever fails, the
 * words and the picture stay until it is closed.
 */

import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import Link from 'next/link';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Textarea } from '@whity/ui/textarea';
import { useLanguageCode, useRichTranslation, useTranslation } from '@whity/features/i18n';
import { TurnstileWidget } from '@/components/auth/turnstile-widget';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useAuth } from '@/lib/auth-context';
import { MAX_PICTURE_MB, ownPictureProblem, pictureFile, type Cover, type Drawing } from '@/lib/problem-reports/picture';
import { reportBody, sendReport, type ReportFacts, type ReportTo } from '@/lib/problem-reports/report';
import { useThemeMode } from '@/lib/theme-mode-context';
import { cn } from '@/lib/utils';
import { useTooLong } from './answer-box';
import { PictureCovers } from './picture-covers';
import { ReportFactsList, ReportSteps } from './report-facts';
import { useReportRefusal } from './use-report-refusal';

/** What goes as the picture. `file` is exactly what is shown and sent. */
type Picture = { kind: 'page'; drawing: Drawing; covers: Cover[]; file: Blob } | { kind: 'own'; file: Blob } | { kind: 'none'; why: 'impossible' | 'removed' };

interface Sent {
  number: number;
  answerByEmail: boolean;
}

interface BotCheck {
  siteKey: string;
  token: string | null;
  again: number;
}

const details = (answer: unknown): Record<string, unknown> => (answer as { details?: Record<string, unknown> } | null)?.details ?? {};

function Note({ icon, tone, alert = false, children }: { icon: 'image' | 'lock' | 'alert'; tone: 'plain' | 'warning'; alert?: boolean; children: ReactNode }) {
  return (
    <div role={alert ? 'alert' : undefined} className={cn('flex items-start gap-2.5 rounded-control px-3.5 py-3', tone === 'warning' ? 'bg-warning-tint text-warning-text' : 'bg-muted')}>
      <Icon name={icon} size={20} className="mt-0.5" />
      <div className="grid min-w-0 flex-1 justify-items-start gap-1.5">{children}</div>
    </div>
  );
}

/** Drawn from the file itself: only its pixels ever reach the page. */
function Preview({ file, alt }: { file: Blob; alt: string }) {
  const canvas = useRef<HTMLCanvasElement>(null);
  useEffect(() => {
    let gone = false;
    void (async () => {
      const image = await createImageBitmap(file);
      const at = canvas.current;
      if (!gone && at !== null) {
        at.width = image.width;
        at.height = image.height;
        at.getContext('2d')?.drawImage(image, 0, 0);
      }
      image.close();
    })().catch(() => {}); // A file that is no picture stays empty here, and the server says so.
    return () => {
      gone = true;
    };
  }, [file]);
  return <canvas ref={canvas} role="img" aria-label={alt} className="block max-h-96 w-full rounded-control border border-border object-contain object-top" data-testid="report-preview" />;
}

export function ReportDialog({
  to,
  readers,
  facts,
  drawing,
  takeAgain,
  onClose,
}: {
  to: ReportTo;
  /** The workspace whose people read it, or null when its name isn't known for sure. */
  readers: string | null;
  facts: ReportFacts;
  drawing: Drawing | null;
  takeAgain: () => Promise<Drawing | null>;
  onClose: () => void;
}) {
  const t = useTranslation('common');
  const rich = useRichTranslation('common');
  const language = useLanguageCode();
  const { resolved: theme } = useThemeMode();
  const { user } = useAuth();
  const refusal = useReportRefusal();
  const tooLong = useTooLong();
  const id = useId();
  const content = useRef<HTMLDivElement>(null);
  const chooser = useRef<HTMLInputElement>(null);
  const hideButton = useRef<HTMLButtonElement>(null);

  const visitor = to.kind !== 'own';
  const [view, setView] = useState<'report' | 'hide' | 'sent'>('report');
  const [words, setWords] = useState('');
  const [email, setEmail] = useState(visitor && user !== null ? user.email : '');
  const [picture, setPicture] = useState<Picture | null>(null);
  const [pictureProblem, setPictureProblem] = useState<string | null>(null);
  const [everything, setEverything] = useState(false);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [emailProblem, setEmailProblem] = useState<string | null>(null);
  const [bot, setBot] = useState<BotCheck | null>(null);
  const [sent, setSent] = useState<Sent | null>(null);
  const [said, setSaid] = useState('');
  const title = useRef<HTMLHeadingElement>(null);

  /** Turns a drawing into the file that goes, covers and all. */
  const keep = async (made: Drawing | null, covers: Cover[]) => {
    const file = made === null ? null : await pictureFile(made, covers);
    setPicture(made === null || file === null ? { kind: 'none', why: 'impossible' } : { kind: 'page', drawing: made, covers, file });
  };
  const first = useRef(drawing);
  useEffect(() => {
    let live = true;
    const made = first.current;
    void (made === null ? Promise.resolve(null) : pictureFile(made, [])).then((file) => {
      if (live) setPicture(made === null || file === null ? { kind: 'none', why: 'impossible' } : { kind: 'page', drawing: made, covers: [], file });
    });
    return () => {
      live = false;
    };
  }, []);

  const show = (next: typeof view) => {
    setView(next);
    requestAnimationFrame(() => (next === 'report' ? hideButton : title).current?.focus());
  };

  const again = async () => {
    setPictureProblem(null);
    await keep(await takeAgain(), []);
    setSaid(t('reportProblem.picture.taken', 'A new picture was taken.'));
  };

  const choose = (file: File | undefined) => {
    if (file === undefined) return;
    const why = ownPictureProblem(file);
    if (why === null) {
      setPicture({ kind: 'own', file });
      setPictureProblem(null);
      setSaid(t('reportProblem.picture.added', 'Your picture was added.'));
    } else {
      setPictureProblem(refusal({ details: why === 'type' ? { code: 'picture_wrong_type' } : { code: 'picture_too_large', max_mb: MAX_PICTURE_MB } }, ''));
    }
  };

  const typed = { words, ...(visitor ? { email: email.trim() } : {}), ...(bot?.token ? { bot_token: bot.token } : {}) };

  const send = async () => {
    if (busy || picture === null || tooLong(words) !== null) return;
    setBusy(true);
    setProblem(null);
    setEmailProblem(null);
    try {
      const { status, answer } = await sendReport(to, reportBody(facts, typed, picture.kind === 'none' ? null : picture.file));
      if (status === 201) {
        const made = (answer as { data?: { number?: number; answer_by_email?: boolean } } | null)?.data;
        setSent({ number: made?.number ?? 0, answerByEmail: made?.answer_by_email === true });
        show('sent');
        return;
      }
      const { code, site_key: siteKey } = details(answer);
      const why = refusal(answer, t('reportProblem.failed', 'Not sent. Your words are still here. Try again in a few minutes.'), status);
      if (code === 'bot_check_needed' && typeof siteKey === 'string') setBot({ siteKey, token: null, again: 0 });
      // A check counts once, whatever came of it.
      else if (bot !== null) setBot({ ...bot, token: null, again: bot.again + 1 });
      if (code === 'email_invalid') {
        setEmailProblem(why);
        document.getElementById(`${id}-email`)?.focus();
      } else setProblem(why);
    } catch {
      setProblem(t('reportProblem.offline', 'Not sent: there is no internet connection. Your words are still here. Try again when you are back online.'));
    } finally {
      setBusy(false);
    }
  };

  const wrongWords = tooLong(words);
  const waitingForCheck = bot !== null && bot.token === null;

  const close = (
    <Button type="button" variant="ghost" onClick={onClose} className="-me-2.5 text-link">
      <Icon name="close" />
      {t('ui.dialog.close', 'Close')}
    </Button>
  );

  const againButton = (
    <Button type="button" variant="outline" className="justify-start sm:min-w-37.5" onClick={() => void again()}>
      <Icon name="camera" />
      {picture?.kind === 'none' ? t('reportProblem.picture.takeIt', 'Take it again') : t('reportProblem.picture.again', 'Take again')}
    </Button>
  );
  const ownButton = (
    <Button type="button" variant="outline" className="justify-start sm:min-w-37.5" onClick={() => chooser.current?.click()}>
      <Icon name="image" />
      {picture?.kind === 'none' ? t('reportProblem.picture.addOwn', 'Add my own picture') : t('reportProblem.picture.own', 'Use my own')}
    </Button>
  );
  const ownWarning = t('reportProblem.picture.ownWarning', 'Your own picture: PNG or JPG, up to {max} MB. {product} can’t cover names in it, so check it first.', { max: MAX_PICTURE_MB });

  const pictureBlock =
    picture === null ? (
      <p role="status" className="text-muted-foreground">{t('reportProblem.picture.making', 'Taking a picture of the page…')}</p>
    ) : picture.kind === 'none' ? (
      <Note icon="image" tone="warning">
        <p>
          {picture.why === 'impossible'
            ? t('reportProblem.picture.impossible', 'This browser could not take a picture of the page. You can send the report without one, or add your own.')
            : t('reportProblem.picture.none', 'No picture will be sent.')}
        </p>
        <div className="flex flex-wrap gap-2 text-foreground">
          {ownButton}
          {againButton}
        </div>
        <p className="text-sm">{ownWarning}</p>
      </Note>
    ) : (
      <div className="grid gap-1.5">
        <h3 className="text-base font-semibold">{t('reportProblem.picture.title', 'Picture of the page')}</h3>
        <p className={cn('text-sm', picture.kind === 'own' ? 'text-warning-text' : 'text-muted-foreground')}>
          {picture.kind === 'own' ? ownWarning : t('reportProblem.picture.covered', 'Names, answers and anything typed are already covered.')}
        </p>
        <div className="grid grid-cols-[8.25rem_1fr] items-start gap-3 sm:grid-cols-[17.5rem_1fr] sm:gap-4">
          <Preview
            file={picture.file}
            alt={
              picture.kind === 'own'
                ? t('reportProblem.picture.ownAlt', 'Your own picture')
                : t('reportProblem.picture.alt', 'A picture of the page. Names, answers and typed text are covered.')
            }
          />
          <div className="grid gap-1.5 sm:justify-items-start">
            {picture.kind === 'page' && (
              <Button ref={hideButton} type="button" variant="outline" className="justify-start sm:min-w-37.5" onClick={() => show('hide')}>
                <Icon name="hide" />
                {t('reportProblem.picture.hide', 'Hide more')}
              </Button>
            )}
            {againButton}
            {ownButton}
            <Button
              type="button"
              variant="outline"
              className="justify-start sm:min-w-37.5"
              onClick={() => {
                setPicture({ kind: 'none', why: 'removed' });
                setSaid(t('reportProblem.picture.none', 'No picture will be sent.'));
                title.current?.focus();
              }}
            >
              <Icon name="delete" />
              {t('reportProblem.picture.remove', 'Remove')}
            </Button>
          </div>
        </div>
      </div>
    );

  const body = (
    <>
      {problem !== null && (
        <Note icon="alert" tone="warning" alert>
          <p>{problem}</p>
        </Note>
      )}
      <div className="grid gap-1.5">
        <label htmlFor={`${id}-words`} className="text-base font-semibold">
          {t('reportProblem.words', 'What went wrong?')}
        </label>
        <Textarea
          id={`${id}-words`}
          dir="auto"
          className="min-h-22 text-base md:text-base"
          value={words}
          onChange={(event) => setWords(event.target.value)}
          aria-invalid={wrongWords !== null || undefined}
          aria-describedby={`${id}-words-hint${wrongWords === null ? '' : ` ${id}-words-wrong`}`}
        />
        {wrongWords !== null && (
          <p id={`${id}-words-wrong`} role="alert" className="text-sm text-error-text">
            {wrongWords}
          </p>
        )}
        <p id={`${id}-words-hint`} className="text-sm text-muted-foreground">
          {t('reportProblem.words.hint', 'A few words are enough. Don’t write passwords or codes.')}
        </p>
      </div>
      {visitor && (
        <div className="grid gap-1.5">
          <label htmlFor={`${id}-email`} className="text-base font-semibold">
            {t('reportProblem.email', 'Your email, for the answer')}
          </label>
          <Input
            id={`${id}-email`}
            type="email"
            dir="ltr"
            autoComplete="email"
            value={email}
            onChange={(event) => {
              setEmail(event.target.value);
              setEmailProblem(null);
            }}
            aria-invalid={emailProblem !== null || undefined}
            aria-describedby={`${id}-email-hint${emailProblem === null ? '' : ` ${id}-email-wrong`}`}
          />
          {emailProblem !== null && (
            <p id={`${id}-email-wrong`} role="alert" className="text-sm text-error-text">
              {emailProblem}
            </p>
          )}
          <p id={`${id}-email-hint`} className="text-sm text-muted-foreground">
            {t('reportProblem.email.hint', 'You can leave this empty, but then nobody can answer you.')}
          </p>
        </div>
      )}
      {pictureBlock}
      {pictureProblem !== null && (
        <p role="alert" className="text-sm text-error-text">
          {pictureProblem}
        </p>
      )}
      <input
        ref={chooser}
        type="file"
        accept="image/png,image/jpeg"
        hidden
        data-testid="own-picture"
        onChange={(event) => {
          choose(event.target.files?.[0]);
          event.target.value = '';
        }}
      />
      <div className="grid gap-1 rounded-control border border-border px-3.5 py-3">
        <div className="flex items-center justify-between gap-3">
          <h3 className="text-base font-semibold">{t('reportProblem.also', 'Also sent')}</h3>
          <Button type="button" variant="ghost" className="text-link" aria-expanded={everything} aria-controls={`${id}-everything`} onClick={() => setEverything(!everything)}>
            {everything ? t('reportProblem.also.less', 'Show less') : t('reportProblem.also.more', 'See everything')}
          </Button>
        </div>
        <div id={`${id}-everything`}>
          {everything ? (
            <div className="grid gap-2.5" data-testid="report-everything">
              <ReportFactsList
                facts={facts}
                who={visitor ? t('reportProblem.who.visitor', 'Not signed in') : t('reportProblem.who.signedIn', '{name}, signed in', { name: user?.display_name ?? user?.email ?? '' })}
              />
              <h3 className="mt-1 text-base font-semibold">{t('reportProblem.steps', 'Your last steps')}</h3>
              <ReportSteps steps={facts.steps} />
            </div>
          ) : (
            <p>
              {facts.steps.length === 0
                ? t('reportProblem.also.noSteps', 'The page you were on and your browser.')
                : facts.steps.length === 1
                  ? t('reportProblem.also.oneStep', 'The page you were on, your browser, and your last step.')
                  : t('reportProblem.also.summary', 'The page you were on, your browser, and your last {n} steps.', { n: facts.steps.length })}
            </p>
          )}
        </div>
      </div>
      <Note icon="lock" tone="plain">
        <p className="font-semibold">{t('reportProblem.never', 'Never sent')}</p>
        <p>{t('reportProblem.never.what', 'What you typed in the page, passwords, codes, your files, and the full page address.')}</p>
      </Note>
      {bot !== null && (
        <TurnstileWidget
          siteKey={bot.siteKey}
          language={language ?? 'en'}
          theme={theme}
          resetKey={bot.again}
          onToken={(token) => setBot((now) => (now === null ? null : { ...now, token }))}
          onError={() => setProblem(refusal({ details: { code: 'bot_check_unavailable' } }, ''))}
        />
      )}
    </>
  );

  const answerLine = !visitor
    ? t('reportProblem.sent.inbox', 'The answer will be in your Inbox, and we will email you too.')
    : sent?.answerByEmail
      ? rich('reportProblem.sent.email', 'We will send the answer to <0>{email}</0>.', { email: email.trim() }, [<bdi key="email" dir="ltr" />])
      : t('reportProblem.sent.noEmail', 'You left no email, so nobody can answer you. You can send another report with your email.');

  const footer = 'flex flex-wrap items-center justify-end gap-2.5 border-t border-border px-4 pt-3 pb-[max(1.25rem,env(safe-area-inset-bottom))] sm:px-6 sm:pt-3.5 sm:pb-5 max-sm:grid max-sm:justify-stretch';

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent
        ref={content}
        data-report-dialog=""
        data-report-problem=""
        data-testid="report-dialog"
        showCloseButton={false}
        aria-describedby={undefined}
        className="flex flex-col gap-0 overflow-hidden p-0 text-base max-sm:pb-0 max-sm:[--control-h:3rem] sm:max-w-155"
        // Somebody's words are not thrown away by a press beside the dialog.
        onInteractOutside={(event) => event.preventDefault()}
        onEscapeKeyDown={(event) => {
          if (view !== 'hide') return;
          event.preventDefault();
          show('report');
        }}
        onOpenAutoFocus={(event) => {
          event.preventDefault();
          // On a phone the keyboard would hide the picture before it is seen.
          const field = window.matchMedia?.('(min-width: 640px)').matches ? document.getElementById(`${id}-words`) : null;
          (field ?? title.current)?.focus();
        }}
        onCloseAutoFocus={(event) => event.preventDefault()}
      >
        <div className="flex items-center justify-between gap-3 px-4 pt-3.5 sm:px-6 sm:pt-4.5">
          <DialogTitle ref={title} tabIndex={-1} className="pe-0 outline-none">
            {view === 'hide'
              ? t('reportProblem.hide.title', 'Hide more of the picture')
              : view === 'sent'
                ? t('reportProblem.sent.title', 'Your report was sent')
                : t('reportProblem.button', 'Report a problem')}
          </DialogTitle>
          {view === 'hide' ? (
            <Button type="button" variant="ghost" onClick={() => show('report')} className="-me-2.5 text-link">
              <Icon name="close" />
              {t('ui.dialog.close', 'Close')}
            </Button>
          ) : (
            close
          )}
        </div>
        <p role="status" className="sr-only">
          {said}
        </p>

        {view === 'hide' && picture?.kind === 'page' ? (
          <PictureCovers
            drawing={picture.drawing}
            covers={picture.covers}
            footer={footer}
            onDone={(covers) => {
              void keep(picture.drawing, covers).then(() => show('report'));
            }}
          />
        ) : view === 'sent' && sent !== null ? (
          <>
            <div className="grid gap-4 overflow-y-auto px-4 pt-3 pb-4 sm:px-6 sm:pb-5" data-testid="report-sent">
              <span className="grid size-14 place-items-center rounded-full bg-success-tint text-success-text">
                <Icon name="check" size={28} />
              </span>
              <p>
                {readers === null
                  ? t('reportProblem.sent.thanks.page', 'Thank you. The people who run this page have it now.')
                  : t('reportProblem.sent.thanks', 'Thank you. The people who run {workspace} have it now.', { workspace: readers })}
              </p>
              <p>{answerLine}</p>
              <p className="text-muted-foreground">
                {t('reportProblem.sent.number', 'Report number')}{' '}
                <bdi dir="ltr" className="font-mono">
                  P-{sent.number}
                </bdi>
              </p>
            </div>
            <div className={footer}>
              {!visitor && (
                <Button asChild variant="outline">
                  <Link href={`/problem-reports/${sent.number}`} onClick={onClose}>
                    {t('reportProblem.sent.see', 'See my report')}
                  </Link>
                </Button>
              )}
              <Button type="button" onClick={onClose}>
                {t('reportProblem.sent.back', 'Back to what I was doing')}
              </Button>
            </div>
          </>
        ) : (
          <form
            noValidate
            className="contents"
            onSubmit={(event) => {
              event.preventDefault();
              // A dialog's form stands inside the page's own in React's tree.
              event.stopPropagation();
              void send();
            }}
          >
            <div className="grid min-h-0 flex-1 gap-4 overflow-y-auto px-4 pt-2.5 pb-4 sm:gap-4.5 sm:px-6 sm:pt-3.5 sm:pb-5">{body}</div>
            <div className={footer}>
              <p className="min-w-0 flex-1 basis-50 text-sm text-muted-foreground">
                {readers === null
                  ? t('reportProblem.goesTo.page', 'Goes to the people who run this page. Nothing is sent until you press Send.')
                  : t('reportProblem.goesTo', 'Goes to the people who run {workspace}. Nothing is sent until you press Send.', { workspace: readers })}
              </p>
              <Button type="button" variant="outline" className="max-sm:hidden" onClick={onClose}>
                {t('reportProblem.cancel', 'Cancel')}
              </Button>
              <Button type="submit" loading={busy} disabled={picture === null || waitingForCheck}>
                <Icon name="send" />
                {problem === null || bot !== null ? t('reportProblem.send', 'Send') : t('reportProblem.tryAgain', 'Try again')}
              </Button>
            </div>
          </form>
        )}
      </DialogContent>
    </Dialog>
  );
}
