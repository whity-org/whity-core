'use client';

import { Suspense, useEffect, useRef, useState } from 'react';
import Image from 'next/image';
import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import { useBranding, type WorkspaceBrand } from '@/lib/branding-context';
import { PublicShell } from '@/components/auth/public-shell';
import { Button } from '@whity/ui/button';
import { Input } from '@/components/ui/input';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { useTranslation } from '@whity/features/i18n';
import { api } from '@/lib/api/client';
import { useOptionalAuth } from '@/lib/auth-context';
import { SsoLoginButtons } from '@/components/sso-login-buttons';
import { isCustomerAreaPath, rememberCustomerAreaReturn } from '@/lib/customer-area-return';
import { PASSWORD_MIN_LENGTH } from '@/lib/password-policy';

/**
 * Invitation landing page (WHIT-417). This is where the link a tenant
 * administrator sent lands — INVITATION_ACCEPT_URL points here.
 *
 * Mirrors web/app/reset-password/page.tsx (Suspense-wrapped useSearchParams,
 * generic error messaging, the X-Requested-With CSRF header, credentials:
 * 'include'), with the one difference that decides this screen's shape: the
 * invitee MAY ALREADY HAVE AN ACCOUNT, in another tenant. So the page asks the
 * backend first and renders one of two quite different things:
 *
 *   requires_password  → choose a password; accepting creates the profile.
 *   !requires_password → a single confirm button. Somebody who already has a
 *                        password must never be asked to invent a second one,
 *                        and accepting does not touch the one they have.
 *
 * Neither branch signs the invitee in. Accepting grants a MEMBERSHIP; proving
 * you are the person still happens at /login, where an existing account's own
 * password, 2FA and tenant-selection prompt all still apply.
 *
 * Public + unauthenticated: an invitee has no session, and in the case this
 * feature exists for may have no account at all.
 *
 * Direction-agnostic by construction: no physical margins or alignment, so the
 * whole screen mirrors from <html dir> alone (see lib/direction-context.tsx).
 */

type Status = 'loading' | 'form' | 'accepted' | 'error' | 'suspended';

interface InvitationPreview {
  email: string;
  tenantName: string;
  requiresPassword: boolean;
  /** False when the server signs people in only through its identity provider (WHIT-1168). */
  passwordSignIn: boolean;
  inviterName: string | null;
  roleName: string | null;
}

function AcceptInvitationInner() {
  const searchParams = useSearchParams();
  const token = searchParams.get('token');
  const branding = useBranding();
  const t = useTranslation('auth');
  const auth = useOptionalAuth();

  const [status, setStatus] = useState<Status>(token ? 'loading' : 'error');
  const [invitation, setInvitation] = useState<InvitationPreview | null>(null);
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
        const { data: body, response } = await api.GET('/api/v1/invitations/accept', {
          params: { query: { token } },
        });
        if (!response.ok) {
          setStatus('error');
          return;
        }
        const data = (body as { data?: Record<string, unknown> } | undefined)?.data;
        setInvitation({
          email: typeof data?.email === 'string' ? data.email : '',
          tenantName: typeof data?.tenant_name === 'string' ? data.tenant_name : '',
          requiresPassword: data?.requires_password === true,
          passwordSignIn: data?.password_sign_in !== false,
          inviterName: typeof data?.inviter_name === 'string' ? data.inviter_name : null,
          roleName: typeof data?.role_name === 'string' ? data.role_name : null,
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
        setStatus('error');
      }
    })();
  }, [token]);

  const handleSubmit = async (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    setError(null);

    if (!token || invitation === null) {
      setStatus('error');
      return;
    }

    if (invitation.requiresPassword) {
      if (password.length < PASSWORD_MIN_LENGTH) {
        setError(t('acceptInvitation.error.tooShort', 'Password must be at least 12 characters'));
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
      const { error: failure, response } = await api.POST('/api/v1/invitations/accept', {
        body: (invitation.requiresPassword ? { token, password } : { token }) as never,
      });

      if (response.status === 200) {
        // Signed in already: the new workspace joins the switcher in every tab.
        if (auth?.user) void auth.sessionChanged({ here: false });
        setStatus('accepted');
        return;
      }
      if (response.status === 409) {
        setStatus('suspended');
        return;
      }
      if (response.status === 422) {
        const body = (failure ?? {}) as { error?: unknown };
        setError(
          typeof body?.error === 'string'
            ? body.error
            : t('acceptInvitation.error.weak', 'Please choose a stronger password')
        );
        return;
      }

      // 400 (invalid/expired/used) and anything else — the backend never
      // distinguishes those, and neither do we.
      setStatus('error');
    } catch {
      setStatus('error');
    } finally {
      setSubmitting(false);
    }
  };

  const workspace = invitation?.tenantName ?? '';
  // WHIT-1534: an invitation to a customer's own account reads as one, not as
  // joining a workspace's staff with a role.
  const customer = areaPath !== null;

  const logo = branding.logoWideUrl ? (
    <Image
      src={branding.logoWideUrl}
      alt={branding.siteName}
      width={220}
      height={40}
      className="h-10 w-auto max-w-[220px] object-contain mx-auto mb-2"
    />
  ) : null;

  const card = (
      <Card className="w-full max-w-md" data-testid={customer ? 'accept-invitation-customer' : undefined}>
        <CardHeader className="text-center">
          {!customer && logo}
          <CardTitle className="text-2xl">
            {customer
              ? workspace !== ''
                ? t('acceptInvitation.customer.title', 'Your account with {workspace}', { workspace })
                : t('acceptInvitation.customer.titlePlain', 'Your account')
              : t('acceptInvitation.title', 'Accept your invitation')}
          </CardTitle>
          <CardDescription>
            {status === 'accepted'
              ? t('acceptInvitation.subtitle.accepted', 'You are all set')
              : customer
                ? t('acceptInvitation.customer.subtitle', 'See your bookings, bills and messages in one place.')
                : workspace !== ''
                  ? t('acceptInvitation.subtitle.workspace', 'You have been invited to join a workspace')
                  : t('acceptInvitation.subtitle', 'Join the workspace you were invited to')}
          </CardDescription>
        </CardHeader>

        <CardContent>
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
                  {invitation.roleName !== null && (
                    <span className="mt-1 block" data-testid="invitation-role">
                      {t('acceptInvitation.role', 'Your role: {role}.', { role: invitation.roleName })}
                    </span>
                  )}
                </AlertDescription>
              </Alert>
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

          {status === 'accepted' && (
            <div className="space-y-4 text-center" data-testid="accept-invitation-accepted">
              <Alert>
                <AlertDescription>
                  {customer
                    ? t('acceptInvitation.customer.accepted', 'Your account is ready. Sign in to open it.')
                    : t(
                        'acceptInvitation.accepted',
                        'Your invitation has been accepted. Sign in to continue.'
                      )}
                </AlertDescription>
              </Alert>
              <Button asChild className="w-full">
                <Link href={areaPath !== null ? `/login?next=${encodeURIComponent(areaPath)}` : '/login'}>
                  {t('acceptInvitation.continue', 'Continue to sign in')}
                </Link>
              </Button>
            </div>
          )}

          {status === 'suspended' && (
            <div className="space-y-4" data-testid="accept-invitation-suspended">
              <Alert variant="destructive">
                <AlertDescription>
                  {t(
                    'acceptInvitation.suspended',
                    'Your access to this workspace has been suspended. Contact an administrator.'
                  )}
                </AlertDescription>
              </Alert>
              <p className="text-sm text-center text-muted-foreground">
                <Link href="/login" className="font-medium text-primary hover:underline">
                  {t('acceptInvitation.backToSignIn', 'Back to sign in')}
                </Link>
              </p>
            </div>
          )}

          {status === 'error' && (
            <div className="space-y-4" data-testid="accept-invitation-error">
              <Alert variant="destructive">
                <AlertDescription>
                  {t(
                    'acceptInvitation.error.invalidLink',
                    'This invitation link is invalid, has expired, or has already been used. Ask an administrator to send you a new one.'
                  )}
                </AlertDescription>
              </Alert>
              <p className="text-sm text-center text-muted-foreground">
                <Link href="/login" className="font-medium text-primary hover:underline">
                  {t('acceptInvitation.backToSignIn', 'Back to sign in')}
                </Link>
              </p>
            </div>
          )}
        </CardContent>
      </Card>
  );

  // WHIT-1534: a customer's invitation is a public page of the workspace's,
  // in its brand (SU.1, SU.10), like its customer area's front door.
  if (customer) {
    return <PublicShell brand={areaBrand}>{card}</PublicShell>;
  }

  return (
    <div className="min-h-screen flex items-center justify-center bg-gradient-to-br from-background to-muted p-4">
      {card}
    </div>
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
