'use client';

/**
 * A workspace's own sign-up page (WHIT-915): somebody asks to join ONE
 * workspace as a customer. Its admins turn this on in Settings → Sign-up.
 * Platform sign-up, which creates a workspace, is /register and is not this.
 *
 * Outside `(protected)`: the visitor has no session. The workspace comes from
 * the slug in the address; on a custom domain the server also checks that the
 * host and the slug name the same workspace.
 *
 * The server answers the same "check your email" for every address, so this
 * page shows the same thing too. Whether the address already has an account is
 * only shown on the confirm page, to whoever holds the emailed link.
 */

import { use, useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Input } from '@/components/ui/input';
import { useCurrentLanguage, useTranslation } from '@whity/features/i18n';
import { useThemeMode } from '@/lib/theme-mode-context';
import { PublicShell } from '@/components/auth/public-shell';
import { PublicOutcome } from '@/components/auth/public-outcome';
import { DomainSentence, domainList } from '@/components/auth/domain-sentence';
import type { WorkspaceBrand } from '@/lib/branding-context';
import { TurnstileWidget } from '@/components/auth/turnstile-widget';
import { readBeside, SignInServices, WHITY_ID_ADDRESSES_HREF, type BesideServices, type SsoProvider } from '@/components/sso-login-buttons';
import { api } from '@/lib/api/client';
import { friendCode } from '@/lib/loyalty/friend-code';
import { formIdFromPath, formSignInHref, readFormSlug } from '@/lib/form-return';

type JoinProvider = SsoProvider;

interface SignupInfo {
  workspaceName: string;
  approvalRequired: boolean;
  allowedDomains: string[];
  botCheck: { provider: string; siteKey: string } | null;
  /** Whether the email form can work here (WHIT-917), said up front. */
  emailSignup: boolean;
  /** The instance's sign-in providers a visitor may join with. */
  providers: JoinProvider[];
  /** The operator's line and link under them (WHIT-2344). */
  beside: BesideServices;
  /** The workspace's logo and colour (WHIT-1044); null wears the host's. */
  brand: WorkspaceBrand | null;
}

/**
 * `notReady`: sign-up is on, but nothing a visitor could use works yet (no bot
 * check for the email form, and no sign-in provider). `pending`: back from a
 * provider, waiting for the workspace's approval.
 */
type Phase = 'loading' | 'closed' | 'notReady' | 'form' | 'sent' | 'pending' | 'error';

/** What a provider round trip came back with: `?sso=` on this page. */
type SsoOutcome = 'pending' | 'domain' | 'refused' | 'closed' | 'email_unverified' | 'link_conflict' | 'provider_unavailable' | 'failed';

const SSO_OUTCOMES: readonly SsoOutcome[] = [
  'pending', 'domain', 'refused', 'closed', 'email_unverified', 'link_conflict', 'provider_unavailable', 'failed',
];

/** A full-page navigation: the backend 302s to the provider and back. */
function joinStartUrl(providerKey: string, workspace: string, form: string | null, choose = false): string {
  // WHIT-1546: after a refusal the provider asks which account to use, so the
  // refused one isn't signed straight back in.
  // WHIT-1616: from a form, the form names its workspace and is returned to.
  return `/api/v1/auth/sso/${encodeURIComponent(providerKey)}/start?${form !== null ? `form=${form}` : `join=${encodeURIComponent(workspace)}`}${choose ? '&choose=1' : ''}`;
}

/** Refusals another account can get past. */
const PICK_ANOTHER: readonly SsoOutcome[] = ['domain', 'refused', 'email_unverified'];

export default function JoinWorkspacePage({ params }: { params: Promise<{ workspace: string }> }) {
  const { workspace } = use(params);
  const t = useTranslation('auth');
  const { currentLanguage } = useCurrentLanguage();
  const { resolved: theme } = useThemeMode();

  const [phase, setPhase] = useState<Phase>('loading');
  const [info, setInfo] = useState<SignupInfo | null>(null);
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [botToken, setBotToken] = useState<string | null>(null);
  const [botFailed, setBotFailed] = useState(false);
  const [resetKey, setResetKey] = useState(0);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [ssoOutcome, setSsoOutcome] = useState<SsoOutcome | null>(null);
  // WHIT-1549: the refused address can be fixed in the person's Whity ID.
  const [canAddAddress, setCanAddAddress] = useState(false);
  // WHIT-1616: the form they came from, to lead them back to it.
  const [from, setFrom] = useState<{ form: string | null; formId: number | null }>({ form: null, formId: null });
  const signInHref = formSignInHref({ ...from, join: from.form === null ? null : workspace });

  useEffect(() => {
    let cancelled = false;
    const search = new URLSearchParams(window.location.search);
    const returned = search.get('sso');
    const outcome = SSO_OUTCOMES.find((o) => o === returned) ?? null;
    api.GET('/api/v1/public/signup/workspaces/{workspace}', { params: { path: { workspace } } })
      .then(({ data: infoBody, response: res }) => {
        if (cancelled) return;
        if (res.status === 404) {
          setPhase('closed');
          return;
        }
        if (!res.ok) {
          setPhase('error');
          return;
        }
        const body = (infoBody as unknown) as {
          data: {
            workspace_name: string;
            approval_required: boolean;
            allowed_domains: string[];
            bot_check: { provider: string; site_key: string } | null;
            email_signup?: boolean;
            providers?: JoinProvider[];
            brand?: WorkspaceBrand | null;
          };
        };
        const next: SignupInfo = {
          workspaceName: body.data.workspace_name,
          approvalRequired: body.data.approval_required,
          allowedDomains: body.data.allowed_domains,
          botCheck: body.data.bot_check
            ? { provider: body.data.bot_check.provider, siteKey: body.data.bot_check.site_key }
            : null,
          emailSignup: body.data.email_signup !== false,
          providers: Array.isArray(body.data.providers) ? body.data.providers : [],
          beside: readBeside(body.data),
          brand: body.data.brand ?? null,
        };
        const query = new URLSearchParams(window.location.search);
        setFrom({ form: readFormSlug(query.get('form')), formId: formIdFromPath(query.get('next')) });
        setInfo(next);
        if (outcome === 'pending') {
          setPhase('pending');
        } else if (!next.emailSignup && next.providers.length === 0) {
          setPhase('notReady');
        } else {
          setSsoOutcome(outcome);
          setCanAddAddress(outcome === 'domain' && search.get('add') === '1');
          setPhase('form');
          // WHIT-2344: the refusal stays on the page, and isn't there again after a reload.
          if (outcome !== null) {
            query.delete('sso');
            query.delete('add');
            const rest = query.toString();
            window.history.replaceState(null, '', `${window.location.pathname}${rest ? `?${rest}` : ''}`);
          }
        }
      })
      .catch(() => {
        if (!cancelled) setPhase('error');
      });
    return () => {
      cancelled = true;
    };
  }, [workspace]);

  const onToken = useCallback((token: string | null) => {
    setBotToken(token);
    if (token !== null) setBotFailed(false);
  }, []);
  const onBotError = useCallback(() => setBotFailed(true), []);

  const submit = async (event: React.FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setError(null);

    if (name.trim() === '') {
      setError(t('join.error.name', 'Enter your name.'));
      return;
    }
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.trim())) {
      setError(t('join.error.email', 'Enter a valid email address.'));
      return;
    }
    if (info?.botCheck && botToken === null) {
      setError(t('join.error.botPending', 'Wait for the check below to finish, then try again.'));
      return;
    }

    setSubmitting(true);
    try {
      const { error: refusal, response: res } = await api.POST('/api/v1/public/signup/workspaces/{workspace}', {
        params: { path: { workspace } },
        // A friend's code goes along when they came by an invite link (WHIT-1551).
        body: { email: email.trim(), display_name: name.trim(), bot_token: botToken ?? '', ...(currentLanguage && { language: currentLanguage }), ...(from.formId !== null && { form_id: from.formId }), ...(friendCode(workspace) !== null && { referral_code: friendCode(workspace) }) } as never,
      });

      if (res.status === 202) {
        setPhase('sent');
        return;
      }

      // A bot token is single use: ask for a fresh one whatever happened.
      setBotToken(null);
      setResetKey((k) => k + 1);

      if (res.status === 404) {
        setPhase('closed');
        return;
      }
      if (res.status === 409) {
        // No bot check on the instance: a setting, not an outage (WHIT-917).
        setPhase('notReady');
        return;
      }
      if (res.status === 429) {
        setError(t('join.error.tooMany', 'Too many attempts. Wait a while and try again.'));
        return;
      }
      if (res.status === 422) {
        const body = ((refusal ?? {}) as unknown) as { details?: Record<string, string> };
        const field = body.details ? Object.keys(body.details)[0] : undefined;
        if (field === 'email' && body.details?.email === 'domain') {
          setError(t('join.error.domain', 'This workspace only accepts sign-ups from the email domains listed above.'));
        } else if (field === 'bot_token') {
          setError(t('join.error.bot', 'We couldn’t confirm you are a person. Try again.'));
        } else if (field === 'display_name') {
          setError(t('join.error.name', 'Enter your name.'));
        } else {
          setError(t('join.error.email', 'Enter a valid email address.'));
        }
        return;
      }
      setError(t('join.error.unavailable', 'Sign-up is unavailable right now. Try again later.'));
    } catch {
      setError(t('join.error.unavailable', 'Sign-up is unavailable right now. Try again later.'));
    } finally {
      setSubmitting(false);
    }
  };

  const brand = info?.brand ?? null;

  if (phase === 'loading') {
    return (
      <PublicShell>
        <Card>
          <CardContent className="py-10 text-center text-sm text-muted-foreground">
            {t('join.loading', 'Loading…')}
          </CardContent>
        </Card>
      </PublicShell>
    );
  }

  if (phase === 'error') {
    return (
      <PublicShell>
        <PublicOutcome
          testId="join-error"
          icon="offline"
          tone="warn"
          title={t('join.error.title', 'This page didn’t load')}
          description={t('join.closed.error', 'This page could not be loaded. Check your connection and try again.')}
        >
          <Button variant="outline" className="w-full" onClick={() => window.location.reload()}>
            {t('join.error.retry', 'Try again')}
          </Button>
        </PublicOutcome>
      </PublicShell>
    );
  }

  // An unknown workspace reads exactly like a closed one (the card's note 4).
  if (phase === 'closed' || info === null) {
    return (
      <PublicShell brand={brand}>
        <PublicOutcome
          testId="join-closed"
          icon="lock"
          tone="warn"
          title={t('join.closed.title', 'This workspace isn’t taking sign-ups')}
          description={t('join.closed.description', 'Ask the workspace to invite you, or check the link you were given.')}
        />
      </PublicShell>
    );
  }

  if (phase === 'notReady') {
    return (
      <PublicShell brand={brand}>
        <PublicOutcome
          testId="join-not-ready"
          icon="lock"
          tone="warn"
          title={t('join.notReady.title', 'This workspace isn’t taking sign-ups yet')}
          description={t(
            'join.notReady.description',
            'Sign-up is being set up here. Please come back later, or contact the workspace if you were told to join now.'
          )}
        />
      </PublicShell>
    );
  }

  if (phase === 'pending') {
    return (
      <PublicShell brand={brand}>
        <PublicOutcome
          testId="join-sso-pending"
          icon="clock"
          tone="dash"
          title={t('joinConfirm.pending.title', 'Waiting for approval')}
          description={t('join.sso.pending', '{workspace} approves each new customer. We’ll email you when you’re in.', {
            workspace: info.workspaceName,
          })}
        />
      </PublicShell>
    );
  }

  if (phase === 'sent') {
    return (
      <PublicShell brand={brand}>
        <PublicOutcome
          testId="join-sent"
          icon="mail"
          title={t('join.sent.title', 'Check your email')}
          description={t(
            'join.sent.description',
            'If {email} can join {workspace}, we’ve sent it a link to finish signing up. The link works for 24 hours.',
            { email: email.trim(), workspace: info.workspaceName }
          )}
        >
          <p className="text-sm text-muted-foreground">{t('join.sent.spam', 'Nothing there after a few minutes? Check your spam folder.')}</p>
          <Button variant="outline" className="w-full" onClick={() => setPhase('form')}>
            {t('join.sent.again', 'Use a different email')}
          </Button>
        </PublicOutcome>
      </PublicShell>
    );
  }

  return (
    <PublicShell brand={brand}>
      <Card size="lg" className="text-base">
        <CardHeader>
          <CardTitle className="text-2xl font-semibold">{t('join.title', 'Join {workspace}', { workspace: info.workspaceName })}</CardTitle>
          <CardDescription className="text-base">
            {!info.emailSignup
              ? t('join.description.providerOnly', 'Sign up to use {workspace} with the account below.', {
                  workspace: info.workspaceName,
                })
              : info.approvalRequired
              ? t(
                  'join.description.approval',
                  'Sign up to use {workspace}. After you confirm your email, the workspace reviews your request.',
                  { workspace: info.workspaceName }
                )
              : t('join.description.open', 'Sign up to use {workspace}. You’ll confirm your email first.', {
                  workspace: info.workspaceName,
                })}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          {ssoOutcome !== null && (
            <Alert variant="destructive" data-testid="join-sso-outcome">
              <AlertDescription>
                {ssoOutcomeText(ssoOutcome, t, info.allowedDomains)}
                {canAddAddress && (
                  <span className="mt-2 block">
                    {t('join.sso.addAddress', 'You can also add an address it accepts to your account, then sign in again.')}{' '}
                    <a href={WHITY_ID_ADDRESSES_HREF} target="_blank" rel="noopener noreferrer" className="font-medium underline" data-testid="join-add-address">
                      {t('join.sso.addAddressLink', 'Add an address to your Whity ID')}
                    </a>
                  </span>
                )}
              </AlertDescription>
            </Alert>
          )}

          {/* WHIT-1611: before every way to join, because it holds for all of them. */}
          {info.allowedDomains.length > 0 && (
            <p id="join-domains" className="rounded-lg bg-muted px-3 py-2 text-base text-foreground" data-testid="join-domains">
              <DomainSentence
                text={
                  info.allowedDomains.length === 1
                    ? t('join.domains.one', 'Only {domains} email addresses can join.')
                    : t('join.domains.many', 'Only addresses ending in {domains} can join.')
                }
                domains={info.allowedDomains}
              />
            </p>
          )}

          {info.providers.length > 0 && (
            <div className="flex flex-col gap-3" data-testid="join-providers">
              <SignInServices
                providers={info.providers}
                href={(key) => joinStartUrl(key, workspace, from.form, ssoOutcome !== null && PICK_ANOTHER.includes(ssoOutcome))}
                testId="join-provider"
                onlyWay={!info.emailSignup}
                beside={info.beside}
              />
              {info.emailSignup && (
                <div className="flex items-center gap-3">
                  <span className="h-px flex-1 bg-border" />
                  <span className="text-sm text-muted-foreground">{t('sso.divider', 'or with email')}</span>
                  <span className="h-px flex-1 bg-border" />
                </div>
              )}
            </div>
          )}

          {!info.emailSignup ? (
            <p className="text-center text-sm text-muted-foreground">
              <Link href={signInHref} className="font-medium text-link hover:underline">
                {t('join.signIn', 'Already have access? Sign in')}
              </Link>
            </p>
          ) : (
          <form onSubmit={submit} className="flex flex-col gap-4" data-testid="join-form" noValidate>
            {error && (
              <Alert variant="destructive">
                <AlertDescription>{error}</AlertDescription>
              </Alert>
            )}

            <div className="space-y-1.5">
              <label htmlFor="join-name" className="text-sm font-medium text-foreground">
                {t('join.name.label', 'Your name')}
              </label>
              <Input
                id="join-name"
                autoComplete="name"
                value={name}
                maxLength={120}
                onChange={(e) => setName(e.target.value)}
                disabled={submitting}
              />
            </div>

            <div className="space-y-1.5">
              <label htmlFor="join-email" className="text-sm font-medium text-foreground">
                {t('join.email.label', 'Email')}
              </label>
              <Input
                id="join-email"
                type="email"
                dir="ltr"
                autoComplete="email"
                placeholder={info.allowedDomains.length > 0 ? `name@${info.allowedDomains[0]}` : undefined}
                aria-describedby={info.allowedDomains.length > 0 ? 'join-domains' : undefined}
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                disabled={submitting}
              />
            </div>

            {info.botCheck && (
              <div className="space-y-1.5">
                <TurnstileWidget
                  siteKey={info.botCheck.siteKey}
                  language={currentLanguage ?? 'en'}
                  theme={theme === 'dark' ? 'dark' : 'light'}
                  resetKey={resetKey}
                  onToken={onToken}
                  onError={onBotError}
                />
                {botFailed && (
                  <p className="text-sm text-destructive">
                    {t('join.error.botLoad', 'The check didn’t load. Refresh the page and try again.')}
                  </p>
                )}
              </div>
            )}

            <Button type="submit" size="lg" loading={submitting} data-testid="join-submit">
              {t('join.submit', 'Join')}
            </Button>

            <p className="text-center text-sm text-muted-foreground">
              {t('join.alreadyJoined', 'Already joined?')}{' '}
              <Link href={signInHref} className="font-medium text-link hover:underline">
                {t('join.signInLink', 'Sign in')}
              </Link>
            </p>
          </form>
          )}
        </CardContent>
      </Card>
    </PublicShell>
  );
}

/** What came back from the provider, in the reader's words. */
function ssoOutcomeText(outcome: SsoOutcome, t: ReturnType<typeof useTranslation>, domains: string[]): string {
  switch (outcome) {
    case 'domain':
      // WHIT-1546: say which addresses, and how to get to one.
      return domains.length > 0
        ? t('join.sso.domainNamed', 'The account you signed in with uses an email address this workspace doesn’t accept. It accepts addresses ending in {domains}. Continue again and pick or add an account with one of those addresses.', { domains: domainList(domains) })
        : t('join.sso.domain', 'The account you signed in with uses an email address this workspace doesn’t accept. Continue again and pick or add an account with an address it accepts.');
    case 'refused':
      return t('join.sso.refused', 'That account can’t join this workspace by signing up. Contact the workspace if you think this is wrong.');
    case 'closed':
      return t('join.sso.closed', 'This workspace isn’t taking sign-ups right now.');
    case 'email_unverified':
      return t('join.sso.unverified', 'That account’s email isn’t verified yet. Verify it with the provider, then try again.');
    case 'link_conflict':
      return t('join.sso.conflict', 'An account with that email already exists but its email isn’t confirmed. Sign in with email and confirm it first.');
    case 'provider_unavailable':
      return t('join.sso.unavailable', 'The sign-in service couldn’t be reached. Try again later.');
    default:
      return t('join.sso.failed', 'Signing in didn’t work. Try again.');
  }
}
