'use client';

import { useContext, useEffect, useState, useRef } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { useAuth } from '@/lib/auth-context';
import { api, apiFetch } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { useBranding } from '@/lib/branding-context';
import { inLanguage } from '@/lib/skin';
import { Button } from '@whity/ui/button';
import { Input } from '@/components/ui/input';
import { AuthCardPage } from '@/components/auth/auth-card-page';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { LanguageContext, useLanguageCode, useRichTranslation, useTranslation } from '@whity/features/i18n';
import { clearReferral, readReferralCode } from '@/lib/referral';
import { continueSignupPlugin, rememberSignupPlugin, signupPluginFrom, signupPluginIsFor } from '@/lib/signup-plugin';
import { arriveWithSignupPlan, forgetSignupPlan, signupPlanEntry, signupPlanIsFor } from '@/lib/signup-plan';
import { useSignupPlanNotice } from '@/hooks/use-signup-plan-notice';
import { templatePickerPath } from '@/lib/workspace-template';
import { arriveWithDemoSetup, DEMO_SETUP_DAYS, demoEntry, takeDemoProblem, type DemoNotice, type DemoSetup } from '@/lib/demo-setup';
import { useDemoNotice } from '@/hooks/use-demo-notice';
import { SsoLoginButtons } from '@/components/sso-login-buttons';
import { useHomePath } from '@/lib/branding-context';
import { PASSWORD_MIN_LENGTH } from '@/lib/password-policy';

/**
 * Self-service registration (WC-235). Provisions a NEW workspace (tenant) with
 * the registrant as its owner via POST /api/v1/register, then signs them in by
 * chaining POST /api/v1/login with the same credentials (a fresh owner has a
 * single active membership, so login mints the session directly) and redirects
 * to the dashboard. Mirrors the login page's structure, components, and CSRF
 * (X-Requested-With) convention.
 */

export default function RegisterPage() {
  const router = useRouter();
  const homePath = useHomePath();
  const { isAuthenticated, isLoading, refreshAuth } = useAuth();
  const { addToast } = useToast();
  const demoText = useDemoNotice();
  const sayPlanNotHere = useSignupPlanNotice();
  const branding = useBranding();
  const language = useLanguageCode();
  const t = useTranslation('auth');
  const rt = useRichTranslation('auth');

  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [tenantName, setTenantName] = useState('');
  const [displayName, setDisplayName] = useState('');
  const [fieldErrors, setFieldErrors] = useState<{
    email?: string;
    password?: string;
    tenantName?: string;
  }>({});
  const [registerError, setRegisterError] = useState<string | null>(null);
  // They may already have the account: offer signing in next to the reason.
  const [offerSignIn, setOfferSignIn] = useState(false);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [isMounted, setIsMounted] = useState(false);
  // WC-235: when admin approval is enforced the owner cannot log in yet, so we
  // show a "pending approval" confirmation instead of chaining a login.
  const [pendingApproval, setPendingApproval] = useState(false);
  // WC-235: when email verification is enforced the owner must confirm their
  // address first, so we show a "check your email" confirmation instead of
  // chaining a login into the dashboard with an unverified address.
  const [pendingVerification, setPendingVerification] = useState(false);
  const emailInputRef = useRef<HTMLInputElement>(null);
  // WHO SENT THEM, captured on arrival by <ReferralCapture /> in the root
  // layout — possibly on a different page, possibly weeks ago. Read once on
  // mount rather than at submit time so the panel below can say so: somebody
  // arriving through a colleague's link should be able to see that it took,
  // and a code that carries a discount is a promise they were made.
  const [referralCode, setReferralCode] = useState<string | null>(null);
  // WHIT-1156: a sign-up link for a plugin, such as ?plugin=salons.
  const [signupPlugin, setSignupPlugin] = useState<string | null>(null);
  // WHIT-1860: what they built in the website's demo ("Make it real").
  const [demo, setDemo] = useState<DemoSetup | null>(null);
  const [demoProblem, setDemoProblem] = useState<DemoNotice | null>(null);
  // WHIT-1168: false when this server signs people up only through its
  // identity provider. The plugin from the link is remembered above either
  // way, and the welcome step starts its trial once the workspace exists.
  const [passwordSignIn, setPasswordSignIn] = useState(true);

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      try {
        const { data } = await api.GET('/api/v1/auth/sso/providers');
        const off = (data as { password_sign_in?: unknown } | undefined)?.password_sign_in === false;
        if (!cancelled && off) setPasswordSignIn(false);
      } catch {
        // Unknown: keep the form, which is what the server enforces anyway.
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  // Match the login page's SSR-safe "enabled until mounted" timing so the
  // server markup matches hydration; focus the first field on mount. The flag
  // flip is scheduled off the synchronous effect tick (a microtask) to stay
  // clear of React's set-state-in-effect rule while preserving the timing.
  //
  // The referral is read here too, and for a related reason: localStorage does
  // not exist on the server, so reading it during render would make the server
  // markup and the first client render disagree about whether the referral line
  // is on the page.
  useEffect(() => {
    emailInputRef.current?.focus();
    void Promise.resolve().then(() => {
      setIsMounted(true);
      setReferralCode(readReferralCode());
      const plugin = signupPluginFrom(window.location.search);
      if (plugin !== null) {
        rememberSignupPlugin(plugin);
        setSignupPlugin(plugin);
      }
      arriveWithSignupPlan(window.location.search);
      const built = arriveWithDemoSetup();
      if (built !== null) {
        setDemo(built);
        setTenantName((current) => (current === '' ? built.name : current));
      } else setDemoProblem(takeDemoProblem());
    });
  }, []);

  const leaving = useRef(false);
  const languages = useContext(LanguageContext);
  // What is said on the way out stays in the language it was said in, so the
  // texts come first; a server slow to give them holds nobody up for long.
  const [waitedForTexts, setWaitedForTexts] = useState(false);
  useEffect(() => {
    const timer = setTimeout(() => setWaitedForTexts(true), 3000);
    return () => clearTimeout(timer);
  }, []);
  const textsReady =
    waitedForTexts ||
    !languages ||
    (!languages.isLoading && (languages.currentLanguage === 'en' || languages.translations?.auth !== undefined));

  // Already signed in → no need to register.
  useEffect(() => {
    if (isMounted && isAuthenticated()) {
      // WHIT-1860: a workspace that hasn't been set up yet can still take the demo's.
      if (!leaving.current && (textsReady || (demo === null && demoProblem === null))) {
        // Once: the texts arriving run this again.
        leaving.current = true;
        // A plan's button on the website opens Billing for somebody signed in (WHIT-1983).
        void signupPlanEntry({ here: true }).then(async (plan) => {
          if (plan.notHere !== null) sayPlanNotHere(plan.notHere);

          return plan.path !== null ? { path: plan.path, notice: null } : demoEntry();
        }).then(({ path, notice }) => {
          const say = notice ?? demoProblem;
          if (say !== null) addToast(demoText(say), 'info', 10000);
          router.push(path ?? homePath);
        });
      }
    }
  }, [isAuthenticated, router, isMounted, homePath, addToast, demoText, sayPlanNotHere, demo, demoProblem, textsReady]);

  // The demo's language, once: they were reading the website in it. Their own
  // choice on this page afterwards stays. Somebody signed in keeps their
  // account's language: a link never changes that (WHIT-1956).
  const demoLanguage = useRef(false);
  useEffect(() => {
    if (!demo?.lang || !languages || languages.isLoading || demoLanguage.current || isLoading || isAuthenticated()) return;
    demoLanguage.current = true;
    if (languages.currentLanguage !== demo.lang && languages.availableLanguages.some((l) => l.code === demo.lang)) {
      languages.setLanguage(demo.lang).catch(() => {
        // The page stays in the language it has.
      });
    }
  }, [demo, languages, isLoading, isAuthenticated]);

  const demoNote = demo ? (
    <p className="text-sm text-muted-foreground" data-testid="registration-demo">
      {demo.name === ''
        ? t('register.demo.kept', 'The setup you built is waiting. You confirm it after you sign up.')
        : rt(
            'register.demo.keptNamed',
            'Your setup for <0>{name}</0> is waiting. You confirm it after you sign up.',
            { name: demo.name },
            [<bdi key="name" className="font-medium text-foreground" />]
          )}
    </p>
  ) : demoProblem ? (
    <Alert data-testid="registration-demo-problem">
      <AlertDescription>{demoText(demoProblem)}</AlertDescription>
    </Alert>
  ) : null;
  // Kept in this browser only, so confirming the address elsewhere is fine but signing in there is not.
  const demoStaysHere = demo ? (
    <p className="text-sm text-muted-foreground" data-testid="registration-demo-here">
      {t('register.demo.keptHere', 'What you built is kept in this browser for {days} days. Sign in here to use it.', { days: DEMO_SETUP_DAYS })}
    </p>
  ) : null;

  const validateFields = (): boolean => {
    const errors: { email?: string; password?: string; tenantName?: string } = {};

    if (!email.trim()) {
      errors.email = t('register.email.required', 'Email is required');
    }
    if (!password) {
      errors.password = t('register.password.required', 'Password is required');
    } else if (password.length < PASSWORD_MIN_LENGTH) {
      // The minimum is a hole in the sentence, not a spliced-in number — the
      // digit's position differs between languages.
      errors.password = t(
        'register.password.tooShort',
        'Password must be at least {min} characters',
        { min: PASSWORD_MIN_LENGTH }
      );
    }
    if (!tenantName.trim()) {
      errors.tenantName = t('register.tenantName.required', 'Workspace name is required');
    }

    setFieldErrors(errors);
    return Object.keys(errors).length === 0;
  };

  const handleSubmit = async (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();

    if (!validateFields()) {
      return;
    }

    setIsSubmitting(true);
    setRegisterError(null);
    setOfferSignIn(false);
    try {
      // Not in the OpenAPI spec, so it goes through apiFetch (same session rules).
      const response = await apiFetch('/api/v1/register', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          // CSRF defense (WC-160): required on state-changing POSTs.
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify({
          email,
          password,
          tenant_name: tenantName,
          ...(displayName.trim() ? { display_name: displayName } : {}),
          // Marketing, not authentication. The server treats an unknown or
          // retired code as no referral at all and creates the account anyway,
          // so sending one can never cost somebody their signup.
          ...(referralCode ? { referral_code: referralCode } : {}),
          // The account starts in the language this page is in (WHIT-1890).
          ...(languages?.currentLanguage ? { language: languages.currentLanguage } : {}),
        }),
        credentials: 'include',
      });

      if (response.status === 201) {
        // THE WORKSPACE EXISTS, so the referral has been recorded — permanently,
        // and a workspace keeps its first referrer for good. Forgotten here
        // rather than in any one of the three branches below, all of which mean
        // the same thing: a code left behind would attach this affiliate to the
        // NEXT workspace this person creates, on a link they never clicked
        // again.
        clearReferral();

        // WC-235: when admin approval is enforced the owner membership is
        // 'invited' (pending), so a login would be refused. Show a pending
        // confirmation instead of chaining login.
        const created = await response.json().catch(() => ({}));
        // The plugin or plan from the link is for this workspace, whenever its owner first signs in.
        if (typeof created?.data?.tenant_id === 'number') {
          signupPluginIsFor(created.data.tenant_id);
          signupPlanIsFor(created.data.tenant_id);
        }
        if (created?.data?.approval_required === true) {
          setPendingApproval(true);
          addToast(
            t('register.toast.pendingApproval', 'Workspace created — awaiting administrator approval.'),
            'success'
          );
          return;
        }

        // Email verification enforced: the address starts unverified and the
        // owner must confirm it (via the emailed link → /verify-email) before
        // signing in, so show a "check your email" panel rather than chaining a
        // login. Independent of the approval gate above.
        if (created?.data?.verification_required === true) {
          setPendingVerification(true);
          addToast(
            t(
              'register.toast.pendingVerification',
              'Workspace created — check your email to verify your address.'
            ),
            'success'
          );
          return;
        }

        // Account + workspace created. Sign in with the same credentials — a
        // fresh owner has exactly one active membership, so login mints the
        // session directly.
        // The workspace exists now: a connection that drops from here on must
        // not read as a sign-up that failed (WHIT-1956).
        const signedIn = await api.POST('/api/v1/login', { body: { email, password } as never }).then(
          ({ response: loginRes }) => loginRes.ok,
          () => false
        );

        if (signedIn) {
          // Where to go is decided below, not by the already-signed-in check above.
          leaving.current = true;
          await refreshAuth();
          addToast(t('register.toast.welcome', 'Welcome! Your workspace is ready.'), 'success');
          const plugin = await continueSignupPlugin({ created: true });
          if (plugin !== null) forgetSignupPlan();
          const plan = plugin === null ? await signupPlanEntry({ here: true }) : null;
          if (plan?.notHere) sayPlanNotHere(plan.notHere);
          router.push(plugin ?? plan?.path ?? (await demoEntry()).path ?? (await templatePickerPath()) ?? homePath);
        } else {
          // Account exists but auto-login did not complete (unexpected for a
          // fresh single-membership owner) — send them to the login page.
          addToast(
            t('register.toast.signInRequired', 'Account created. Please sign in to continue.'),
            'success'
          );
          router.push('/login');
        }
        return;
      }

      if (response.status === 409) {
        // Also what a second try gets when the first one worked but its answer was lost.
        setRegisterError(
          t(
            'register.error.conflict',
            'This email already has an account, or the workspace name is taken. If you signed up a moment ago, it worked: sign in.'
          )
        );
        setOfferSignIn(true);
        return;
      }
      if (response.status === 429) {
        const minutes = Math.max(1, Math.ceil(Number(response.headers.get('Retry-After') ?? 60) / 60) || 1);
        setRegisterError(
          t('register.error.tooMany', 'Too many sign-ups were tried from here. You can try again in about {minutes} min.', { minutes })
        );
        return;
      }
      const errorData = await response.json().catch(() => ({}));
      const message =
        response.status === 422
            ? (errorData.error as string | undefined) ??
              t('register.error.invalid', 'Please check the details and try again')
            : (errorData.error as string | undefined) ??
              t('register.error.generic', 'Registration failed');
      setRegisterError(message);
      addToast(
        t('register.error.withStatus', 'Registration failed ({status}): {message}', {
          status: response.status,
          message,
        }),
        'error'
      );
    } catch {
      setRegisterError(
        t(
          'register.error.transport',
          'The connection dropped, so we don’t know if your workspace was made. Try again: you can’t make it twice.'
        )
      );
    } finally {
      setIsSubmitting(false);
    }
  };

  const isFormDisabled = isMounted ? (isSubmitting || isLoading) : false;
  const buttonText = isFormDisabled
    ? t('register.submit.pending', 'Creating your workspace…')
    : t('register.submit', 'Create workspace');

  const clearErrorsOnChange = () => {
    if (registerError) {
      setRegisterError(null);
    }
  };

  return (
    <AuthCardPage
      title={pendingApproval
        ? t('register.title.pendingApproval', 'Workspace created')
        : pendingVerification
          ? t('register.title.pendingVerification', 'Check your email')
          : t('register.title', 'Create your {site} workspace', {
              site: inLanguage(branding.skin?.brand.name, language) ?? branding.siteName,
            })}
      description={pendingApproval
        ? t(
            'register.subtitle.pendingApproval',
            'Your workspace is awaiting administrator approval'
          )
        : pendingVerification
          ? t(
              'register.subtitle.pendingVerification',
              'Confirm your email address to finish signing up'
            )
          : t('register.subtitle', 'Set up a new workspace and your owner account')}
    >
      {pendingApproval ? (
        <div className="space-y-4 text-center" data-testid="registration-pending-approval">
          <Alert>
            <AlertDescription>
              {t(
                'register.pendingApproval.body',
                'Thanks for signing up! An administrator needs to approve your new workspace before you can sign in. You’ll be able to log in with your email and password once it’s approved.'
              )}
            </AlertDescription>
          </Alert>
          {demoStaysHere}
          <Button asChild className="w-full">
            <Link href="/login">{t('register.backToSignIn', 'Back to sign in')}</Link>
          </Button>
        </div>
      ) : pendingVerification ? (
        <div className="space-y-4 text-center" data-testid="registration-pending-verification">
          <Alert>
            {/* One key for the whole sentence, with the address as a hole
                rather than a seam: `<0>` can move anywhere the translator's
                grammar needs it. Splitting this into "…link to" + address +
                ". Open it…" would have frozen English word order and handed
                a translator a fragment beginning with a full stop. */}
            <AlertDescription>
              {rt(
                'register.pendingVerification.body',
                'Thanks for signing up! We’ve sent a verification link to <0>{email}</0>. ' +
                  'Open it to confirm your address, then sign in. The link expires in 24 hours.',
                { email },
                [<span key="email" className="font-medium" />]
              )}
            </AlertDescription>
          </Alert>
          {demoStaysHere}
          <Button asChild className="w-full">
            <Link href="/verify-email">
              {t('register.pendingVerification.resend', 'Didn’t get it? Resend the link')}
            </Link>
          </Button>
          <p className="text-sm text-center text-muted-foreground">
            <Link href="/login" className="font-medium text-link hover:underline">
              {t('register.backToSignIn', 'Back to sign in')}
            </Link>
          </p>
        </div>
      ) : !passwordSignIn ? (
        <div className="space-y-4" data-testid="register-provider-only">
          {demoNote}
          <SsoLoginButtons />
          <p className="text-center text-sm text-muted-foreground">
            {t(
              'register.providerOnly.note',
              'Your account and your workspace are made in one go after you continue.'
            )}
          </p>
          <p className="text-center text-sm text-muted-foreground">
            {t('register.signIn.prompt', 'Already have an account?')}{' '}
            <Link href="/login" className="font-medium text-link hover:underline">
              {t('register.signIn.link', 'Sign in')}
            </Link>
          </p>
        </div>
      ) : (
        <form onSubmit={handleSubmit} className="space-y-4">
        {registerError && (
          <Alert variant="destructive">
            <AlertDescription>
              {registerError}
              {offerSignIn && (
                <Link href="/login" className="mt-2 block font-medium underline">
                  {t('register.signIn.link', 'Sign in')}
                </Link>
              )}
            </AlertDescription>
          </Alert>
        )}

        {/*
          WHO SENT THEM, SHOWN RATHER THAN HIDDEN. The code is attached
          either way, so this is not how the referral works — it is how the
          person finds out one is attached. That matters in both directions:
          most affiliate codes also carry a discount, so somebody was made a
          promise and should be able to see it took; and somebody who does
          NOT recognise the code deserves to notice before they sign up.

          One key for the whole sentence, with the code as a hole — `<0>`
          goes wherever the translator's grammar needs it, which in Arabic
          is not where English puts it.
        */}
        {referralCode && (
          <p
            className="text-sm text-muted-foreground"
            data-testid="registration-referral"
          >
            {rt(
              'register.referral.attached',
              'Referred by <0>{code}</0>',
              { code: referralCode },
              [<span key="code" className="font-medium text-foreground" />]
            )}
          </p>
        )}

        {demoNote}

        {signupPlugin && (
          <p className="text-sm text-muted-foreground" data-testid="registration-plugin">
            {t(
              'register.plugin.trial',
              'Your workspace starts on the Free plan. Its free trial starts as soon as it is ready, and the guided setup opens.'
            )}
          </p>
        )}

        {/* Workspace name */}
        <div className="space-y-2">
          <label htmlFor="tenantName" className="text-sm font-medium">
            {t('register.tenantName.label', 'Workspace name')}
          </label>
          <Input
            id="tenantName"
            type="text"
            placeholder={t('register.tenantName.placeholder', 'Acme Inc')}
            value={tenantName}
            onChange={(e) => {
              setTenantName(e.target.value);
              if (fieldErrors.tenantName) {
                setFieldErrors({ ...fieldErrors, tenantName: undefined });
              }
              clearErrorsOnChange();
            }}
            disabled={isFormDisabled}
            className={fieldErrors.tenantName ? 'border-destructive' : ''}
          />
          {fieldErrors.tenantName && (
            <p className="text-xs text-destructive">{fieldErrors.tenantName}</p>
          )}
        </div>

        {/* Email */}
        <div className="space-y-2">
          <label htmlFor="email" className="text-sm font-medium">
            {t('register.email.label', 'Email')}
          </label>
          <Input
            ref={emailInputRef}
            id="email"
            type="email"
            placeholder={t('register.email.placeholder', 'you@example.com')}
            value={email}
            onChange={(e) => {
              setEmail(e.target.value);
              if (fieldErrors.email) {
                setFieldErrors({ ...fieldErrors, email: undefined });
              }
              clearErrorsOnChange();
            }}
            disabled={isFormDisabled}
            className={fieldErrors.email ? 'border-destructive' : ''}
          />
          {fieldErrors.email && <p className="text-xs text-destructive">{fieldErrors.email}</p>}
        </div>

        {/* Display name (optional) */}
        <div className="space-y-2">
          {/* Two keys because "(optional)" is its own ELEMENT (a muted
              span) and a self-contained qualifier, not half of a sentence
              split for convenience — same reasoning as the sign-in
              screen's <strong>Recovery codes</strong>. */}
          <label htmlFor="displayName" className="text-sm font-medium">
            {t('register.displayName.label', 'Your name')}{' '}
            <span className="text-muted-foreground">
              {t('register.displayName.optional', '(optional)')}
            </span>
          </label>
          <Input
            id="displayName"
            type="text"
            placeholder={t('register.displayName.placeholder', 'Jane Doe')}
            value={displayName}
            onChange={(e) => setDisplayName(e.target.value)}
            disabled={isFormDisabled}
          />
        </div>

        {/* Password */}
        <div className="space-y-2">
          <label htmlFor="password" className="text-sm font-medium">
            {t('register.password.label', 'Password')}
          </label>
          <Input
            id="password"
            type="password"
            placeholder={t('register.password.placeholder', 'At least {min} characters', {
              min: PASSWORD_MIN_LENGTH,
            })}
            value={password}
            onChange={(e) => {
              setPassword(e.target.value);
              if (fieldErrors.password) {
                setFieldErrors({ ...fieldErrors, password: undefined });
              }
              clearErrorsOnChange();
            }}
            disabled={isFormDisabled}
            className={fieldErrors.password ? 'border-destructive' : ''}
          />
          {fieldErrors.password && (
            <p className="text-xs text-destructive">{fieldErrors.password}</p>
          )}
        </div>

        <Button type="submit" className="w-full" disabled={isFormDisabled}>
          {buttonText}
        </Button>

        {/* Prompt and link text are SEPARATE keys because they are
            separate elements — the same shape the sign-in screen uses for
            its `login.register.prompt` / `login.register.link` footer. */}
        <p className="pt-2 text-sm text-center text-muted-foreground">
          {t('register.signIn.prompt', 'Already have an account?')}{' '}
          <Link href="/login" className="font-medium text-link hover:underline">
            {t('register.signIn.link', 'Sign in')}
          </Link>
        </p>
        </form>
      )}
    </AuthCardPage>
  );
}
