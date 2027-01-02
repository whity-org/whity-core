'use client';

/**
 * Signing in with an email address and a six-digit code (WHIT-1617): the
 * email, then the code, and for somebody new their name. No account to make
 * and no password. A form's public page and the sign-in page both use it.
 *
 * It never says whether the address has an account: the code step looks the
 * same either way, as the server's answer does.
 */

import { useCallback, useEffect, useRef, useState } from 'react';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { OtpInput } from '@whity/ui/otp-input';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { Input } from '@/components/ui/input';
import { ReportOffer } from '@/components/problem-reports/report-problem';
import { NothingCame } from '@/components/auth/nothing-came';
import { TurnstileWidget } from '@/components/auth/turnstile-widget';
import { api } from '@/lib/api/client';
import { useThemeMode } from '@/lib/theme-mode-context';
import { domainList, suggestEmail } from '@/lib/email-domain-hint';

/** What a right code led to. */
export type EmailCodeResult =
  | { kind: 'signed-in' }
  | { kind: 'pending' }
  | { kind: 'two-step' }
  | { kind: 'enrol'; token: string | null }
  | { kind: 'choose'; memberships: unknown[] };

interface Refusal {
  error?: string;
  details?: Record<string, unknown>;
}

/** Seconds before another code may be asked for. */
const RESEND_AFTER = 30;
/** Seconds without a code before the page asks them to check the address. */
const CHECK_AFTER = 60;
/** WHIT-2260: seconds after sending at which the page asks whether the email came back. */
const ASK_AT = [5, 10, 20, 30, 45, 60, 90, 120, 180, 300];

export function EmailCodeSignIn({
  form,
  botCheck,
  onDone,
  describedBy,
  initialEmail = '',
  onEmailChange,
  wide = false,
  domains = [],
  label,
  onStep,
  onPassword,
  otherWay = false,
}: {
  /** The public slug of the form they came from; its workspace takes them in. */
  form?: string;
  botCheck?: { provider: string; site_key: string } | null;
  onDone: (result: EmailCodeResult) => void | Promise<void>;
  /** The id of text that says which addresses are accepted. */
  describedBy?: string;
  initialEmail?: string;
  /** Told what was typed, so another way to sign in starts with the same address. */
  onEmailChange?: (email: string) => void;
  /** The narrow sign-in page: buttons fill the width, and typing starts here. */
  wide?: boolean;
  /**
   * WHIT-1686: the public list of domains the workspace takes sign-ups from,
   * for "Did you mean …?". Without `describedBy` it is also named under the box.
   */
  domains?: readonly string[];
  /** The email box's label. */
  label?: string;
  /** Told when the page asks for the code, and when it asks for the email again. */
  onStep?: (step: 'email' | 'code') => void;
  /**
   * WHIT-2156: the way to a password, for somebody the email doesn't reach. It
   * never stands where the email is asked for, unless no code could be sent.
   */
  onPassword?: () => void;
  /**
   * WHIT-2347: the page also offers a sign-in service. An account that only a
   * service looks after gets no code, so everybody is told to use the way they
   * used before: saying it to some would tell who has an account.
   */
  otherWay?: boolean;
}) {
  const t = useTranslation('auth');
  const language = useLanguageCode();
  // In an Arabic sentence 2026@uni.example would read uni.example@2026, so the address keeps its own direction.
  const inText = (address: string) => (language?.startsWith('ar') ? `\u2066${address.trim()}\u2069` : address.trim());
  const { resolved: theme } = useThemeMode();
  const [email, setEmail] = useState(initialEmail);
  const [challenge, setChallenge] = useState<string | null>(null);
  const [notSent, setNotSent] = useState(false);
  const [watch, setWatch] = useState(false);
  const [late, setLate] = useState(false);
  const [code, setCode] = useState('');
  const [askName, setAskName] = useState(false);
  const [name, setName] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // WHIT-1686: held in refs as well, set before any await, so a second
  // Enter, Continue or filled box can't send again in the same tick, and a
  // right code keeps everything shut until the page moves on.
  const busyRef = useRef(false);
  const doneRef = useRef(false);
  const [done, setDone] = useState(false);
  const [outside, setOutside] = useState(false);
  const [wait, setWait] = useState(0);
  const [botToken, setBotToken] = useState<string | null>(null);
  const [resetKey, setResetKey] = useState(0);
  const nameRef = useRef<HTMLInputElement>(null);
  const onBotError = useCallback(() => setBotToken(null), []);

  useEffect(() => {
    if (wait <= 0) return undefined;
    const timer = setTimeout(() => setWait((left) => left - 1), 1000);
    return () => clearTimeout(timer);
  }, [wait]);

  useEffect(() => {
    if (challenge === null) return undefined;
    const timer = setTimeout(() => setLate(true), CHECK_AFTER * 1000);
    return () => clearTimeout(timer);
  }, [challenge]);

  // WHIT-2260: the email came back, so no code will come. Ask for the address again.
  useEffect(() => {
    if (challenge === null || !watch || askName || done) return undefined;
    let left = false;
    const ask = async () => {
      try {
        const { data } = await api.POST('/api/v1/auth/email-code/returned', { body: { challenge } });
        const why = (data as { data?: { returned?: string | null } } | undefined)?.data?.returned;
        if (left || busyRef.current || doneRef.current || typeof why !== 'string') return;
        setChallenge(null);
        onStep?.('email');
        setCode('');
        setError(
          why === 'no_address'
            ? t('emailCode.returned.noAddress', 'The email address {email} does not exist. Check it and try again.', { email: inText(email) })
            : t('emailCode.returned.notDelivered', 'We could not deliver the email to {email}. Check the address, or use another one.', { email: inText(email) })
        );
      } catch {
        // Not knowing changes nothing: the code may still come.
      }
    };
    const timers = ASK_AT.map((seconds) => setTimeout(() => void ask(), seconds * 1000));
    return () => {
      left = true;
      timers.forEach(clearTimeout);
    };
    // Once per code sent: the timers count from then, whatever else changes on the page.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [challenge, watch, askName, done]);

  // Shown again from the start, such as after "Start again" at the next code.
  useEffect(() => {
    onStep?.('email');
  }, [onStep]);

  useEffect(() => {
    if (askName) nameRef.current?.focus();
  }, [askName]);

  async function send() {
    if (busyRef.current || doneRef.current) return;
    if (!/^\S+@\S+\.\S+$/.test(email.trim())) {
      setError(t('emailCode.email.invalid', 'Enter your email address, like name@example.com.'));
      return;
    }
    if (botCheck && botToken === null) {
      setError(t('emailCode.botPending', 'Wait for the check below to finish, then try again.'));
      return;
    }
    busyRef.current = true;
    setBusy(true);
    setError(null);
    setNotSent(false);
    try {
      const { data, error: refused, response } = await api.POST('/api/v1/auth/email-code', {
        body: {
          email: email.trim(),
          language: language?.startsWith('ar') ? 'ar' : 'en',
          ...(form !== undefined ? { form } : {}),
          ...(botToken !== null ? { bot_token: botToken } : {}),
        },
      });
      if (botCheck) {
        setBotToken(null);
        setResetKey((key) => key + 1);
      }
      const answer = (data as { data?: { challenge?: string; outside_domains?: boolean; watch?: boolean } } | undefined)?.data;
      const sent = answer?.challenge;
      if (response.ok && typeof sent === 'string') {
        setOutside(answer?.outside_domains === true);
        setChallenge(sent);
        setWatch(answer?.watch === true);
        setLate(false);
        onStep?.('code');
        setCode('');
        setAskName(false);
        setWait(RESEND_AFTER);
        return;
      }
      const details = ((refused ?? {}) as Refusal).details ?? {};
      if (response.status === 429) {
        setError(t('emailCode.tooMany', 'Too many tries. Wait a while, then try again.'));
      } else if (details.email === 'domain') {
        setError(t('emailCode.domain', 'This form does not accept that email address. Use one of the addresses named above.'));
      } else if (details.email === 'invalid') {
        setError(t('emailCode.email.invalid', 'Enter your email address, like name@example.com.'));
      } else {
        setNotSent(true);
        setError(t('emailCode.sendFailed', 'We could not send the code. Try again in a few minutes.'));
      }
    } catch {
      setNotSent(true);
      setError(t('emailCode.sendFailed', 'We could not send the code. Try again in a few minutes.'));
    } finally {
      busyRef.current = false;
      setBusy(false);
    }
  }

  /** A right code: nothing more is sent from here, and the page moves on. */
  async function finish(result: EmailCodeResult) {
    // Waiting for approval leaves them here, so the form stays usable.
    doneRef.current = result.kind !== 'pending';
    setDone(doneRef.current);
    await onDone(result);
  }

  async function verify(entered: string) {
    if (busyRef.current || doneRef.current || challenge === null || entered.length !== 6) return;
    if (askName && name.trim() === '') {
      setError(t('emailCode.name.required', 'Enter your name.'));
      return;
    }
    busyRef.current = true;
    setBusy(true);
    setError(null);
    try {
      const { data, error: refused, response } = await api.POST('/api/v1/auth/email-code/verify', {
        body: { challenge, code: entered, ...(askName ? { name: name.trim() } : {}) },
      });
      const body = (data ?? {}) as {
        data?: { status?: string };
        requires_2fa_enrollment?: boolean;
        enrollment_token?: string;
        requires_tenant_selection?: boolean;
        memberships?: unknown[];
      };
      if (response.status === 202) {
        await finish(
          body.requires_2fa_enrollment ? { kind: 'enrol', token: body.enrollment_token ?? null } : { kind: 'two-step' }
        );
        return;
      }
      if (response.ok) {
        if (body.data?.status === 'pending_approval') await finish({ kind: 'pending' });
        else if (body.requires_tenant_selection && Array.isArray(body.memberships)) {
          await finish({ kind: 'choose', memberships: body.memberships });
        } else await finish({ kind: 'signed-in' });
        return;
      }
      const details = ((refused ?? {}) as Refusal).details ?? {};
      if (response.status === 422 && details.name === 'required') {
        setAskName(true);
      } else if (response.status === 401) {
        setCode('');
        setAskName(false);
        // The code was right, so another one would not help them.
        if (details.reason === 'access_paused') setError(t('login.error.paused', 'Your access is paused. Ask your workspace’s administrator.'));
        else setError(t('emailCode.wrong', 'That code is not right, or has expired. Check the latest email, or send a new code.'));
      } else if (response.status === 429) {
        setError(t('emailCode.tooMany', 'Too many tries. Wait a while, then try again.'));
      } else if (response.status === 409) {
        setError(t('emailCode.refused', 'This address can’t be used here. Contact the organisation if you think this is wrong.'));
      } else {
        setError(t('emailCode.failed', 'Something went wrong on our side. Try again in a few minutes.'));
      }
    } catch {
      doneRef.current = false;
      setDone(false);
      setError(t('emailCode.failed', 'Something went wrong on our side. Try again in a few minutes.'));
    } finally {
      // After a right code the form stays shut until the page leaves.
      if (!doneRef.current) {
        busyRef.current = false;
        setBusy(false);
      }
    }
  }

  const bot = botCheck ? (
    <TurnstileWidget
      siteKey={botCheck.site_key}
      theme={theme}
      language={language ?? 'en'}
      resetKey={resetKey}
      onToken={setBotToken}
      onError={onBotError}
    />
  ) : null;
  const alert = error !== null && (
    <Alert variant="destructive">
      <AlertDescription className="text-sm">{error}</AlertDescription>
    </Alert>
  );
  const offer = <ReportOffer message={error} />;

  function changeEmail() {
    setChallenge(null);
    onStep?.('email');
    setCode('');
    setAskName(false);
    setError(null);
  }

  // Typing the code, or a right one, means the email came.
  const checkAddress = late && !askName && !done && code === '';
  const suggestion = suggestEmail(email, domains);
  const showDomains = domains.length > 0 && describedBy === undefined && !wide;
  const password = onPassword !== undefined && (
    <p className="text-center text-sm">
      <button type="button" className="font-medium text-link underline hover:text-link/80" onClick={onPassword}>
        {t('emailCode.usePassword', 'Use my password instead')}
      </button>
    </p>
  );

  if (challenge === null) {
    return (
      <form
        noValidate
        className="space-y-4"
        data-testid="email-code-request"
        onSubmit={(event) => {
          event.preventDefault();
          void send();
        }}
      >
        {alert}
        <div className="space-y-2">
          <label htmlFor="email-code-email" className="text-sm font-medium">
            {label ?? t('emailCode.email.label', 'Your email address')}
          </label>
          <Input
            id="email-code-email"
            type="email"
            autoComplete="email"
            dir="ltr"
            className="text-start"
            placeholder={wide && domains.length > 0 ? `name@${domains[0]}` : undefined}
            autoFocus={wide}
            value={email}
            aria-describedby={describedBy ?? (showDomains ? 'email-code-domains' : undefined)}
            onChange={(event) => {
              setEmail(event.target.value);
              onEmailChange?.(event.target.value);
              setError(null);
            }}
          />
          {showDomains && (
            <p id="email-code-domains" className="text-sm text-muted-foreground" data-testid="email-code-domains">
              {t('emailCode.domains.hint', 'Use your {domains} address.', { domains: domainList(domains) })}
            </p>
          )}
          {suggestion !== null && (
            <p className="text-sm" role="status" data-testid="email-code-suggestion">
              <span dir="auto">{t('emailCode.suggestion', 'Did you mean {email}?', { email: inText(suggestion) })}</span>{' '}
              <button
                type="button"
                className="font-medium text-link underline hover:text-link/80"
                onClick={() => {
                  setEmail(suggestion);
                  onEmailChange?.(suggestion);
                  setError(null);
                }}
              >
                {t('emailCode.suggestion.use', 'Use this address')}
              </button>
            </p>
          )}
        </div>
        {bot}
        <div>
          <Button type="submit" className={wide ? 'w-full' : 'w-full sm:w-auto'} disabled={busy}>
            {busy ? t('emailCode.sending', 'Sending…') : wide ? t('emailCode.continue', 'Continue') : t('emailCode.send', 'Email me a code')}
          </Button>
        </div>
        {notSent && password}
        {offer}
      </form>
    );
  }

  return (
    <form
      noValidate
      className="space-y-4"
      data-testid="email-code-verify"
      onSubmit={(event) => {
        event.preventDefault();
        void verify(code);
      }}
    >
      <p className="text-sm text-muted-foreground" role="status">
        {t('emailCode.sent', 'If {email} can be used here, we have sent it a 6-digit code. It works for 10 minutes.', {
          email: inText(email),
        })}
      </p>
      {outside && domains.length > 0 && (
        <Alert variant="info" data-testid="email-code-outside">
          <AlertDescription className="text-sm">
            {t(
              'emailCode.outsideDomains',
              'New accounts here use a {domains} address. If you already have an account with {email}, the code is on its way.',
              { domains: domainList(domains), email: inText(email) }
            )}
          </AlertDescription>
        </Alert>
      )}
      {done && (
        <p className="text-sm text-muted-foreground" role="status" data-testid="email-code-done">
          {t('emailCode.signingIn', 'Signing you in…')}
        </p>
      )}
      {alert}
      {askName ? (
        <div className="space-y-2">
          <label htmlFor="email-code-name" className="text-sm font-medium">
            {t('emailCode.name.label', 'Your full name')}
          </label>
          <Input
            ref={nameRef}
            id="email-code-name"
            autoComplete="name"
            maxLength={120}
            value={name}
            aria-describedby="email-code-name-hint"
            onChange={(event) => {
              setName(event.target.value);
              setError(null);
            }}
          />
          <p id="email-code-name-hint" className="text-sm text-muted-foreground">
            {t('emailCode.name.hint', 'We ask once. What you send goes under this name.')}
          </p>
        </div>
      ) : (
        <OtpInput
          label={t('emailCode.code.label', 'Code from the email')}
          value={code}
          onChange={(value) => {
            setCode(value);
            if (value !== '') setError(null);
          }}
          onComplete={(value) => void verify(value)}
          disabled={busy || done}
          autoFocus
        />
      )}
      {bot}
      {/* In a box of its own: the filled button's margin would replace the space under it. */}
      <div>
        <Button type="submit" className={wide ? 'w-full' : 'w-full sm:w-auto'} disabled={busy || done || code.length !== 6}>
          {busy ? t('emailCode.checking', 'Checking…') : t('emailCode.continue', 'Continue')}
        </Button>
      </div>
      <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
        <Button type="button" variant="outline" disabled={busy || done || wait > 0} onClick={() => void send()}>
          {wait > 0
            ? t('emailCode.resendIn', 'Send a new code in {seconds}s', { seconds: wait })
            : t('emailCode.resend', 'Send a new code')}
        </Button>
        {!checkAddress && (
          <Button type="button" variant="outline" disabled={busy || done} onClick={changeEmail}>
            {t('emailCode.otherEmail', 'Use another email')}
          </Button>
        )}
      </div>
      {checkAddress ? (
        <Alert variant="info" role="status" data-testid="email-code-check-address">
          <AlertDescription className="space-y-3 text-sm">
            <p>{t('emailCode.check.title', 'No code yet? Check that this is your address:')}</p>
            <p className="break-all text-lg font-semibold text-foreground">
              <bdi dir="ltr">{email.trim()}</bdi>
            </p>
            <Button type="button" variant="outline" disabled={busy} onClick={changeEmail}>
              {t('emailCode.check.change', 'Change the address')}
            </Button>
            <p>{t('emailCode.check.junk', 'If it is right, look in your junk or spam folder, then send a new code.')}</p>
          </AlertDescription>
        </Alert>
      ) : (
        !done && <NothingCame />
      )}
      {otherWay && !done && !askName && (
        <p className="text-center text-sm text-muted-foreground" data-testid="email-code-other-way">
          {t('emailCode.otherWay', 'Been here before? Sign in the way you did before.')}
        </p>
      )}
      {!done && password}
      {offer}
    </form>
  );
}
