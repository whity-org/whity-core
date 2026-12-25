'use client';

import { Suspense, useContext, useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import type { WorkspaceBrand } from '@/lib/branding-context';
import { AuthCardPage } from '@/components/auth/auth-card-page';
import { PublicShell } from '@/components/auth/public-shell';
import { Button } from '@whity/ui/button';
import { Input } from '@/components/ui/input';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { LanguageContext, useLanguageCode, useTranslation } from '@whity/features/i18n';
import { api } from '@/lib/api/client';
import { useOptionalAuth } from '@/lib/auth-context';
import { SsoLoginButtons } from '@/components/sso-login-buttons';
import { isCustomerAreaPath, rememberCustomerAreaReturn } from '@/lib/customer-area-return';
import { TwoFactorSetupWizard } from '@/components/TwoFactorSettings';
import { downloadBackupCodes } from '@/lib/backup-codes';
import { useHomePath } from '@/lib/branding-context';
import { NAME_MAX_LENGTH } from '@/lib/my-name';
import { openPage } from '@/lib/open-page';
import { PASSWORD_MIN_LENGTH } from '@/lib/password-policy';

/**
 * Invitation landing page (WHIT-417). This is where the link a tenant
 * administrator sent lands — INVITATION_ACCEPT_URL points here.
 *
 * Mirrors web/app/reset-password/page.tsx (Suspense-wrapped useSearchParams,
 * the X-Requested-With CSRF header, credentials:
 * 'include'), with the one difference that decides this screen's shape: the
 * invitee MAY ALREADY HAVE AN ACCOUNT, in another tenant. So the page asks the
 * backend first and renders one of two quite different things:
 *
 *   requires_password  → choose a password; accepting creates the profile.
 *   !requires_password → a single confirm button. Somebody who already has a
 *                        password must never be asked to invent a second one,
 *                        and accepting does not touch the one they have.
 *
 * WHIT-1980: a new person also says what they want to be called, and is in as
 * soon as they have chosen a password. The server decides that: only for the
 * account this emailed link has just made. Everybody else still signs in at
 * /login, where an existing account's own password, 2FA and tenant-selection
 * prompt all apply. Where the workspace wants a second step, that comes first.
 *
 * Public + unauthenticated: an invitee has no session, and in the case this
 * feature exists for may have no account at all.
 *
 * Direction-agnostic by construction: no physical margins or alignment, so the
 * whole screen mirrors from <html dir> alone (see lib/direction-context.tsx).
 */

type Status = 'loading' | 'form' | 'secondStep' | 'entering' | 'accepted' | Problem;

/**
 * Why it stopped, each in its own words (WHIT-1749): a link that is wrong, used,
 * expired, replaced, withdrawn or closed; the workspace's answer; and `busy` and
 * `failed`, which say nothing about the link and can be tried again.
 */
type Problem = 'unknown' | 'used' | 'expired' | 'replaced' | 'withdrawn' | 'closed' | 'suspended' | 'seats' | 'busy' | 'failed';

const CODES: Record<string, Problem> = {
  invitation_unknown: 'unknown',
  invitation_used: 'used',
  invitation_expired: 'expired',
  invitation_replaced: 'replaced',
  invitation_withdrawn: 'withdrawn',
  invitation_closed: 'closed',
  suspended: 'suspended',
  seat_limit: 'seats',
};

function problemOf(status: number, body: unknown): Problem {
  if (status === 429) return 'busy';
  const code = (body as { details?: { code?: unknown } } | undefined)?.details?.code;
  return (typeof code === 'string' ? CODES[code] : undefined) ?? (status === 404 || status === 400 ? 'unknown' : 'failed');
}

interface InvitationPreview {
  email: string;
  tenantName: string;
  /** The same name by language, when the workspace gave more than one. */
  tenantNames: Record<string, string>;
  requiresPassword: boolean;
  /** The address has an account; with `requiresPassword`, one somebody else made. */
  existingAccount: boolean;
  /** Whether the person signed in on this browser is the one invited. */
  reader: 'invitee' | 'other' | null;
  /** Only for the invitee themself, once signed in. */
  tenantId: number | null;
  /** False when the server signs people in only through its identity provider (WHIT-1168). */
  passwordSignIn: boolean;
  inviterName: string | null;
  roleName: string | null;
  /** From a plugin's list for private chats (WHIT-1749). */
  forChats: boolean;
}

/**
 * The page opens in the email's language (`lang` in its link) for somebody who
 * isn't signed in: this is often their first visit, so nothing else says it.
 * They can still switch, and a person's own setting is never touched.
 */
function useLinkLanguage(wanted: string | null, signedIn: boolean | null) {
  const language = useContext(LanguageContext);
  const applied = useRef(false);
  useEffect(() => {
    if (applied.current || !language || language.isLoading || signedIn === null) return;
    applied.current = true;
    if (!signedIn && wanted !== null && wanted !== language.currentLanguage && language.availableLanguages.some((l) => l.code === wanted)) {
      void language.setLanguage(wanted).catch(() => undefined);
    }
  }, [language, signedIn, wanted]);
}

function AcceptInvitationInner() {
  const searchParams = useSearchParams();
  const token = searchParams.get('token');
  const t = useTranslation('auth');
  const auth = useOptionalAuth();
  const readerLanguage = useLanguageCode();
  useLinkLanguage(searchParams.get('lang'), auth?.isLoading ? null : Boolean(auth?.user));

  const [status, setStatus] = useState<Status>(token ? 'loading' : 'unknown');
  const [invitation, setInvitation] = useState<InvitationPreview | null>(null);
  const [name, setName] = useState('');
  const [enrollmentToken, setEnrollmentToken] = useState('');
  const [passwordKept, setPasswordKept] = useState(false);
  const homePath = useHomePath();
  const [password, setPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const previewStarted = useRef(false);
  const [areaPath, setAreaPath] = useState<string | null>(null);
  /** WHIT-1534: the workspace's brand, for an invitation to a customer's account. */
  const [areaBrand, setAreaBrand] = useState<WorkspaceBrand | null>(null);

  // The preview fetch is declared INSIDE the effect and guarded by a ref, the
  // same shape verify-email/page.tsx uses: it keeps every setState indirect
  // (the lint rule against synchronous setState in an effect) and stops a
  // second mount in development from asking twice.
  useEffect(() => {
    if (!token) {
      return;
    }
    if (previewStarted.current) {
      return;
    }
    previewStarted.current = true;

    void (async () => {
      try {
        const { data: body, error: failure, response } = await api.GET('/api/v1/invitations/accept', {
          params: { query: { token } },
        });
        if (!response.ok) {
          setStatus(problemOf(response.status, failure));
          return;
        }
        const data = (body as { data?: Record<string, unknown> } | undefined)?.data;
        // What the inviter calls them, to start from; theirs to change.
        setName(typeof data?.suggested_name === 'string' ? data.suggested_name : '');
        setInvitation({
          email: typeof data?.email === 'string' ? data.email : '',
          tenantName: typeof data?.tenant_name === 'string' ? data.tenant_name : '',
          tenantNames: (data?.tenant_names ?? {}) as Record<string, string>,
          requiresPassword: data?.requires_password === true,
          existingAccount: data?.existing_account === true || data?.requires_password !== true,
          reader: data?.reader === 'invitee' || data?.reader === 'other' ? data.reader : null,
          tenantId: typeof data?.tenant_id === 'number' ? data.tenant_id : null,
          passwordSignIn: data?.password_sign_in !== false,
          inviterName: typeof data?.inviter_name === 'string' ? data.inviter_name : null,
          roleName: typeof data?.role_name === 'string' ? data.role_name : null,
          forChats: data?.for_chats === true,
        });
        // WHIT-1428: an invitation to a customer's account lands on its Home,
        // also after a sign-in provider's round trip.
        const path = typeof data?.customer_area_path === 'string' && isCustomerAreaPath(data.customer_area_path) ? data.customer_area_path : null;
        if (path !== null) {
          setAreaPath(path);
          rememberCustomerAreaReturn(path);
          // WHIT-1534: the page wears the workspace's brand, as its customer
          // area does. Without it the page still works, in the host's brand.
          const handle = path.slice(2).split('/')[0];
          try {
            const { data: area, response: areaResponse } = await api.GET('/api/v1/customer-area/{handle}', {
              params: { path: { handle } },
            });
            const brand = (area as { data?: { workspace?: { brand?: WorkspaceBrand } } } | undefined)?.data?.workspace?.brand;
            if (areaResponse.ok && brand) setAreaBrand(brand);
          } catch {
            // The host's brand, then.
          }
        }
        setStatus('form');
      } catch {
        setStatus('failed');
      }
    })();
  }, [token]);

  // WHIT-2025: the inviter's list says when the link was opened. The page tells
  // it, since mail filters fetch links too. Not when somebody else is signed in
  // here: that is often the inviter, looking at their own link.
  const openedTold = useRef(false);
  const toTell = status === 'form' && invitation !== null && invitation.reader !== 'other';
  useEffect(() => {
    if (!toTell || !token || openedTold.current) return;
    openedTold.current = true;
    void api.POST('/api/v1/invitations/opened', { body: { token } }).catch(() => undefined);
  }, [toTell, token]);

  const tooMany = t('acceptInvitation.problem.busy', 'There were too many tries from your network, so your invitation wasn’t checked. Wait a few minutes and try again.');
  const notReached = t('acceptInvitation.problem.failed', 'We couldn’t check your invitation just now. The problem is on our side or in your connection, not in your link. Try again.');
  const tooLong = t('acceptInvitation.error.tooLong', 'This password is too long. Choose a shorter one');
  const problems: Record<Problem, string> = {
    unknown: t('acceptInvitation.problem.unknown', 'This isn’t an invitation link we know. Open it from the email again, or copy all of it. If it still doesn’t open, ask whoever invited you for a new one.'),
    used: t('acceptInvitation.problem.used', 'This invitation has already been accepted. Sign in to continue.'),
    expired: t('acceptInvitation.problem.expired', 'This invitation has expired. Ask whoever invited you for a new one.'),
    replaced: t('acceptInvitation.problem.replaced', 'There is a newer invitation than this one. Use the link in the latest email.'),
    withdrawn: t('acceptInvitation.problem.withdrawn', 'This invitation was withdrawn or declined. Ask whoever invited you for a new one.'),
    closed: t('acceptInvitation.problem.closed', 'This invitation can’t be used any more. Ask the workspace for a new one.'),
    suspended: t('acceptInvitation.suspended', 'Your access to this workspace is suspended. Ask one of its administrators to give it back, then open the link again.'),
    seats: t('acceptInvitation.problem.seats', 'This workspace has reached its staff limit. Ask an administrator to make room, then open the link again.'),
    busy: tooMany,
    failed: notReached,
  };

  const handleSubmit = async (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    setError(null);

    if (!token || invitation === null) {
      setStatus('unknown');
      return;
    }

    if (invitation.requiresPassword) {
      if (name.trim() === '') {
        setError(t('acceptInvitation.error.name', 'Write what you want to be called'));
        return;
      }
      if (password.length < PASSWORD_MIN_LENGTH) {
        setError(t('acceptInvitation.error.tooShort', 'Password must be at least 12 characters'));
        return;
      }
      // Counted as the server counts: an Arabic letter takes two of the 72.
      if (new TextEncoder().encode(password).length > 72) {
        setError(tooLong);
        return;
      }
      if (password !== confirmPassword) {
        setError(t('acceptInvitation.error.mismatch', 'Passwords do not match'));
        return;
      }
    }

    setSubmitting(true);
    try {
      // The client sends the CSRF header (WC-160) on state-changing requests.
      const { data: accepted, error: failure, response } = await api.POST('/api/v1/invitations/accept', {
        // A new account starts in the language this page was read in.
        body: { token, ...(invitation.requiresPassword ? { password, name } : {}), ...(readerLanguage ? { language: readerLanguage } : {}) },
      });

      if (response.status === 200) {
        const answer = (accepted as { data?: { signed_in?: boolean; enrollment_token?: string; password_kept?: boolean } } | undefined)?.data;
        if (answer?.signed_in === true) {
          // A full load: whoever was signed in here before is gone from every part of the app.
          setStatus('entering');
          openPage(areaPath ?? homePath);
          return;
        }
        if (typeof answer?.enrollment_token === 'string') {
          setEnrollmentToken(answer.enrollment_token);
          setStatus('secondStep');
          return;
        }
        // Signed in already: the new workspace joins the switcher in every tab.
        if (auth?.user) await auth.sessionChanged({ here: false });
        setPasswordKept(answer?.password_kept === true);
        setStatus('accepted');
        return;
      }
      if (response.status === 422) {
        // By its code, never the server's own sentence: that is English only.
        const details = (failure as { details?: { code?: string; field?: string } } | undefined)?.details;
        setError(
          details?.field === 'name'
            ? t('acceptInvitation.error.nameWords', 'Write your name with letters')
            : details?.code === 'password_known'
              ? t('acceptInvitation.error.known', 'Many people use this password, or it has leaked somewhere. Choose another one')
              : details?.code === 'password_long'
                ? tooLong
                : t('acceptInvitation.error.weak', 'Please choose a stronger password')
        );
        return;
      }

      const problem = problemOf(response.status, failure);
      if (problem === 'busy' || problem === 'failed') {
        // The invitation still stands, and so does what they typed.
        setError(problem === 'busy' ? tooMany : notReached);
        return;
      }
      setStatus(problem);
    } catch {
      setError(notReached);
    } finally {
      setSubmitting(false);
    }
  };

  const workspace = invitation?.tenantNames[String(readerLanguage ?? 'en').slice(0, 2)] || (invitation?.tenantName ?? '');
  const signInPath = areaPath !== null ? `/login?next=${encodeURIComponent(areaPath)}` : '/login';
  // Their own session goes on, unless they have just chosen a new password.
  const joinedHere = invitation?.reader === 'invitee' && !invitation.requiresPassword && Boolean(auth?.user) ? invitation.tenantId : null;
  const ownRole = invitation?.reader === 'invitee' ? (auth?.memberships.find((m) => m.tenant_id === invitation.tenantId)?.role ?? null) : null;
  const somebodyElse = invitation?.reader === 'other' && Boolean(auth?.user);
  // Never their address: whoever opened this page may be somebody else.
  const ownName = auth?.user?.display_name?.trim() ?? '';
  const signedInName = ownName === '' || ownName.includes('@') ? null : ownName;
  // WHIT-1534: an invitation to a customer's own account reads as one, not as
  // joining a workspace's staff with a role.
  const customer = areaPath !== null;

  const stopped = status !== 'loading' && status !== 'form' && status !== 'secondStep' && status !== 'entering' && status !== 'accepted';
  const title = stopped
    ? t('acceptInvitation.problem.title', 'Your invitation')
    : customer
      ? workspace !== ''
        ? t('acceptInvitation.customer.title', 'Your account with {workspace}', { workspace })
        : t('acceptInvitation.customer.titlePlain', 'Your account')
      : t('acceptInvitation.title', 'Accept your invitation');
  const description = stopped
    ? undefined
    : status === 'secondStep'
      ? t('acceptInvitation.subtitle.secondStep', 'One more step: this workspace asks for a second step when you sign in')
    : status === 'accepted' || status === 'entering'
      ? t('acceptInvitation.subtitle.accepted', 'You are all set')
      : customer && invitation?.forChats
        ? t('acceptInvitation.customer.subtitleChats', 'Read announcements and get messages in one place.')
      : customer
        ? t('acceptInvitation.customer.subtitle', 'See your bookings, bills and messages in one place.')
        : workspace !== ''
          ? t('acceptInvitation.subtitle.workspace', 'You have been invited to join a workspace')
          : t('acceptInvitation.subtitle', 'Join the workspace you were invited to');
  const content = (
    <>
      {status === 'loading' && (
        <p className="text-sm text-center text-muted-foreground">
          {t('acceptInvitation.loading', 'Checking your invitation…')}
        </p>
      )}

      {status === 'form' && invitation !== null && (
        <form onSubmit={handleSubmit} className="space-y-4" data-testid="accept-invitation-form">
          {error && (
            <Alert variant="destructive">
              <AlertDescription>{error}</AlertDescription>
            </Alert>
          )}

          {customer ? (
            <Alert>
              <AlertDescription data-testid="invitation-customer-summary">
                {invitation.requiresPassword
                  ? t('acceptInvitation.customer.summaryNew', 'This account is for {email}. Choose a password to open it.', { email: invitation.email })
                  : t('acceptInvitation.customer.summaryExisting', 'This account is for {email}.', { email: invitation.email })}
              </AlertDescription>
            </Alert>
          ) : (
          <Alert>
            <AlertDescription>
              {workspace !== ''
                ? t('acceptInvitation.summary.workspace', 'You have been invited to join {workspace} as {email}.', {
                    workspace,
                    email: invitation.email,
                  })
                : t('acceptInvitation.summary', 'You have been invited to join as {email}.', {
                    email: invitation.email,
                  })}
              {invitation.inviterName !== null && (
                <span className="mt-1 block" data-testid="invitation-inviter">
                  {t('acceptInvitation.invitedBy', 'Invited by {name}.', { name: invitation.inviterName })}
                </span>
              )}
              {(ownRole !== null || invitation.roleName !== null) && (
                <span className="mt-1 block" data-testid="invitation-role">
                  {ownRole !== null
                    ? t('acceptInvitation.alreadyIn', 'You are in this workspace already. Your role: {role}. Accepting changes nothing.', { role: ownRole })
                    : invitation.existingAccount
                      ? t('acceptInvitation.role.offered', 'The role in this invitation: {role}.', { role: invitation.roleName ?? '' })
                      : t('acceptInvitation.role', 'Your role: {role}.', { role: invitation.roleName ?? '' })}
                </span>
              )}
            </AlertDescription>
          </Alert>
          )}

          {somebodyElse && (
            <p className="text-sm text-muted-foreground" data-testid="invitation-somebody-else">
              {signedInName !== null
                ? t('acceptInvitation.somebodyElse', '{name} is signed in on this browser. This invitation is for {email}.', { name: signedInName, email: invitation.email })
                : t('acceptInvitation.somebodyElse.unnamed', 'Somebody else is signed in on this browser. This invitation is for {email}.', { email: invitation.email })}
            </p>
          )}

          {!invitation.passwordSignIn ? (
            // Accept by signing in: the provider brings them back, the
            // invitation is accepted for the address it went to, and they
            // land in the workspace (WHIT-1168).
            <div className="space-y-3" data-testid="accept-invitation-provider">
              <p className="text-sm text-muted-foreground">
                {t(
                  'acceptInvitation.providerOnly',
                  'Continue to accept. If you are new, this also creates your account.'
                )}
              </p>
              <SsoLoginButtons invite={token ?? undefined} />
            </div>
          ) : invitation.requiresPassword ? (
            <>
              {invitation.existingAccount && (
                <p className="text-sm text-muted-foreground">
                  {t(
                    'acceptInvitation.accountMade',
                    'An account with this address was already made for you. The password you choose here replaces the one it has, everywhere you use it.'
                  )}
                </p>
              )}
              <div className="space-y-2">
                <label htmlFor="name" className="text-sm font-medium">
                  {t('acceptInvitation.name.label', 'What do you want to be called?')}
                </label>
                <Input
                  id="name"
                  autoComplete="name"
                  dir="auto"
                  maxLength={NAME_MAX_LENGTH}
                  value={name}
                  onChange={(e) => {
                    setName(e.target.value);
                    if (error) setError(null);
                  }}
                  disabled={submitting}
                />
              </div>
              <div className="space-y-2">
                <label htmlFor="password" className="text-sm font-medium">
                  {t('acceptInvitation.password.label', 'Choose a password')}
                </label>
                <Input
                  id="password"
                  type="password"
                  placeholder={t('acceptInvitation.password.placeholder', 'Enter a password')}
                  value={password}
                  onChange={(e) => {
                    setPassword(e.target.value);
                    if (error) setError(null);
                  }}
                  disabled={submitting}
                />
              </div>
              <div className="space-y-2">
                <label htmlFor="confirmPassword" className="text-sm font-medium">
                  {t('acceptInvitation.confirmPassword.label', 'Confirm password')}
                </label>
                <Input
                  id="confirmPassword"
                  type="password"
                  placeholder={t(
                    'acceptInvitation.confirmPassword.placeholder',
                    'Re-enter the password'
                  )}
                  value={confirmPassword}
                  onChange={(e) => {
                    setConfirmPassword(e.target.value);
                    if (error) setError(null);
                  }}
                  disabled={submitting}
                />
              </div>
            </>
          ) : (
            // They already have an account. Say so, and ask for nothing —
            // accepting adds a workspace, it does not change a credential.
            <p className="text-sm text-muted-foreground">
              {customer
                ? t(
                    'acceptInvitation.customer.existingAccount',
                    'You already have an account with this address. Opening this one adds it to that account. Your password does not change.'
                  )
                : t(
                    'acceptInvitation.existingAccount',
                    'You already have an account with this address. Accepting adds this workspace to it — your password does not change.'
                  )}
            </p>
          )}

          {invitation.passwordSignIn && (
            <Button type="submit" className="w-full" disabled={submitting}>
              {submitting
                ? t('acceptInvitation.submit.pending', 'Accepting…')
                : customer
                  ? t('acceptInvitation.customer.submit', 'Open my account')
                  : t('acceptInvitation.submit', 'Accept invitation')}
            </Button>
          )}
        </form>
      )}

      {status === 'secondStep' && (
        <TwoFactorSetupWizard
          bearerToken={enrollmentToken}
          onComplete={(codes) => {
            downloadBackupCodes(codes);
            setStatus('accepted');
          }}
          onCancel={() => setStatus('accepted')}
        />
      )}

      {status === 'entering' && (
        <p role="status" className="text-sm text-center text-muted-foreground" data-testid="accept-invitation-entering">
          {t('acceptInvitation.entering', 'You’re in. Opening…')}
        </p>
      )}

      {status === 'accepted' && joinedHere !== null && (
        <JoinedHere
          said={
            customer
              ? t('acceptInvitation.customer.ready', 'Your account is ready.')
              : t('acceptInvitation.joined', 'You’ve joined {workspace}.', { workspace })
          }
          role={customer ? null : ownRole}
          open={customer ? t('acceptInvitation.customer.submit', 'Open my account') : t('acceptInvitation.open', 'Open {workspace}', { workspace })}
          onOpen={async () => {
            await auth?.switchTenant(joinedHere, { land: false });
            openPage(areaPath ?? homePath);
          }}
          signInPath={signInPath}
        />
      )}

      {status === 'accepted' && joinedHere === null && somebodyElse && (
        <div className="space-y-4 text-center" data-testid="accept-invitation-somebody-else">
          <Alert>
            <AlertDescription>
              {signedInName !== null
                ? t('acceptInvitation.accepted.somebodyElse', 'Your invitation has been accepted. {name} is still signed in on this browser, so sign out first.', { name: signedInName })
                : t('acceptInvitation.accepted.somebodyElse.unnamed', 'Your invitation has been accepted. Somebody else is still signed in on this browser, so sign out first.')}
              {passwordKept && <span className="mt-1 block">{t('acceptInvitation.passwordKept', 'This account already has a password. Sign in with that one.')}</span>}
            </AlertDescription>
          </Alert>
          <SignOutAndContinue path={signInPath} />
        </div>
      )}

      {status === 'accepted' && joinedHere === null && !somebodyElse && (
        <div className="space-y-4 text-center" data-testid="accept-invitation-accepted">
          <Alert>
            <AlertDescription>
              {passwordKept
                ? t('acceptInvitation.passwordKept', 'This account already has a password. Sign in with that one.')
                : customer
                ? t('acceptInvitation.customer.accepted', 'Your account is ready. Sign in to open it.')
                : t(
                    'acceptInvitation.accepted',
                    'Your invitation has been accepted. Sign in to continue.'
                  )}
            </AlertDescription>
          </Alert>
          {auth?.user ? (
            // The sign-in page would send them back to the workspace they are in.
            <SignOutAndContinue path={signInPath} />
          ) : (
            <Button asChild className="w-full">
              <Link href={signInPath}>{t('acceptInvitation.continue', 'Continue to sign in')}</Link>
            </Button>
          )}
        </div>
      )}

      {stopped && (
        <div className="space-y-4" data-testid={`accept-invitation-${status}`}>
          <Alert variant={status === 'used' ? 'default' : 'destructive'}>
            <AlertDescription>{problems[status]}</AlertDescription>
          </Alert>
          {(status === 'busy' || status === 'failed') && (
            <Button className="w-full" onClick={() => window.location.reload()}>
              {t('acceptInvitation.tryAgain', 'Try again')}
            </Button>
          )}
          {status === 'used' ? (
            <Button asChild className="w-full">
              <Link href="/login">{t('acceptInvitation.continue', 'Continue to sign in')}</Link>
            </Button>
          ) : (
            <p className="text-sm text-center text-muted-foreground">
              <Link href="/login" className="font-medium text-link hover:underline">
                {t('acceptInvitation.backToSignIn', 'Back to sign in')}
              </Link>
            </p>
          )}
        </div>
      )}
    </>
  );

  // WHIT-1534: a customer's invitation is a public page of the workspace's,
  // in its brand (SU.1, SU.10), like its customer area's front door.
  if (customer) {
    return (
      <PublicShell brand={areaBrand}>
        <Card className="w-full max-w-md" data-testid="accept-invitation-customer">
          <CardHeader className="text-center">
            <CardTitle className="text-2xl">{title}</CardTitle>
            <CardDescription>{description}</CardDescription>
          </CardHeader>
          <CardContent>{content}</CardContent>
        </Card>
      </PublicShell>
    );
  }

  return (
    <AuthCardPage title={title} description={description}>
      {content}
    </AuthCardPage>
  );
}

/** They are signed in as themselves: on to the workspace they have just joined. */
function JoinedHere({ said, role, open, onOpen, signInPath }: { said: string; role: string | null; open: string; onOpen: () => Promise<void>; signInPath: string }) {
  const t = useTranslation('auth');
  const [state, setState] = useState<'idle' | 'busy' | 'failed'>('idle');

  return (
    <div className="space-y-4 text-center" data-testid="accept-invitation-joined">
      <Alert>
        <AlertDescription>
          <span className="block">{said}</span>
          {role !== null && <span className="mt-1 block">{t('acceptInvitation.role', 'Your role: {role}.', { role })}</span>}
        </AlertDescription>
      </Alert>
      {state === 'failed' && (
        <p role="alert" className="text-sm text-destructive">
          {t('acceptInvitation.open.failed', 'It didn’t open. Try again, or sign out and sign in again.')}
        </p>
      )}
      <Button
        className="w-full"
        disabled={state === 'busy'}
        onClick={() => {
          setState('busy');
          void onOpen().catch(() => setState('failed'));
        }}
      >
        {open}
      </Button>
      {state === 'failed' && <SignOutAndContinue path={signInPath} />}
    </div>
  );
}

function SignOutAndContinue({ path }: { path: string }) {
  const t = useTranslation('auth');
  const auth = useOptionalAuth();
  const [state, setState] = useState<'idle' | 'busy' | 'failed'>('idle');

  const go = async () => {
    setState('busy');
    try {
      await auth?.logout({ confirmed: true });
      openPage(path);
    } catch {
      setState('failed');
    }
  };

  return (
    <>
      {state === 'failed' && (
        <p role="alert" className="text-sm text-destructive">
          {t('acceptInvitation.signOut.failed', 'Signing out didn’t work. Try again.')}
        </p>
      )}
      <Button variant="outline" className="w-full" disabled={state === 'busy'} onClick={() => void go()}>
        {t('acceptInvitation.signOut', 'Sign out and continue')}
      </Button>
    </>
  );
}

export default function AcceptInvitationPage() {
  const t = useTranslation('auth');

  return (
    <Suspense
      fallback={
        <div className="min-h-screen flex items-center justify-center bg-gradient-to-br from-background to-muted p-4">
          <p className="text-sm text-muted-foreground">
            {t('acceptInvitation.loading', 'Checking your invitation…')}
          </p>
        </div>
      }
    >
      <AcceptInvitationInner />
    </Suspense>
  );
}
