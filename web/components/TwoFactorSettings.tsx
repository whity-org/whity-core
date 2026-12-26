'use client';

import React, { useCallback, useState, useEffect } from 'react';
import { api } from '@/lib/api/client';
import { Button } from '@whity/ui/button';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Input } from '@/components/ui/input';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { useTranslation, type TranslateFn } from '@whity/features/i18n';
import { IconCheck } from '@tabler/icons-react';
import QRCode from 'react-qr-code';

interface TwoFactorStatus {
  enabled: boolean;
  backup_codes_available: number;
  password_available: boolean;
}

/**
 * A wizard failure is either text the BACKEND supplied — already a sentence,
 * in whatever language it speaks — or one of OURS, recorded as a variant and
 * translated at render time.
 *
 * Recording ours rather than resolving it immediately is what keeps the setup
 * effect off `t`: `t`'s identity changes the moment the translation bundle
 * arrives, so listing it as a dependency would re-run the effect and mint a
 * SECOND TOTP secret under a QR code the user may already have scanned.
 */
type WizardError =
  | { kind: 'none' }
  | { kind: 'backend'; text: string }
  | { kind: 'setup' }
  | { kind: 'fetch' }
  | { kind: 'codeRequired' }
  | { kind: 'expired' }
  | { kind: 'expiredBefore' }
  | { kind: 'tooMany' }
  | { kind: 'verify' };

/** Resolve a {@link WizardError} to the sentence to show. */
function wizardErrorText(t: TranslateFn, error: WizardError): string {
  switch (error.kind) {
    case 'none':
      return '';
    case 'backend':
      return error.text;
    case 'setup':
      return t('twoFactorSetup.error.setup', 'The setup could not start. Try again.');
    case 'fetch':
      return t('twoFactorSetup.error.fetch', 'We couldn’t reach the server. Check your connection and try again.');
    case 'codeRequired':
      return t('twoFactorSetup.error.codeRequired', 'Please enter the verification code');
    case 'expiredBefore':
      return t('twoFactorSetup.error.expiredBefore', 'Time ran out. Sign in again to start the setup.');
    case 'expired':
      return t(
        'twoFactorSetup.error.expired',
        'Time ran out. Sign in again to start the setup, and scan the new code. Delete the entry you just added to the app: it will not work.'
      );
    case 'tooMany':
      return t('twoFactorSetup.error.tooMany', 'Too many wrong codes. Wait a few minutes, then try again.');
    case 'verify':
      return t('twoFactorSetup.error.verify', 'That code did not match. Wait for the next one in the app, and enter it. If the app lists this account twice, use the newest.');
  }
}

/**
 * The same treatment for the settings panel, and for the same reason: its
 * status fetch is a `useCallback` a mount effect depends on, so pulling `t`
 * into it would re-run the fetch — and flash the loading spinner over an
 * already-rendered panel — as soon as the translation bundle arrived.
 */
type SettingsError =
  | { kind: 'none' }
  | { kind: 'backend'; text: string }
  | { kind: 'status' };

/** Resolve a {@link SettingsError} to the sentence to show. */
function settingsErrorText(t: TranslateFn, error: SettingsError): string {
  switch (error.kind) {
    case 'none':
      return '';
    case 'backend':
      return error.text;
    case 'status':
      return t('twoFactorSettings.error.status', 'Failed to fetch 2FA status');
  }
}

/** What the setup wizard reads from an answer: the JSON body, or `{}` when there was none. */
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type WizardBody = Record<string, any>;
interface WizardOutcome {
  ok: boolean;
  body: WizardBody;
  status?: number;
  /** The server refused the code itself, not the session it came with. */
  wrongCode?: boolean;
}

function outcomeOf(response: Response, body: WizardBody): WizardOutcome {
  return {
    ok: response.ok,
    body,
    status: response.status,
    wrongCode: response.headers?.get('X-Auth-Refusal') === 'credentials',
  };
}

async function bearerCall(path: string, token: string | null, init: RequestInit): Promise<WizardOutcome> {
  const response = await fetch(path, {
    ...init,
    headers: {
      ...(init.headers ?? {}),
      'Content-Type': 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      ...(token === null ? {} : { Authorization: `Bearer ${token}` }),
    },
  });
  const body = (await response.json().catch(() => ({}))) as WizardBody;
  return outcomeOf(response, body);
}

interface TwoFactorSetupWizardProps {
  onComplete: (codes: string[]) => void;
  onCancel: () => void;
  /**
   * Bearer token to authenticate setup()/confirm() with INSTEAD of the normal
   * session (via the typed client). Used by the login-time mandatory-enrollment flow
   * (WC-525), where the caller holds a narrowly-scoped `two_factor_enrollment`
   * token (see TokenValidator::validateTwoFactorEnrollmentToken) rather than a
   * full session — there is no session to attach cookies/headers from yet.
   * Null after a provider signed them in: the token is in a cookie then (WHIT-2136).
   */
  bearerToken?: string | null;
}

export const TwoFactorSetupWizard: React.FC<TwoFactorSetupWizardProps> = ({ onComplete, onCancel, bearerToken }) => {
  const t = useTranslation('auth');
  const [step, setStep] = useState<'setup' | 'verify'>('setup');
  const [secret, setSecret] = useState<string>('');
  const [qrCodeUrl, setQrCodeUrl] = useState<string>('');
  const [code, setCode] = useState<string>('');
  const [error, setError] = useState<WizardError>({ kind: 'none' });
  const [loading, setLoading] = useState<boolean>(false);
  const [attempt, setAttempt] = useState(0);
  const [copied, setCopied] = useState(false);
  // On a phone only: the app was opened, and the picture was asked for.
  const [appOpened, setAppOpened] = useState(false);
  const [showScan, setShowScan] = useState(false);

  // The enrollment token is not a session: that call deliberately stays outside
  // the session client (no cookies, no refresh) and carries the bearer instead.
  const callSetup = useCallback(async (): Promise<WizardOutcome> => {
    if (bearerToken !== undefined) {
      return bearerCall('/api/v1/auth/2fa/setup', bearerToken, {
        method: 'POST',
      });
    }
    const { data, error, response } = await api.POST('/api/v1/auth/2fa/setup');
    return outcomeOf(response, ((response.ok ? data : error) ?? {}) as WizardBody);
  }, [bearerToken]);

  const callConfirm = useCallback(
    async (payload: { code: string; secret: string }): Promise<WizardOutcome> => {
      if (bearerToken !== undefined) {
        return bearerCall('/api/v1/auth/2fa/confirm', bearerToken, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
          },
          body: JSON.stringify(payload),
        });
      }
      const { data, error, response } = await api.POST('/api/v1/auth/2fa/confirm', {
        body: payload as never,
      });
      return outcomeOf(response, ((response.ok ? data : error) ?? {}) as WizardBody);
    },
    [bearerToken]
  );

  useEffect(() => {
    const fetchSetup = async () => {
      try {
        const outcome = await callSetup();

        if (!outcome.ok) {
          const errorData = outcome.body;
          // The way in from the sign-in page lasts ten minutes; trying again can't renew it.
          if (bearerToken !== undefined && outcome.status === 401) {
            setError({ kind: 'expiredBefore' });
            return;
          }
          setError(
            errorData.message ? { kind: 'backend', text: errorData.message } : { kind: 'setup' }
          );
          return;
        }

        const data = outcome.body;
        setSecret(data.secret);
        setQrCodeUrl(data.qrCodeUrl);
      } catch {
        setError({ kind: 'fetch' });
      }
    };

    fetchSetup();
  }, [callSetup, attempt, bearerToken]);

  const handleVerify = async () => {
    if (!code.trim()) {
      setError({ kind: 'codeRequired' });
      return;
    }

    setLoading(true);
    setError({ kind: 'none' });

    try {
      const outcome = await callConfirm({ code, secret });

      if (!outcome.ok) {
        const message = outcome.body.message;
        // The server's own sentences for these are short and English only.
        if (outcome.wrongCode) setError({ kind: 'verify' });
        else if (outcome.status === 401) setError({ kind: 'expired' });
        else if (outcome.status === 429) setError({ kind: 'tooMany' });
        else setError(message ? { kind: 'backend', text: message } : { kind: 'verify' });
        setLoading(false);
        return;
      }

      const data = outcome.body;
      onComplete(data.backup_codes);
    } catch {
      setError({ kind: 'verify' });
      setLoading(false);
    }
  };

  const errorText = wizardErrorText(t, error);
  const canOpenApp = qrCodeUrl.startsWith('otpauth:');
  const scanClass = showScan || !canOpenApp ? undefined : 'max-sm:hidden';
  // One filled button at a time on a phone: opening the app, then Next.
  const openFirst = canOpenApp && !appOpened && !showScan;
  const goOn = () => {
    setError({ kind: 'none' });
    setStep('verify');
  };
  const copyKey = () => void navigator.clipboard.writeText(secret).then(() => setCopied(true), () => undefined);

  return (
    <Dialog open={true} onOpenChange={(open) => !open && onCancel()}>
      {/* Only Cancel and the close button leave: a stray tap would throw the secret away, and
          the next try makes another one, so what they just scanned would never match. */}
      <DialogContent
        className="max-h-[90vh] max-w-2xl overflow-y-auto sm:w-[90vw]"
        onInteractOutside={(event) => event.preventDefault()}
        onEscapeKeyDown={(event) => event.preventDefault()}
      >
        <DialogHeader>
          <DialogTitle>
            {t('twoFactorSetup.title', 'Enable Two-Factor Authentication')}
          </DialogTitle>
          <DialogDescription>
            {bearerToken
              ? t('twoFactorSetup.required', 'This workspace asks for a code as well as your password. You set it up once.')
              : t('twoFactorSetup.subtitle', 'Secure your account with two-factor authentication')}
          </DialogDescription>
        </DialogHeader>

        {step === 'setup' && secret === '' && error.kind !== 'none' && (
          <div className="grid gap-4">
            <Alert variant="destructive"><AlertDescription>{errorText}</AlertDescription></Alert>
            {error.kind === 'expiredBefore' ? (
              <Button onClick={onCancel} className="w-full">
                {t('twoFactorSetup.signInAgain', 'Sign in again')}
              </Button>
            ) : (
              <>
                <Button
                  className="w-full"
                  onClick={() => {
                    setError({ kind: 'none' });
                    setAttempt((count) => count + 1);
                  }}
                >
                  {t('twoFactorSetup.retry', 'Try again')}
                </Button>
                <Button variant="outline" onClick={onCancel} className="w-full">
                  {t('twoFactorSetup.cancel', 'Cancel')}
                </Button>
              </>
            )}
          </div>
        )}

        {step === 'setup' && (secret !== '' || error.kind === 'none') && (
          <div className="grid gap-4">
            <p className="text-sm">
              {t(
                'twoFactorSetup.what',
                'You need a code app on your phone, such as Google Authenticator or Microsoft Authenticator. It shows a new 6-digit code every 30 seconds.'
              )}
            </p>
            {/* On the phone itself there is nothing to scan with: opening the app is the way in there,
                and without an app the link does nothing, so that is said first (WHIT-2089). */}
            {canOpenApp && (
              <div className="grid gap-4 sm:hidden">
                <p className="text-sm">
                  {t('twoFactorSetup.installFirst', 'If you don’t have one, install it from your app store first, then come back to this page.')}
                </p>
                <Button asChild variant={openFirst ? 'default' : 'outline'} className="w-full">
                  <a href={qrCodeUrl} onClick={() => setAppOpened(true)}>
                    {t('twoFactorSetup.openApp', 'Open my code app')}
                  </a>
                </Button>
                <p className="text-sm text-muted-foreground">
                  {t('twoFactorSetup.nothingOpened', 'Nothing opened? Copy the key, and paste it in the app where it asks for a setup key.')}
                </p>
                <Button type="button" variant="outline" className="w-full" onClick={copyKey}>
                  {copied ? t('twoFactorSetup.copied', 'Copied') : t('twoFactorSetup.copyKey', 'Copy the key')}
                </Button>
                {!showScan && (
                  <Button type="button" variant="ghost" className="w-full" onClick={() => setShowScan(true)}>
                    {t('twoFactorSetup.otherDevice', 'My code app is on another phone')}
                  </Button>
                )}
              </div>
            )}
            <div className={scanClass}>
              <p className="text-sm font-medium mb-2">
                {t('twoFactorSetup.scan.label', 'Scan with your authenticator app:')}
              </p>
              {qrCodeUrl && (
                <div className="flex justify-center">
                  <QRCode
                    value={qrCodeUrl}
                    size={200}
                    level="H"
                    className="border border-border rounded p-2"
                  />
                </div>
              )}
            </div>
            <div className={scanClass}>
              <p className="text-sm text-muted-foreground mb-2">
                {t('twoFactorSetup.manual.label', "Can't scan? Enter this code manually:")}
              </p>
              <div className="flex items-center gap-2">
                <code
                  className="flex-1 bg-muted p-2 rounded text-sm font-mono break-all cursor-pointer hover:bg-muted/80 select-all"
                  title={secret}>
                  {secret}
                </code>
                <Button
                  type="button"
                  variant="outline"
                  className="shrink-0"
                  disabled={secret === ''}
                  onClick={copyKey}
                >
                  {copied ? t('twoFactorSetup.copied', 'Copied') : t('twoFactorSetup.copy', 'Copy')}
                </Button>
              </div>
            </div>
            <Button
              onClick={goOn}
              disabled={secret === ''}
              className={openFirst ? 'w-full max-sm:hidden' : 'w-full'}
            >
              {t('twoFactorSetup.next', 'Next')}
            </Button>
            {openFirst && (
              <Button variant="outline" className="w-full sm:hidden" onClick={goOn}>
                {t('twoFactorSetup.added', 'I added it, go on')}
              </Button>
            )}
            <Button
              variant="outline"
              onClick={onCancel}
              className="w-full"
            >
              {t('twoFactorSetup.cancel', 'Cancel')}
            </Button>
          </div>
        )}

        {step === 'verify' && (
          <form
            className="grid gap-4"
            onSubmit={(event) => {
              event.preventDefault();
              void handleVerify();
            }}
          >
            <div>
              <label htmlFor="two-step-setup-code" className="block text-sm font-medium mb-2">
                {t(
                  'twoFactorSetup.code.label',
                  'Enter the 6-digit code from your authenticator app:'
                )}
              </label>
              <Input
                id="two-step-setup-code"
                type="text"
                inputMode="numeric"
                autoComplete="one-time-code"
                autoFocus
                dir="ltr"
                value={code}
                onChange={(e) => setCode(e.target.value.replace(/\D/g, '').slice(0, 6))}
                placeholder="000000"
                maxLength={6}
                className="text-center text-2xl tracking-widest h-12"
              />
            </div>
            {errorText && <Alert variant="destructive"><AlertDescription>{errorText}</AlertDescription></Alert>}
            {bearerToken && error.kind === 'expired' && (
              <Button type="button" onClick={onCancel} className="w-full">
                {t('twoFactorSetup.signInAgain', 'Sign in again')}
              </Button>
            )}
            {!(bearerToken && error.kind === 'expired') && (
              <Button
                type="submit"
                disabled={loading || code.length !== 6}
                className="w-full"
              >
                {loading
                  ? t('twoFactorSetup.submit.pending', 'Verifying...')
                  : t('twoFactorSetup.submit', 'Verify')}
              </Button>
            )}
            <Button
              type="button"
              variant="outline"
              onClick={() => setStep('setup')}
              className="w-full"
            >
              {t('twoFactorSetup.back', 'Back')}
            </Button>
          </form>
        )}
      </DialogContent>
    </Dialog>
  );
};

/** What the person typed to prove it is them. */
type TwoFactorProof = { code: string } | { password: string };

/** Why the server refused a proof, or `failed` for anything else that went wrong. */
type ProofRefusal = 'required' | 'invalid' | 'throttled' | 'failed';

/** Read the server's refusal into the words the dialog shows. */
function proofRefusalOf(error: unknown): ProofRefusal {
  const body = error as { details?: { reason?: string } } | undefined;
  switch (body?.details?.reason) {
    case 'proof_required':
      return 'required';
    case 'proof_invalid':
      return 'invalid';
    case 'throttled':
      return 'throttled';
    default:
      return 'failed';
  }
}

interface TwoFactorProofDialogProps {
  title: string;
  /** Names what will happen, so nobody confirms this without knowing. */
  consequence: string;
  submitLabel: string;
  pendingLabel: string;
  /** Said when the request failed for a reason other than the proof. */
  failureText: string;
  destructive: boolean;
  /** Offer the password as well as a code. False for accounts that have none. */
  passwordAvailable: boolean;
  /** Send the proof; resolves to null when the change went through. */
  onSubmit: (proof: TwoFactorProof) => Promise<ProofRefusal | null>;
  onCancel: () => void;
}

/**
 * Asks for fresh proof before a change to the second factor. The server refuses
 * these changes without it; this is where the person gives it.
 */
const TwoFactorProofDialog: React.FC<TwoFactorProofDialogProps> = ({
  title,
  consequence,
  submitLabel,
  pendingLabel,
  failureText,
  destructive,
  passwordAvailable,
  onSubmit,
  onCancel,
}) => {
  const t = useTranslation('auth');
  const [mode, setMode] = useState<'code' | 'password'>('code');
  const [value, setValue] = useState<string>('');
  const [pending, setPending] = useState<boolean>(false);
  const [refusal, setRefusal] = useState<ProofRefusal | null>(null);

  const switchMode = (next: 'code' | 'password') => {
    setMode(next);
    setValue('');
    setRefusal(null);
  };

  const handleSubmit = async (event: React.FormEvent) => {
    event.preventDefault();
    setPending(true);
    setRefusal(null);
    const outcome = await onSubmit(mode === 'code' ? { code: value.trim() } : { password: value });
    // On success the parent closes this dialog, so only a refusal has more to do.
    if (outcome !== null) {
      setRefusal(outcome);
      setValue('');
      setPending(false);
    }
  };

  const refusalText = (() => {
    switch (refusal) {
      case null:
        return '';
      case 'required':
        return t('twoFactorSettings.proof.error.required', 'Enter a code or your password to continue.');
      case 'invalid':
        return mode === 'code'
          ? t(
              'twoFactorSettings.proof.error.invalidCode',
              'That code is not correct. A code works only once, so if you just used this one, wait for the next.'
            )
          : t('twoFactorSettings.proof.error.invalidPassword', 'That password is not correct.');
      case 'throttled':
        return t('twoFactorSettings.proof.error.throttled', 'Too many wrong tries. Wait a while and try again.');
      case 'failed':
        return failureText;
    }
  })();

  const fieldLabel =
    mode === 'code'
      ? t('twoFactorSettings.proof.code.label', 'Authenticator code or backup code')
      : t('twoFactorSettings.proof.password.label', 'Your password');

  return (
    <Dialog open={true} onOpenChange={(open) => !open && onCancel()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>{consequence}</DialogDescription>
        </DialogHeader>
        <form onSubmit={handleSubmit} className="space-y-4">
          <div>
            <label htmlFor="two-factor-proof" className="block text-sm font-medium mb-2">
              {fieldLabel}
            </label>
            <Input
              id="two-factor-proof"
              key={mode}
              type={mode === 'code' ? 'text' : 'password'}
              autoComplete={mode === 'code' ? 'one-time-code' : 'current-password'}
              autoFocus
              dir="ltr"
              value={value}
              onChange={(e) => setValue(e.target.value)}
            />
            {passwordAvailable && (
              <button
                type="button"
                className="mt-2 text-sm text-link underline-offset-4 hover:underline"
                onClick={() => switchMode(mode === 'code' ? 'password' : 'code')}
              >
                {mode === 'code'
                  ? t('twoFactorSettings.proof.usePassword', 'Use my password instead')
                  : t('twoFactorSettings.proof.useCode', 'Use a code instead')}
              </button>
            )}
          </div>
          {refusalText && (
            <Alert variant="destructive">
              <AlertDescription>{refusalText}</AlertDescription>
            </Alert>
          )}
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onCancel} disabled={pending}>
              {t('twoFactorSettings.confirm.cancel', 'Cancel')}
            </Button>
            <Button
              type="submit"
              variant={destructive ? 'destructive' : 'default'}
              disabled={pending || value.trim() === ''}
            >
              {pending ? pendingLabel : submitLabel}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
};

export const TwoFactorSettings: React.FC = () => {
  const t = useTranslation('auth');
  const [enabled, setEnabled] = useState<boolean>(false);
  const [backupCodesAvailable, setBackupCodesAvailable] = useState<number>(0);
  const [loading, setLoading] = useState<boolean>(true);
  const [showWizard, setShowWizard] = useState<boolean>(false);
  const [error, setError] = useState<SettingsError>({ kind: 'none' });
  const [statusMessage, setStatusMessage] = useState<string>('');
  const [passwordAvailable, setPasswordAvailable] = useState<boolean>(false);
  const [proofFor, setProofFor] = useState<'disable' | 'regenerate' | null>(null);

  const fetchStatus = useCallback(async () => {
    setLoading(true);
    setError({ kind: 'none' });

    try {
      const { data: statusData, error: statusError, response } = await api.GET('/api/v1/auth/2fa/status');

      if (!response.ok) {
        const errorData = (statusError ?? {}) as { message?: string };
        setError(
          errorData.message ? { kind: 'backend', text: errorData.message } : { kind: 'status' }
        );
        return;
      }

      const data = statusData as unknown as TwoFactorStatus;
      setEnabled(data.enabled);
      setBackupCodesAvailable(data.backup_codes_available);
      setPasswordAvailable(data.password_available);
    } catch {
      setError({ kind: 'status' });
    } finally {
      setLoading(false);
    }
  }, []);

  const sendProof = (
    path: '/api/v1/auth/2fa/disable' | '/api/v1/auth/2fa/regenerate-codes',
    proof: TwoFactorProof
  ) =>
    api.POST(path, { body: proof as never });

  const handleDisable = async (proof: TwoFactorProof): Promise<ProofRefusal | null> => {
    setError({ kind: 'none' });
    setStatusMessage('');

    try {
      const { error, response } = await sendProof('/api/v1/auth/2fa/disable', proof);

      if (!response.ok) {
        return proofRefusalOf(error);
      }

      setProofFor(null);
      setEnabled(false);
      setBackupCodesAvailable(0);
      setStatusMessage(
        t('twoFactorSettings.disable.success', 'Two-factor authentication has been disabled.')
      );
      return null;
    } catch {
      return 'failed';
    }
  };

  const handleRegenerateCodes = async (proof: TwoFactorProof): Promise<ProofRefusal | null> => {
    setError({ kind: 'none' });
    setStatusMessage('');

    try {
      const { data: codesData, error, response } = await sendProof('/api/v1/auth/2fa/regenerate-codes', proof);

      if (!response.ok) {
        return proofRefusalOf(error);
      }

      const data = (codesData ?? {}) as { backup_codes: string[] };

      // Auto-download backup codes
      const text = data.backup_codes.join('\n');
      const element = document.createElement('a');
      element.setAttribute(
        'href',
        'data:text/plain;charset=utf-8,' + encodeURIComponent(text)
      );
      element.setAttribute('download', 'whity-backup-codes.txt');
      element.click();

      setProofFor(null);
      setBackupCodesAvailable(data.backup_codes.length);
      setStatusMessage(
        t('twoFactorSettings.regenerate.success', 'Backup codes regenerated and downloaded.')
      );
      return null;
    } catch {
      return 'failed';
    }
  };

  const handleWizardComplete = async (codes: string[]) => {
    setShowWizard(false);

    // Auto-download backup codes
    const text = codes.join('\n');
    const element = document.createElement('a');
    element.setAttribute(
      'href',
      'data:text/plain;charset=utf-8,' + encodeURIComponent(text)
    );
    element.setAttribute('download', 'whity-backup-codes.txt');
    element.click();

    // Refetch status
    await fetchStatus();
  };

  // Fetch status on mount
  useEffect(() => {
    void (async () => {
      await fetchStatus();
    })();
  }, [fetchStatus]);

  const errorText = settingsErrorText(t, error);

  if (loading) {
    return (
      <div className="max-w-md mx-auto p-6">
        <div className="flex justify-center">
          <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-primary"></div>
        </div>
      </div>
    );
  }

  return (
    <div className="max-w-md mx-auto p-6">
      {/* aria-live region for status announcements */}
      <div aria-live="polite" aria-atomic="true" className="sr-only">
        {statusMessage}
      </div>

      {errorText && (
        <Alert variant="destructive" className="mb-4">
          <AlertDescription>{errorText}</AlertDescription>
        </Alert>
      )}

      <div className="bg-muted rounded-lg p-4 mb-4 border border-border">
        <div className="flex items-center gap-2 mb-2">
          {enabled ? (
            <>
              <IconCheck className="w-5 h-5 text-success" />
              <span className="font-semibold text-success">
                {t('twoFactorSettings.status.enabled', 'Enabled')}
              </span>
            </>
          ) : (
            <span className="font-semibold text-foreground">
              {t('twoFactorSettings.status.notEnabled', 'Not Enabled')}
            </span>
          )}
        </div>
        <p className="text-sm text-muted-foreground">
          {enabled
            ? t(
                'twoFactorSettings.status.description.enabled',
                'Two-Factor Authentication is currently enabled'
              )
            : t(
                'twoFactorSettings.status.description.disabled',
                'Two-Factor Authentication is not currently enabled'
              )}
        </p>
      </div>

      {enabled && (
        <div className="bg-card rounded-lg p-4 mb-4 border border-border">
          {/*
            NOT translated, deliberately: the count is wrapped in <strong> mid-
            sentence, and `t()` returns a string — so keeping the emphasis would
            mean handing a translator three fragments in English word order,
            which is worse than leaving the sentence in English. It also has no
            plural form ("You have 1 backup codes available"). Both need the
            markup pulled out of the sentence first; tracked separately.
          */}
          <p className="text-sm text-card-foreground">
            You have <strong>{backupCodesAvailable}</strong> backup codes available
          </p>
          <p className="text-xs text-muted-foreground mt-1">
            {t(
              'twoFactorSettings.backupCodes.hint',
              'Use these codes if you lose access to your authenticator app'
            )}
          </p>
        </div>
      )}

      <div className="space-y-3">
        {!enabled && (
          <Button
            onClick={() => setShowWizard(true)}
            className="w-full"
          >
            {t('twoFactorSettings.enable', 'Enable 2FA')}
          </Button>
        )}

        {enabled && (
          <>
            <Button
              variant="secondary"
              onClick={() => setProofFor('regenerate')}
              className="w-full"
            >
              {t('twoFactorSettings.regenerate', 'Regenerate Backup Codes')}
            </Button>
            <Button
              variant="destructive"
              onClick={() => setProofFor('disable')}
              className="w-full"
            >
              {t('twoFactorSettings.disable', 'Disable 2FA')}
            </Button>
          </>
        )}
      </div>

      {proofFor === 'disable' && (
        <TwoFactorProofDialog
          title={t('twoFactorSettings.disable.confirm.title', 'Disable Two-Factor Authentication?')}
          consequence={t(
            'twoFactorSettings.disable.proof.body',
            'Anyone who has your password will be able to sign in without a code, and your backup codes stop working. Confirm it is you to continue.'
          )}
          submitLabel={t('twoFactorSettings.disable', 'Disable 2FA')}
          pendingLabel={t('twoFactorSettings.disable.pending', 'Disabling...')}
          failureText={t('twoFactorSettings.error.disable', 'Failed to disable 2FA')}
          destructive
          passwordAvailable={passwordAvailable}
          onSubmit={handleDisable}
          onCancel={() => setProofFor(null)}
        />
      )}

      {proofFor === 'regenerate' && (
        <TwoFactorProofDialog
          title={t('twoFactorSettings.regenerate.confirm.title', 'Regenerate Backup Codes?')}
          consequence={t(
            'twoFactorSettings.regenerate.proof.body',
            'Your current backup codes stop working and new ones download to this device. Confirm it is you to continue.'
          )}
          submitLabel={t('twoFactorSettings.regenerate.confirm.submit', 'Regenerate Codes')}
          pendingLabel={t('twoFactorSettings.regenerate.pending', 'Regenerating...')}
          failureText={t('twoFactorSettings.error.regenerate', 'Failed to regenerate backup codes')}
          destructive={false}
          passwordAvailable={passwordAvailable}
          onSubmit={handleRegenerateCodes}
          onCancel={() => setProofFor(null)}
        />
      )}

      {showWizard && (
        <TwoFactorSetupWizard
          onComplete={handleWizardComplete}
          onCancel={() => setShowWizard(false)}
        />
      )}
    </div>
  );
};
