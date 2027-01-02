'use client';

import { useCallback, useEffect, useState, useRef } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { isCustomerAreaPath, takeCustomerAreaReturn } from '@/lib/customer-area-return';
import { joinHref, readFormSlug, readJoinSlug } from '@/lib/form-return';
import { safeReturnPath } from '@/lib/return-path';
import { useAuth } from '@/lib/auth-context';
import { continueSignupPlugin } from '@/lib/signup-plugin';
import { forgetSignupPlan, signupPlanEntry } from '@/lib/signup-plan';
import { useSignupPlanNotice } from '@/hooks/use-signup-plan-notice';
import { demoEntry } from '@/lib/demo-setup';
import { useDemoNotice } from '@/hooks/use-demo-notice';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { useBranding } from '@/lib/branding-context';
import { inLanguage } from '@/lib/skin';
import { forgetLeftWorkspace, leftWorkspace } from '@/lib/workspaces/left-workspace';
import { Button } from '@whity/ui/button';
import { Input } from '@/components/ui/input';
import { OtpInput } from '@whity/ui/otp-input';
import { AuthShell } from '@/components/auth-shell';
import { SignInBrandPanel } from '@/components/auth/sign-in-brand-panel';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { EmailCodeSignIn, type EmailCodeResult } from '@/components/auth/email-code-sign-in';
import { domainList } from '@/lib/email-domain-hint';
import { SsoLoginButtons, type SignUpHint, type SsoSignInInfo } from '@/components/sso-login-buttons';
import { TwoFactorSetupWizard } from '@/components/TwoFactorSettings';
import { downloadBackupCodes } from '@/lib/backup-codes';
import { useLanguageCode, useTranslation, type TranslateFn } from '@whity/features/i18n';
import { useRoleLabel } from '@whity/features/roles/use-role-label';
import { oneEntryPerWorkspace, roleLabels } from '@/lib/workspace-memberships';
import { RoleSummary } from '@whity/ui/role-summary';
import { useRoleSummaryLabels } from '@/hooks/useRoleSummaryLabels';
import { SSO_ERROR_KEYS } from './sso-error-keys';
import { localizedText } from '@whity/ui/localized-text';
import { useHomePath } from '@/lib/branding-context';

/**
 * THIS SCREEN IS THE TRANSLATION TEMPLATE — the first one converted from
 * hardcoded English to real translations, and the shape every other screen
 * should copy.
 *
 * The four rules it demonstrates:
 *
 *  1. ONE DOMAIN PER AREA, named for the area. This screen's is `auth` — a bare
 *     slug, which is the reserved CORE namespace. A plugin's domain carries its
 *     source slug (`acme:catalog`), exactly like the resource-type registry's
 *     `acme:record`. The rule lives in src/Core/i18n/TranslationDomain.php.
 *  2. KEYS NAME THE PLACE, NOT THE WORDS: `login.email.label`, never
 *     `enter_your_email`. Rewording copy must never require renaming a key —
 *     a rename orphans that string in every other language at once.
 *  3. THE ENGLISH TEXT IS THE FALLBACK, passed inline at the call site. The
 *     screen therefore reads normally in a diff, renders correctly before the
 *     bundle loads, and survives a key that was never seeded.
 *  4. SENTENCES STAY WHOLE, with `{placeholders}` for the variable parts —
 *     never assembled by concatenating fragments, whose order differs between
 *     languages.
 *
 * The strings themselves are seeded in database/migrations/091_seed_auth_translations.php.
 */

/** Signed in at a service, but the list of workspaces couldn't be read: sign in again to choose. */
const CHOOSE_WORKSPACE = 'choose_workspace';

/**
 * Which translation keys `ssoErrorMessage` below can actually produce.
 *
 * It reaches `t()` through a variable (`t(entry.key, entry.fallback)`), which
 * no static scanner can read — so the reachable set is declared here and the
 * extractor takes the catalogue from this block rather than pretending the
 * scan saw them. The declaration is what a translator gets, so the two must
 * not drift; `web/__tests__/login-sso-key-declaration.test.ts` fails if they
 * do.
 *
 * Declared HERE and not beside the map in `./sso-error-keys`: the extractor
 * wants the declaration in the same file as the dynamic call, and it is right
 * to — it is a claim about this call site, not about that table.
 *
 * @i18n-keys auth
 *   sso.error.disabled = Single sign-on is currently disabled for this instance.
 *   sso.error.providerUnavailable = That sign-in provider is unavailable right now. Please try again later.
 *   sso.error.unknownProvider = That sign-in provider is not available.
 *   sso.error.emailUnverified = Your email with that provider is not verified. Verify it and try again.
 *   sso.error.linkConflict = An account with that email already exists. Sign in with your password to link it.
 *   sso.error.noAccount = No account here matches that identity. Ask an administrator for an invite.
 *   sso.error.noMembership = Your account has no active workspace yet. Ask an administrator for access.
 *   sso.error.paused = Your access is paused. Ask your workspace’s administrator.
 *   sso.error.needsCodeApp = This workspace requires two-step sign-in, and it can’t be set up from this way of signing in. Ask an administrator for help.
 *   sso.error.stateMismatch = Your sign-in session could not be verified. Please try again.
 *   sso.error.expired = Your sign-in attempt timed out. Please try again.
 *   sso.error.inviteInvalid = That invitation can no longer be used. Ask the workspace to send a new one.
 *   sso.error.inviteOtherEmail = That invitation was sent to another email address. Sign in with that address, or ask for a new invitation.
 *   sso.error.denied = Sign-in was cancelled.
 *   sso.error.failed = Sign-in failed. Please try again.
 */
function ssoErrorMessage(t: TranslateFn, reason: string): string {
  const entry = SSO_ERROR_KEYS[reason] ?? SSO_ERROR_KEYS.failed;
  return t(entry.key, entry.fallback);
}

/**
 * Backup/recovery codes are issued by BackupCodesService in the exact form
 * XXXX-XXXX-XXXX: 12 uppercase alphanumeric characters (A-Z, 0-9) grouped in
 * threes by hyphens (14 chars total), and the backend validates the FULL string
 * via password_verify. The full length of an unhyphenated code is 12 chars; the
 * hyphenated, ready-to-submit length is 14.
 */
const BACKUP_CODE_DIGITS = 12;
const BACKUP_CODE_LENGTH = 14;

/** Refused sign-ins after which a code by email is the main button (WHIT-1775). */
const REFUSALS_BEFORE_CODE_FIRST = 3;

/**
 * Normalize free-form user input into the canonical XXXX-XXXX-XXXX backup-code
 * form so the value submitted to the backend matches the issued code exactly.
 * Accepts input pasted with or without hyphens (and lowercase) and never
 * truncates a complete code: strip to A-Z/0-9, cap at 12 characters, then
 * re-insert the group hyphens.
 */
function formatBackupCode(raw: string): string {
  const chars = raw.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, BACKUP_CODE_DIGITS);
  const groups = chars.match(/.{1,4}/g) ?? [];
  return groups.join('-');
}

/**
 * Where the sign-in goes back to. `?next=` is the page the person asked for
 * (WHIT-2342), taken only when it is a plain page on this site. A form's public
 * link names itself as well: `?form=<public slug>&next=/forms/<id>` (#2355).
 */
interface ReturnTo {
  form: string | null;
  next: string | null;
  /** WHIT-1616: the form's workspace, when it takes sign-ups. */
  join: string | null;
  /** WHIT-1546: trying again after the form refused an account: ask which account. */
  choose?: boolean;
}

function readReturnTo(search: string): ReturnTo {
  const params = new URLSearchParams(search);
  const form = params.get('form');
  return {
    form: readFormSlug(form),
    join: readJoinSlug(params.get('join')),
    next: safeReturnPath(params.get('next')),
    choose: params.get('choose') === '1',
  };
}

/** The fixed reason in a refusal's `details`; its sentence is English only. */
function refusalReason(body: unknown): string | null {
  const details = (body as { details?: { reason?: unknown; code?: unknown } | null } | null | undefined)?.details;
  const reason = details?.reason ?? details?.code;
  return typeof reason === 'string' ? reason : null;
}

export default function LoginPage() {
  const router = useRouter();
  const homePath = useHomePath();
  const { isAuthenticated, isLoading, refreshAuth } = useAuth();
  const { addToast } = useToast();
  const demoText = useDemoNotice();
  const sayPlanNotHere = useSignupPlanNotice();
  const branding = useBranding();
  const t = useTranslation('auth');
  const roleLabel = useRoleLabel();
  const roleSummaryLabels = useRoleSummaryLabels();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [fieldErrors, setFieldErrors] = useState<{ email?: string; password?: string }>({});
  const [loginError, setLoginError] = useState<string | null>(null);
  // The last refusal was a 401: offer "New here? Create your account" in it.
  const [noMatch, setNoMatch] = useState(false);
  // WHIT-1775: how many sign-ins the server refused on this visit, and whether the last one was.
  const [refusals, setRefusals] = useState(0);
  const [refused, setRefused] = useState(false);
  // WHIT-1168: false when this server signs people in only through its
  // identity provider; then the page shows the provider and nothing else.
  const [passwordSignIn, setPasswordSignIn] = useState(true);
  // What "New here?" offers. Null until the server says, so a closed install
  // never flashes a "Create a workspace" link it would refuse.
  const [signUp, setSignUp] = useState<SignUpHint | null>(null);
  const [isSubmitting, setIsSubmitting] = useState(false);
  // Stable, so a child that re-runs on its onLoaded prop does not loop.
  const [hasProviders, setHasProviders] = useState(false);
  // WHIT-2344: how many of the services here make a newcomer's workspace; 0 unless all do.
  const [creating, setCreating] = useState(0);
  // Why the sign-in at a service didn't work, or what is left to do. On the page
  // until the person does something, and gone after a reload.
  const [ssoProblem, setSsoProblem] = useState<string | null>(null);
  // WHIT-1617: signing in with an emailed code, before or instead of a password.
  const [codeSignIn, setCodeSignIn] = useState<Pick<SsoSignInInfo, 'emailCode' | 'botCheck'>>({
    emailCode: false,
    botCheck: null,
  });
  const [usingCode, setUsingCode] = useState(false);
  const [codeStep, setCodeStep] = useState<'email' | 'code'>('email');
  // WHIT-1686: nothing to type into until the server says how people sign in
  // here, so the password form never flashes before the code form replaces it.
  const [infoLoaded, setInfoLoaded] = useState(false);
  const onSsoLoaded = useCallback((info: SsoSignInInfo) => {
    setCodeSignIn({ emailCode: info.emailCode, botCheck: info.botCheck });
    // WHIT-1620, WHIT-1686: the code comes first, also from a form's "Sign in
    // another way", because somebody who joined without choosing a password
    // has none to type.
    if (info.emailCode) setUsingCode(true);
    setHasProviders(info.providers.length > 0);
    setCreating(info.createsWorkspace ? info.providers.length : 0);
    setPasswordSignIn(info.passwordSignIn);
    setSignUp(info.signUp);
    setInfoLoaded(true);
  }, []);
  // The list could not be read: the password form, as before.
  const onSsoFailed = useCallback(() => setInfoLoaded(true), []);
  const [isMounted, setIsMounted] = useState(false);
  // WHIT-1366: leaving the only workspace ends here; say so.
  const [left, setLeft] = useState<string | null>(null);
  const [requires2fa, setRequires2fa] = useState(false);
  const [twoFactorCode, setTwoFactorCode] = useState('');
  const [twoFactorLoading, setTwoFactorLoading] = useState(false);
  const [twoFactorError, setTwoFactorError] = useState<string | null>(null);
  const [backupCodeMode, setBackupCodeMode] = useState(false);
  // Mandatory-2FA enrollment (WC-525): distinct from requires2fa above. The
  // backend returns this instead when the caller has NOT enrolled a device
  // and an admin-enforced policy's grace period has already expired — there
  // is no existing code to challenge, so it hands back a narrowly-scoped
  // enrollment_token (see TokenValidator::validateTwoFactorEnrollmentToken)
  // that lets TwoFactorSetupWizard call setup()/confirm() without a session.
  const [requiresEnrollment, setRequiresEnrollment] = useState(false);
  const [enrollmentToken, setEnrollmentToken] = useState<string | null>(null);
  // The address that was sent to set up two-step, put back for the sign-in after it.
  const enrolling = useRef('');
  // A provider signs them in without asking for the code, so afterwards the page must not promise one.
  const enrolledBy = useRef<'password' | 'provider'>('password');
  const [justEnrolled, setJustEnrolled] = useState<'password' | 'provider' | null>(null);
  // Multi-membership tenant selection (ADR 0005 §6): when login resolves to a
  // profile with 2+ active memberships, the backend returns
  // { requires_tenant_selection: true, memberships: [...] } WITHOUT minting a
  // session — the caller must pick a tenant (POST /api/v1/auth/select-tenant)
  // before a session is issued.
  const [pendingMemberships, setPendingMemberships] = useState<
    Array<{
      tenant_id: number;
      tenant_name: string;
      /** The original name's language, and the name in every language (#821). */
      tenant_name_language?: string;
      tenant_names?: Record<string, string>;
      role: string;
      roles?: string[];
    }> | null
  >(null);
  const [selectingTenant, setSelectingTenant] = useState(false);
  const readerLanguage = useLanguageCode();
  const emailInputRef = useRef<HTMLInputElement>(null);
  const recoveryCodeInputRef = useRef<HTMLInputElement>(null);

  // Mark the component as mounted and move focus to the email field. The form
  // renders enabled on the server and the first client render (isMounted=false)
  // so SSR markup matches hydration; only afterwards does it reflect the live
  // auth/submit state. The flag flip is scheduled off the synchronous effect
  // tick (a microtask) rather than set directly in the effect body, which keeps
  // it clear of React's set-state-in-effect rule while preserving the original
  // "enabled until mounted" timing. Focusing the DOM is a plain side effect.
  const [returnTo, setReturnTo] = useState<ReturnTo>({ form: null, next: null, join: null });
  // Back to the form they came from: its own page, or its public link.
  const destination = returnTo.next ?? (returnTo.form !== null ? `/f/${returnTo.form}` : homePath);
  // Signed in: a plugin sign-up link comes first, then the plan picked on the
  // website (WHIT-1983), then what was built in its demo (WHIT-1860), unless the
  // person was on their way somewhere.
  const enter = async () => {
    const onTheWay = returnTo.next !== null || returnTo.form !== null;
    const plugin = await continueSignupPlugin();
    if (plugin !== null) forgetSignupPlan();
    const plan = plugin === null && !onTheWay ? await signupPlanEntry() : null;
    if (plan?.notHere) sayPlanNotHere(plan.notHere);
    const demo = plugin === null && !plan?.path && !onTheWay ? await demoEntry() : null;
    if (demo?.notice) addToast(demoText(demo.notice), 'info', 10000);
    router.push(plugin ?? plan?.path ?? demo?.path ?? destination);
  };
  const soleJoinSlug = signUp !== null && !signUp.workspace ? signUp.joinSlug : null;
  const joinSlug = returnTo.form === null ? soleJoinSlug : hasProviders ? null : returnTo.join;
  useEffect(() => {
    const flip = Promise.resolve().then(() => {
      const asked = readReturnTo(window.location.search);
      setReturnTo(asked);
      // A customer area page kept by an earlier, unfinished sign-in doesn't win over this one.
      if (asked.next !== null && !isCustomerAreaPath(asked.next)) takeCustomerAreaReturn();
      // WHIT-1617: the code was entered on a form's page; the two-step code is next.
      if (new URLSearchParams(window.location.search).get('step') === '2fa') setRequires2fa(true);
      setLeft(leftWorkspace());
      setIsMounted(true);
    });
    void flip;
  }, []);

  // Typing starts in the password form's email box once it is drawn.
  useEffect(() => {
    if (infoLoaded && !usingCode) emailInputRef.current?.focus();
  }, [infoLoaded, usingCode]);

  // Redirect if already authenticated
  useEffect(() => {
    if (isMounted && isAuthenticated()) {
      forgetLeftWorkspace();
      router.push(destination);
    }
  }, [isAuthenticated, router, isMounted, destination]);

  // Surface the SSO return markers the backend appends on a hosted-login bounce
  // (…/login?sso_error=<reason>, ?sso=select or ?sso=enroll), then strip them from the URL so
  // a refresh or back-navigation does not say it again. Runs once on mount.
  useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    const ssoError = params.get('sso_error');
    const ssoFlow = params.get('sso');
    if (!ssoError && ssoFlow !== 'select' && ssoFlow !== 'enroll') {
      return;
    }
    if (ssoError) {
      void Promise.resolve().then(() => setSsoProblem(ssoError));
    } else if (ssoFlow === 'enroll') {
      // Signed in at the provider, and the workspace requires a code app they don't have yet:
      // the same set-up a password sign-in opens. Its token is in a cookie.
      enrolledBy.current = 'provider';
      void Promise.resolve().then(() => setRequiresEnrollment(true));
    } else {
      enrolledBy.current = 'provider';
      // The sign-in already happened at the provider, and an SSO-only account
      // has no password to retry with: read the pending selection from its
      // cookie and show the same picker a password sign-in gets. Not cancelled
      // on cleanup, because the marker is stripped below, so a Strict Mode
      // re-run would never fetch again.
      const showBounce = () => setSsoProblem(CHOOSE_WORKSPACE);
      api.GET('/api/v1/auth/select-tenant')
        .then(({ data, response }) => {
          const body = (response.ok ? data ?? null : null) as { data?: { memberships?: unknown } } | null;
          const memberships = body?.data?.memberships;
          if (Array.isArray(memberships) && memberships.length > 0) {
            setPendingMemberships(oneEntryPerWorkspace(memberships as never));
          } else {
            showBounce();
          }
        })
        .catch(showBounce);
    }
    params.delete('sso_error');
    params.delete('sso');
    const query = params.toString();
    window.history.replaceState(null, '', `${window.location.pathname}${query ? `?${query}` : ''}`);
  }, []);

  const validateFields = (): boolean => {
    const errors: { email?: string; password?: string } = {};

    if (!email.trim()) {
      errors.email = t('login.email.required', 'Email is required');
    }
    if (!password.trim()) {
      errors.password = t('login.password.required', 'Password is required');
    }

    setFieldErrors(errors);
    return Object.keys(errors).length === 0;
  };

  /** Why the server refused, when it is more than a wrong password or code (#3480). */
  const refusedWords = (status: number, body: unknown): string | null => {
    switch (refusalReason(body)) {
      case 'access_paused':
        return t('login.error.paused', 'Your access is paused. Ask your workspace’s administrator.');
      case 'workspace_closing':
        return t('login.error.closing', 'This workspace is closing. Ask an owner if you still need it.');
      case 'sign_in_expired':
        return t('login.error.expired', 'That took too long. Sign in again.');
      default:
        return status === 429 ? t('emailCode.tooMany', 'Too many tries. Wait a while, then try again.') : null;
    }
  };

  /** Back to the email and password, when the half-finished sign-in is over. */
  const startAgain = () => {
    setPendingMemberships(null);
    setRequires2fa(false);
    setBackupCodeMode(false);
    setTwoFactorError(null);
    setNoMatch(false);
    setRefused(false);
  };

  const handleSubmit = async (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();

    if (!validateFields()) {
      return;
    }

    setIsSubmitting(true);
    setLoginError(null);
    setSsoProblem(null);
    try {
      // Check for 2FA requirement first
      enrolledBy.current = 'password';
      // The client sends the CSRF header (WC-160) the auth POSTs need.
      const { data: loginBody, error: loginError_, response } = await api.POST('/api/v1/login', {
        body: { email, password } as never,
      });

      if (response.status === 202) {
        // A body-less 202 has no data at all.
        const data = ((loginBody ?? {}) as unknown) as { requires_2fa_enrollment?: boolean; enrollment_token?: string };
        if (data.requires_2fa_enrollment) {
          // Mandatory 2FA, never enrolled, grace period expired: there is no
          // code to enter — the user must set up an authenticator now.
          setRequiresEnrollment(true);
          setEnrollmentToken(typeof data.enrollment_token === 'string' ? data.enrollment_token : null);
          enrolling.current = email;
          setEmail('');
          setPassword('');
          setFieldErrors({});
        } else {
          // 2FA required
          setRequires2fa(true);
          setEmail('');
          setPassword('');
          setFieldErrors({});
        }
      } else if (response.ok) {
        const data = ((loginBody ?? {}) as unknown) as { requires_tenant_selection?: boolean; memberships?: unknown[] };
        if (data.requires_tenant_selection && Array.isArray(data.memberships)) {
          // Multi-membership profile: no session minted yet — prompt the user
          // to choose which tenant to sign in to before completing login.
          setPendingMemberships(oneEntryPerWorkspace(data.memberships as never));
          setPassword('');
          setFieldErrors({});
        } else {
          // Single-membership: session cookie already set — redirect in.
          await refreshAuth();
          await enter();
        }
      } else {
        // Said only after the right password: another password, a code or a new workspace would not help them.
        const paused = refusalReason(loginError_) === 'access_paused';
        // WHIT-1686: the same words for a wrong password and an address with
        // no account, as the server's 401 is the same for both, so nothing is
        // given away. The inline box (WC-98) says it in plain words and offers
        // the way in for somebody new; no technical toast.
        setNoMatch(response.status === 401 && !paused);
        setRefused(!paused);
        if (!paused) setRefusals((count) => count + 1);
        setLoginError(
          refusedWords(response.status, loginError_) ??
            (response.status === 401
              ? t('login.error.noMatch', 'That email and password don’t match an account here.')
              : t('login.error.retry', 'We couldn’t sign you in. Try again.'))
        );
      }
    } catch {
      // Network/transport error — no HTTP status is available.
      setNoMatch(false);
      setRefused(false);
      setLoginError(t('login.error.offline', 'We couldn’t reach the server. Check your connection and try again.'));
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleEmailCode = async (result: EmailCodeResult) => {
    if (result.kind === 'two-step') setRequires2fa(true);
    else if (result.kind === 'enrol') {
      setRequiresEnrollment(true);
      setEnrollmentToken(result.token);
    } else if (result.kind === 'choose') setPendingMemberships(oneEntryPerWorkspace(result.memberships as never));
    else if (result.kind === 'signed-in') {
      await refreshAuth();
      await enter();
    } else setLoginError(t('emailCode.pending', 'Your request to join is waiting for approval. We will email you when it is decided.'));
  };

  const handleSelectTenant = async (tenantId: number) => {
    setSelectingTenant(true);
    setLoginError(null);
    try {
      const { data: selected, error: selectError, response } = await api.POST('/api/v1/auth/select-tenant', {
        body: { tenant_id: tenantId } as never,
      });

      const body = ((selected ?? {}) as unknown) as { requires_2fa_enrollment?: boolean; enrollment_token?: string };
      if (response.status === 202 && body.requires_2fa_enrollment) {
        // That workspace requires a code app they don't have yet: no session until it is set up.
        setPendingMemberships(null);
        setRequiresEnrollment(true);
        enrolling.current = email;
        setEnrollmentToken(typeof body.enrollment_token === 'string' ? body.enrollment_token : null);
      } else if (response.ok) {
        // Session issued for the chosen tenant — redirect in.
        await refreshAuth();
        await enter();
      } else {
        if (refusalReason(selectError) === 'sign_in_expired') startAgain();
        setLoginError(
          refusedWords(response.status, selectError) ??
            (response.status === 403
              ? t('workspace.error.notMember', 'You are not a member of that workspace.')
              : t('workspace.error.failed', 'We couldn’t open that workspace. Try again.'))
        );
      }
    } catch {
      setLoginError(t('login.error.offline', 'We couldn’t reach the server. Check your connection and try again.'));
    } finally {
      setSelectingTenant(false);
    }
  };

  const handleTwoFactorSubmit = async (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();

    // Validate code length based on mode
    if (backupCodeMode) {
      if (twoFactorCode.length !== BACKUP_CODE_LENGTH) {
        setTwoFactorError(
          t('recovery.error.format', 'Recovery code must be in the format XXXX-XXXX-XXXX')
        );
        return;
      }
    } else {
      if (twoFactorCode.length !== 6) {
        setTwoFactorError(t('twoFactor.error.length', 'Code must be exactly 6 digits'));
        return;
      }
    }

    setTwoFactorLoading(true);
    setTwoFactorError(null);

    try {
      const { data: twoFactorBody, error: twoFactorFailure, response } = await api.POST('/api/v1/login/2fa', {
        body: { code: twoFactorCode } as never,
      });

      if (response.ok) {
        const data = ((twoFactorBody ?? {}) as unknown) as { requires_tenant_selection?: boolean; memberships?: unknown[] };
        if (data.requires_tenant_selection && Array.isArray(data.memberships)) {
          // Several workspaces: the code was right but no session exists yet.
          // Show the picker, the same as a sign-in without two-step.
          setPendingMemberships(oneEntryPerWorkspace(data.memberships as never));
          setRequires2fa(false);
          setBackupCodeMode(false);
          setTwoFactorCode('');
          return;
        }
        // 2FA successful - refresh auth state and redirect
        await refreshAuth();
        await enter();
      } else {
        const words = refusedWords(response.status, twoFactorFailure);
        setTwoFactorCode('');
        if (refusalReason(twoFactorFailure) === 'sign_in_expired') {
          // No code can help any more: back to the first step, which says why.
          startAgain();
          setLoginError(words);
          return;
        }
        setTwoFactorError(
          words ??
            (response.status !== 401
              ? t('twoFactor.error.generic', 'Verification failed. Please try again.')
              : backupCodeMode
              ? t('recovery.error.invalid', 'Invalid recovery code. Please try again.')
              : t('twoFactor.error.invalid', 'Invalid authenticator code. Please try again.'))
        );
      }
    } catch {
      // Network/transport error — no HTTP status is available.
      setTwoFactorError(t('login.error.offline', 'We couldn’t reach the server. Check your connection and try again.'));
      setTwoFactorCode('');
    } finally {
      setTwoFactorLoading(false);
    }
  };

  const handleEnrollmentComplete = (codes: string[]) => {
    // Auto-download backup codes, same as the in-settings wizard, since this
    // is the only time they're ever shown.
    downloadBackupCodes(codes);

    // confirm() enables 2FA but does not mint a session (WC-525) — the user
    // must sign in again, this time completing the normal requires_2fa
    // challenge with the device they just enrolled. Said on the page, not in a
    // toast: it is the next thing to do.
    setJustEnrolled(enrolledBy.current);
    setLoginError(null);
    setRequiresEnrollment(false);
    setEnrollmentToken(null);
    backToSignIn();
  };

  /** The sign-in form with the address already in it, so only the password is left to type. */
  const backToSignIn = () => {
    const address = enrolling.current;
    enrolling.current = '';
    setEmail(address);
    setTimeout(() => (address === '' ? emailInputRef.current : document.getElementById('password'))?.focus(), 0);
  };

  const handleEnrollmentCancel = () => {
    // Backing out doesn't waive the policy — the next login attempt will hit
    // the same requires_2fa_enrollment response. Just return to the login form.
    setRequiresEnrollment(false);
    setEnrollmentToken(null);
    backToSignIn();
  };

  // On server, always render as enabled to match client hydration
  // After mount, use actual state
  const isFormDisabled = isMounted ? (isSubmitting || isLoading) : false;
  const buttonText = isFormDisabled
    ? t('login.submit.pending', 'Signing in...')
    : t('login.submit', 'Sign in');

  const siteName = inLanguage(branding.skin?.brand.name, readerLanguage) ?? branding.siteName;
  // WHIT-2156: only the email is asked for, and the title says what comes next.
  const codeOnly = codeSignIn.emailCode && usingCode && !requiresEnrollment && !requires2fa && !pendingMemberships;
  const codeDomains = returnTo.form === null ? (signUp?.domains ?? []) : [];
  const subtitle = requiresEnrollment
    ? t('login.subtitle.enrollment', 'Set up two-factor authentication to continue')
    : requires2fa
      ? backupCodeMode
        ? t('login.subtitle.recovery', 'Use one of the codes you saved.')
        : t('login.subtitle.twoFactor', 'This keeps your work safe.')
      : pendingMemberships
        ? t('login.subtitle.workspace', 'Choose a workspace to continue')
        : codeOnly
          ? codeStep === 'code'
            ? undefined
            : codeDomains.length > 0
              ? t('login.subtitle.codeDomains', 'Use your {domains} email. No password needed.', { domains: domainList(codeDomains) })
              : t('login.subtitle.code', 'Use your email. No password needed.')
          : t('login.subtitle', 'Sign in to your account to continue');
  const title = requires2fa
    ? t('login.title.twoFactor', 'One more code')
    : codeOnly && codeStep === 'code'
      ? t('login.title.codeSent', 'Check your email')
      : codeOnly
        ? t('login.title.with', 'Sign in with {site}', { site: siteName })
        : t('login.welcome', 'Sign in to {site}', { site: siteName });

  // WHIT-1687: here an emailed code creates a newcomer's account, so "New
  // here?" leads to the code, not to a sign-up that asks for a password.
  const codeSignsUp = codeSignIn.emailCode && signUp?.emailCode === true && returnTo.form === null;
  const toCode = () => {
    setCodeStep('email');
    setLoginError(null);
    setNoMatch(false);
    setUsingCode(true);
  };

  // WHIT-1775: somebody who came from a form that takes a code is never left with
  // only a refusal. The offer reads the same for every refusal, so it says nothing
  // about whether the address has an account.
  const offersCode = codeSignIn.emailCode && returnTo.form !== null;
  // The way to a new password stands in the refusal itself: under the button it was
  // passed over, and people took the way for a lost code app instead (WHIT-2094).
  const offersNewPassword = noMatch && !offersCode && loginError !== null;
  const codeFirst = offersCode && refusals >= REFUSALS_BEFORE_CODE_FIRST;
  const codeInstead = offersCode
    ? t('login.refused.code', 'Get a code by email instead')
    : t('emailCode.use', 'Email me a code instead');

  // WHIT-1686: what "New here?" in a refused sign-in offers.
  const newHereAction = codeSignsUp ? (
    <button type="button" onClick={toCode} className="font-medium text-link underline hover:text-link/80" data-testid="login-no-match-sign-up">
      {t('login.join.link', 'Create your account')}
    </button>
  ) : joinSlug !== null ? (
      <Link href={joinHref(joinSlug, returnTo)} className="font-medium text-link hover:underline" data-testid="login-no-match-sign-up">
        {t('login.join.link', 'Create your account')}
      </Link>
    ) : returnTo.form === null && signUp?.workspace ? (
      <Link href="/register" className="font-medium text-link hover:underline" data-testid="login-no-match-sign-up">
        {t('login.register.link', 'Create a workspace')}
      </Link>
    ) : null;

  const signUpLinks = (
    <>
      {/* WC-235: self-service registration entry point. The prompt and
          the link text are SEPARATE keys because they are separate
          elements — not two halves of one sentence spliced together. */}
      {returnTo.form === null && signUp?.workspace && (
        <p className="text-center text-sm text-muted-foreground" data-testid="login-sign-up">
          {t('login.register.prompt', 'New here?')}{' '}
          <Link href="/register" className="font-medium text-link hover:underline">
            {t('login.register.link', 'Create a workspace')}
          </Link>
        </p>
      )}
      {/* An install that closed workspace sign-up but has one workspace
          taking sign-ups sends newcomers to its join link instead. From a
          form it is the form's own workspace, and the way back goes along
          (WHIT-1616); with a provider button, the note above says it. */}
      {codeSignsUp && !usingCode && (
        <p className="text-center text-sm text-muted-foreground" data-testid="login-sign-up">
          {t('login.register.prompt', 'New here?')}{' '}
          <button type="button" onClick={toCode} className="font-medium text-link hover:underline">
            {t('login.join.link', 'Create your account')}
          </button>
        </p>
      )}
      {!codeSignsUp && joinSlug !== null && (
        <p className="text-center text-sm text-muted-foreground" data-testid="login-sign-up">
          {t('login.register.prompt', 'New here?')}{' '}
          <Link href={joinHref(joinSlug, returnTo)} className="font-medium text-link hover:underline">
            {t('login.join.link', 'Create your account')}
          </Link>
        </p>
      )}
    </>
  );

  return (
    <AuthShell
      title={title}
      subtitle={subtitle}
      aside={<SignInBrandPanel />}
    >
      {/* MANDATORY 2FA ENROLLMENT (WC-525): the account has no device
          enrolled and the grace period has already expired, so login
          cannot be completed without setting one up first. */}
      {requiresEnrollment && (
        <TwoFactorSetupWizard
          bearerToken={enrollmentToken}
          onComplete={handleEnrollmentComplete}
          onCancel={handleEnrollmentCancel}
        />
      )}

      {/* LOGIN FORM: single sign-on first when the workspace has it, then
          email and password. */}
      {!requiresEnrollment && !requires2fa && !pendingMemberships && (
        <div className="space-y-4">
          {justEnrolled !== null && loginError === null && (
            <Alert role="status" data-testid="login-just-enrolled">
              <AlertDescription>
                {justEnrolled === 'provider'
                  ? t('twoFactor.enrolledProvider', 'Two-step sign-in is set up. Now sign in once more, the same way.')
                  : t('twoFactor.enrolled', 'Two-step sign-in is set up. Now sign in once more, and enter the code your app shows.')}
              </AlertDescription>
            </Alert>
          )}
          {left !== null && (
            <Alert role="status" data-testid="login-left-workspace">
              <AlertDescription>{t('login.leftWorkspace', 'You left {workspace}.', { workspace: left })}</AlertDescription>
            </Alert>
          )}
          {!passwordSignIn && loginError && (
            <Alert variant="destructive">
              <AlertDescription>{loginError}</AlertDescription>
            </Alert>
          )}
          {ssoProblem !== null && loginError === null && (
            <Alert variant={ssoProblem === CHOOSE_WORKSPACE ? 'info' : 'destructive'} data-testid="login-sso-problem">
              <AlertDescription>
                {ssoProblem === CHOOSE_WORKSPACE
                  ? t('sso.multipleWorkspaces', 'Your account has multiple workspaces — sign in to choose one.')
                  : ssoErrorMessage(t, ssoProblem)}
              </AlertDescription>
            </Alert>
          )}
          <SsoLoginButtons
            codeForm
            form={returnTo.form ?? undefined}
            next={returnTo.next ?? undefined}
            choose={returnTo.choose}
            onLoaded={onSsoLoaded}
            onFailed={onSsoFailed}
          />
          {!infoLoaded && <div className="h-40" aria-busy="true" data-testid="login-loading" />}
          {/* WHIT-1546 / WHIT-1327: from a form, a newcomer makes an account to
              fill it in, never a workspace of their own. */}
          {returnTo.form !== null && hasProviders && (
            <p className="text-center text-sm text-muted-foreground" data-testid="form-sign-in-note">
              {t(
                'login.form.note',
                'New here? Continue above and create your account there, with the email address the form asks for.'
              )}
            </p>
          )}
          {!passwordSignIn && !codeSignIn.emailCode && returnTo.form === null && creating > 0 && (
            <p className="text-center text-sm text-muted-foreground" data-testid="provider-only-note">
              {creating > 1
                ? t('login.providerOnly.noteMany', 'New here? Each of these buttons creates your account and your workspace.')
                : t('login.providerOnly.note', 'New here? The same button creates your account and your workspace.')}
            </p>
          )}
          {codeSignIn.emailCode && usingCode && (
            <>
              {passwordSignIn && loginError && (
                <Alert variant="info">
                  <AlertDescription>{loginError}</AlertDescription>
                </Alert>
              )}
              <EmailCodeSignIn
                form={returnTo.form ?? undefined}
                botCheck={codeSignIn.botCheck}
                domains={codeDomains}
                label={codeDomains.length > 0 ? t('login.code.email', '{site} email', { site: siteName }) : undefined}
                onStep={setCodeStep}
                onPassword={passwordSignIn ? () => setUsingCode(false) : undefined}
                initialEmail={email}
                onEmailChange={(value) => {
                  setEmail(value);
                  setSsoProblem(null);
                }}
                wide
                onDone={handleEmailCode}
              />
              {passwordSignIn && codeStep === 'email' && signUpLinks}
            </>
          )}
          {passwordSignIn && !usingCode && infoLoaded && (
          <form onSubmit={handleSubmit} className="space-y-4">
            {loginError && (
              <Alert variant="destructive" data-testid="login-error">
                <AlertDescription>
                  <span>{loginError}</span>
                  {refused && offersCode && !codeFirst && (
                    <>
                      {' '}
                      <button type="button" onClick={toCode} className="font-medium text-link underline hover:text-link/80" data-testid="login-refused-code">
                        {codeInstead}
                      </button>
                    </>
                  )}
                  {offersNewPassword && (
                    <>
                      {' '}
                      <span>{t('login.password.forgotYour', 'Forgot your password?')}</span>{' '}
                      <Link href="/forgot-password" className="font-medium text-link underline hover:text-link/80" data-testid="login-refused-new-password">
                        {t('login.refused.newPassword', 'Choose a new one')}
                      </Link>
                    </>
                  )}
                  {noMatch && !offersCode && newHereAction !== null && (
                    <>
                      {' '}
                      <span>{t('login.register.prompt', 'New here?')}</span> {newHereAction}
                    </>
                  )}
                </AlertDescription>
              </Alert>
            )}

            <div className="space-y-2">
              <label htmlFor="email" className="text-sm font-medium">
                {t('login.email.label', 'Email')}
              </label>
              <Input
                ref={emailInputRef}
                id="email"
                type="email"
                placeholder={t('login.email.placeholder', 'Enter your email')}
                value={email}
                onChange={(e) => {
                  setEmail(e.target.value);
                  setSsoProblem(null);
                  if (fieldErrors.email) {
                    setFieldErrors({ ...fieldErrors, email: undefined });
                  }
                  if (loginError) {
                    setLoginError(null);
                  }
                }}
                disabled={isFormDisabled}
                className={fieldErrors.email ? 'border-destructive' : ''}
              />
              {fieldErrors.email && <p className="text-sm text-destructive">{fieldErrors.email}</p>}
            </div>

            <div className="space-y-2">
              <label htmlFor="password" className="text-sm font-medium">
                {t('login.password.label', 'Password')}
              </label>
              <Input
                id="password"
                type="password"
                placeholder={t('login.password.placeholder', 'Enter your password')}
                value={password}
                onChange={(e) => {
                  setPassword(e.target.value);
                  setSsoProblem(null);
                  if (fieldErrors.password) {
                    setFieldErrors({ ...fieldErrors, password: undefined });
                  }
                  if (loginError) {
                    setLoginError(null);
                  }
                }}
                disabled={isFormDisabled}
                className={fieldErrors.password ? 'border-destructive' : ''}
              />
              {fieldErrors.password && <p className="text-sm text-destructive">{fieldErrors.password}</p>}
            </div>

            {codeFirst && (
              <Button type="button" className="w-full" disabled={isFormDisabled} onClick={toCode}>
                {codeInstead}
              </Button>
            )}
            <Button type="submit" variant={codeFirst ? 'outline' : 'default'} className="w-full" disabled={isFormDisabled}>
              {buttonText}
            </Button>
            {/* Once in the page: not here while the refusal above offers it. */}
            {codeSignIn.emailCode && !codeFirst && !(offersCode && refused && loginError !== null) && (
              <Button
                type="button"
                variant="outline"
                className="w-full"
                disabled={isFormDisabled}
                onClick={toCode}
              >
                {codeInstead}
              </Button>
            )}

            {/* WC-password-reset-2fa-recovery: self-service reset entry point,
                under the button as TplSignInTwoColumn draws it (WHIT-1044). */}
            {!offersNewPassword && (
              <p className="pt-2 text-center">
                <Link href="/forgot-password" className="text-sm text-muted-foreground hover:text-foreground hover:underline">
                  {t('login.password.forgotYour', 'Forgot your password?')}
                </Link>
              </p>
            )}

            {signUpLinks}

            {/* WC-password-reset-2fa-recovery: a user who ALSO lost their 2FA
                device (so "Forgot password?" alone can't get them back in)
                needs this reachable from login too. */}
            <p className="text-center text-sm text-muted-foreground">
              {t('login.recovery.prompt', 'Lost your password and your code app?')}{' '}
              <Link href="/account-recovery" className="font-medium text-link hover:underline">
                {t('login.recovery.link', 'Recover your account')}
              </Link>
            </p>
          </form>
          )}
        </div>
      )}

      {/* TENANT SELECTION (multi-membership) */}
      {pendingMemberships && !requires2fa && (
        <div className="space-y-4">
          {loginError && (
            <Alert variant="destructive">
              <AlertDescription>{loginError}</AlertDescription>
            </Alert>
          )}
          <p className="text-center text-sm text-muted-foreground">
            {t('workspace.prompt', 'Your account has access to multiple workspaces. Choose one to continue.')}
          </p>
          <div className="space-y-2">
            {pendingMemberships.map((m) => (
              <Button
                key={m.tenant_id}
                type="button"
                variant="outline"
                className="w-full justify-between gap-3"
                disabled={selectingTenant}
                onClick={() => handleSelectTenant(m.tenant_id)}
              >
                <span className="min-w-0 truncate">
                  {localizedText(m.tenant_names, readerLanguage, m.tenant_name_language, m.tenant_name)}
                </span>
                {/* First role and "+N more", never wider than its half (WHIT-1175). */}
                <RoleSummary
                  roles={roleLabels(m, roleLabel)}
                  labels={roleSummaryLabels}
                  className="max-w-[50%] shrink text-xs capitalize text-muted-foreground"
                />
              </Button>
            ))}
          </div>
          <Button
            type="button"
            variant="ghost"
            className="w-full"
            disabled={selectingTenant}
            onClick={() => {
              setPendingMemberships(null);
              setEmail('');
              setPassword('');
              setLoginError(null);
              setTimeout(() => emailInputRef.current?.focus(), 0);
            }}
          >
            {t('workspace.back', 'Back to login')}
          </Button>
        </div>
      )}

      {/* TWO-STEP CODE */}
      {requires2fa && (
        <>
          {!backupCodeMode && (
            <form onSubmit={handleTwoFactorSubmit} className="flex flex-col gap-4">
              <OtpInput
                label={t('twoFactor.code.label', 'Code from the app on your phone')}
                value={twoFactorCode}
                onChange={(code) => {
                  setTwoFactorCode(code);
                  if (twoFactorError) {
                    setTwoFactorError(null);
                  }
                }}
                helperText={t('twoFactor.instructions', 'Open your code app and type the 6 numbers next to “Whity”.')}
                errorText={twoFactorError ?? undefined}
                disabled={twoFactorLoading}
                autoFocus
              />

              <Button type="submit" disabled={twoFactorCode.length !== 6 || twoFactorLoading}>
                {twoFactorLoading ? t('twoFactor.submit.pending', 'Verifying...') : t('twoFactor.submit', 'Continue')}
              </Button>

              <Button
                type="button"
                variant="outline"
                className="w-full"
                onClick={() => {
                  setRequires2fa(false);
                  setTwoFactorCode('');
                  setTwoFactorError(null);
                  emailInputRef.current?.focus();
                }}
                disabled={twoFactorLoading}
              >
                {t('twoFactor.back', 'Start again')}
              </Button>
            </form>
          )}

          {/* RECOVERY CODE FORM */}
          {backupCodeMode && (
            <form onSubmit={handleTwoFactorSubmit} className="flex flex-col gap-4">
              {twoFactorError && (
                <Alert variant="destructive">
                  <AlertDescription>{twoFactorError}</AlertDescription>
                </Alert>
              )}

              <div className="rounded-control border border-border bg-muted/50 p-3">
                {/* The emphasised term is its own key because it is its own
                    ELEMENT (a <strong>), not because the sentence was split
                    for convenience — the remainder stays one unit. */}
                <p className="text-sm text-muted-foreground">
                  <strong className="font-semibold">{t('recovery.instructions.term', 'Recovery codes')}</strong>{' '}
                  {t(
                    'recovery.instructions',
                    'are the XXXX-XXXX-XXXX codes you saved when setting up two-factor authentication. Enter one exactly as it was issued.'
                  )}
                </p>
              </div>

              <div className="space-y-2">
                <label htmlFor="recoveryCode" className="text-sm font-medium">
                  {t('recovery.code.label', 'Recovery Code')}
                </label>
                <Input
                  ref={recoveryCodeInputRef}
                  id="recoveryCode"
                  type="text"
                  placeholder="XXXX-XXXX-XXXX"
                  value={twoFactorCode}
                  onChange={(e) => {
                    setTwoFactorCode(formatBackupCode(e.target.value));
                    if (twoFactorError) {
                      setTwoFactorError(null);
                    }
                  }}
                  disabled={twoFactorLoading}
                  maxLength={BACKUP_CODE_LENGTH}
                  dir="ltr"
                  className="text-center font-mono text-base tracking-wider"
                />
                <p className="text-sm text-muted-foreground">
                  {t('recovery.code.hint', 'Format: XXXX-XXXX-XXXX (e.g., A1B2-C3D4-E5F6)')}
                </p>
              </div>

              <Button
                type="submit"
                disabled={twoFactorCode.length !== BACKUP_CODE_LENGTH || twoFactorLoading}
              >
                {twoFactorLoading ? t('twoFactor.submit.pending', 'Verifying...') : t('recovery.submit', 'Verify Recovery Code')}
              </Button>

              <Button
                type="button"
                variant="outline"
                className="w-full"
                onClick={() => {
                  setBackupCodeMode(false);
                  setTwoFactorCode('');
                  setTwoFactorError(null);
                }}
                disabled={twoFactorLoading}
              >
                {t('recovery.back', 'Back to Authenticator')}
              </Button>
            </form>
          )}

          <p className="mt-2 text-center text-sm">
            <button
              type="button"
              onClick={() => {
                setBackupCodeMode(!backupCodeMode);
                setTwoFactorCode('');
                setTwoFactorError(null);
                if (!backupCodeMode) {
                  setTimeout(() => recoveryCodeInputRef.current?.focus(), 0);
                }
              }}
              className="font-medium text-link underline hover:text-link/80"
            >
              {backupCodeMode ? t('recovery.switchBack', 'I have my phone') : t('recovery.switch', 'I don’t have my phone')}
            </button>
          </p>
        </>
      )}
    </AuthShell>
  );
}
