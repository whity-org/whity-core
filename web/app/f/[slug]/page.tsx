'use client';

/**
 * The page a PUBLIC form link actually opens.
 *
 * WHY THIS EXISTS. The public form API shipped first and `public_url` pointed
 * straight at it, so the link a tenant copied and sent to an applicant returned
 * raw JSON in their browser. An endpoint is not a form. This is the half a
 * person sees.
 *
 * IT IS DELIBERATELY OUTSIDE `(protected)`. The whole point is that the reader
 * has no account, so nothing here may need a session. A form that asks for a
 * sign-in only looks whether this browser already has one (`signed-in-start.tsx`).
 * It sits beside `login` and `verify/[token]` — the other
 * pages a stranger can open.
 *
 * IT ASKS FOR NOTHING IT DOES NOT NEED. No name, no email, no "who are you";
 * the form's own fields are the whole ask. Prefill cannot resolve for an
 * anonymous caller and the API sends none, so nothing here could quietly
 * identify the person filling it in.
 *
 * ONE REFUSAL SHAPE. A wrong slug, a withdrawn link, an unpublished form and a
 * malformed slug all return the same 404 by design, so a stranger cannot probe
 * which links exist. This page echoes the server's wording rather than guessing
 * a more specific reason and undoing that.
 */

import { use, useCallback, useEffect, useState } from 'react';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Button } from '@whity/ui/button';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { useUsualAnswer, type FormBannerValue } from '@whity/features/forms';
import { BuiltOnWhity } from '@whity/ui/built-on-whity';
import { OperatorCreditLine } from '@/components/operator-credit';
import { TenantLogo } from '@whity/ui/tenant-logo';
import { ReportAtFoot } from '@/components/problem-reports/report-problem';
import { PageWorkspaceProvider } from '@/lib/problem-reports/page-workspace';
import { useBranding } from '@/lib/branding-context';
import { SkinBrand } from '@/components/skin/skin-brand';
import { EmailCodeSignIn, type EmailCodeResult } from '@/components/auth/email-code-sign-in';
import { formSignInHref, joinHref, MY_SUBMISSIONS_PATH, readJoinSlug } from '@/lib/form-return';
import { openPage } from '@/lib/open-page';
import { useDirection } from '@/lib/direction-context';
import { ArabicMonthsProvider, readArabicMonths, useDateDisplay, type ArabicMonths } from '@whity/features/datetime';
import { LanguageSwitcher, useCurrentLanguage, useTranslation } from '@whity/features/i18n';
import { TurnstileWidget } from '@/components/auth/turnstile-widget';
import { useThemeMode } from '@/lib/theme-mode-context';
import {
  type Answer, type KnownFiles, type LocalizedText, type UploadedFileRef
} from '@/components/forms/form-fields';
import { FormFill, formContentLanguage, type FillableField, type FormSectionSpec } from '@/components/forms/form-fill';
import { FormHeading } from '@/components/forms/form-heading';
import { ContentDirection } from '@whity/ui/content-direction';
import { WHITY_ID_ADDRESSES_HREF } from '@/components/sso-login-buttons';
import { SignedInStartPanel, useSignedInStart } from '@/components/forms/signed-in-start';
import { DomainSentence, domainList } from '@/components/auth/domain-sentence';
import { useRefusalMessage, type RefusalBody } from '@/components/forms/form-refusals';
import { useGuidedTest } from '@/components/forms/use-guided-test';
import type { SuggestedMarks, Suggestions } from '@/components/forms/suggestions';
import { api } from '@/lib/api/client';
import { PUBLIC_RULES } from '@/lib/files/check-file';
import { sendFile, storedIn, type SendOptions } from '@/lib/files/upload';
import { useUploadPass } from '@/components/files/use-upload-pass';
import { localizedText } from '@whity/ui/localized-text';

interface PublicForm {
  slug: string;
  name: LocalizedText | string | null;
  description: string | null;
  description_i18n?: LocalizedText | [] | null;
  submit_label?: LocalizedText | null;
  /** The heading and picture written for the person filling it in (WHIT-944). */
  title?: LocalizedText | null;
  banner?: FormBannerValue | null;
  fields: FillableField[];
  sections: FormSectionSpec[];
  accepts_submissions: boolean;
  /** WHIT-1970: how many working days an answer usually takes; null when the office has not said. */
  usual_answer_days?: number | null;
  opens_at: string | null;
  closes_at: string | null;
  /** WHIT-920: the visitor signs in and fills it in at /forms/{form_id}, under their own name. */
  sign_in_required?: boolean;
  form_id?: number | null;
  /** WHIT-932: false when the workspace's plan removes "Built on Whity". */
  built_on_whity?: boolean;
  /** WHIT-2180: the workspace whose form it is: its people read a problem reported here. */
  workspace_name?: string | null;
  /** WHIT-1837: which Arabic month names the workspace's country uses. */
  arabic_months?: string;
  /** WHIT-1688: the guided way (beta) is offered. */
  guided_mode?: boolean;
  /** WHIT-1707: the server says which version this visitor gets. */
  guided_test?: boolean;
  /** WHIT-1710: suggested and quick answers in the guided way; none about the visitor. */
  suggestions?: Suggestions;
  /** WHIT-1546: with sign-in, the email domains the workspace accepts; empty for any. */
  allowed_domains?: string[];
  /** WHIT-1616: the workspace's join page, when it takes sign-ups. */
  join_slug?: string | null;
  /** WHIT-1617: the page asks for an email address and a code, with no account to make. */
  email_code?: boolean;
  /** READINESS TM-20: set when the submit asks for a bot-check token. */
  bot_check?: { provider: string; site_key: string } | null;
  /** WHIT-1443 (AP.20): from a booking's form link, what the customer gave when they booked. */
  intake?: { name: string; email: string; phone: string } | null;
}

/**
 * WHIT-1443 (AP.20): a booking's form link fills in what the customer already
 * gave, in the text fields whose key says what they hold: one for an email,
 * one for a phone or mobile, one for a name. Anything they typed stays.
 */
function intakeAnswers(fields: FillableField[], intake: NonNullable<PublicForm['intake']>): Record<string, Answer> {
  const out: Record<string, Answer> = {};
  for (const field of fields) {
    const key = field.field_key;
    if (field.field_type !== 'text') continue;
    if (/e-?mail/i.test(key) && intake.email !== '') out[key] = intake.email;
    else if (/phone|mobile/i.test(key) && intake.phone !== '') out[key] = intake.phone;
    else if (/name/i.test(key) && intake.name !== '') out[key] = intake.name;
  }
  return out;
}

/**
 * What a sign-in started here came back with (#2355): `?sso=` on this page.
 * The server joins a new person to the form's workspace under its sign-up
 * rules, or sends them back here with one of these.
 */
type SsoOutcome = 'pending' | 'domain' | 'refused' | 'closed' | 'email_unverified' | 'link_conflict' | 'provider_unavailable' | 'failed';

const SSO_OUTCOMES: readonly SsoOutcome[] = [
  'pending', 'domain', 'refused', 'closed', 'email_unverified', 'link_conflict', 'provider_unavailable', 'failed',
];

/**
 * Sign in from this form (#2355). The login page hands `form` to the sign-in
 * provider, so a new person joins this form's workspace and comes back to the
 * form, and `next` brings a password sign-in back to it too.
 */
function signInHref(slug: string, formId: number, join: string | null, choose = false): string {
  // WHIT-1546: after a refusal, `choose` has the sign-in service ask which
  // account to use, so the same refused account isn't signed straight back in.
  return formSignInHref({ form: slug, formId, join, choose });
}

/** Refusals another account can get past: trying again lets the person pick or add one. */
const PICK_ANOTHER: readonly SsoOutcome[] = ['domain', 'refused', 'email_unverified'];

/** The form names its workspace's Arabic months (WHIT-1837): on a shared address the page can't know them. */
export default function PublicFormPage({ params }: { params: Promise<{ slug: string }> }) {
  const [months, setMonths] = useState<ArabicMonths | undefined>(undefined);

  return (
    <ArabicMonthsProvider months={months}>
      <PublicFormScreen params={params} onMonths={setMonths} />
    </ArabicMonthsProvider>
  );
}

function PublicFormScreen({ params, onMonths }: { params: Promise<{ slug: string }>; onMonths: (months: ArabicMonths) => void }) {
  const { slug } = use(params);
  const { dir } = useDirection();
  const preferArabic = dir === 'rtl';
  // Safe with no provider above it — the hook is documented as non-throwing and
  // falls back to "dates are shown", which is what a page a stranger opens has
  // always done.
  const { dateTime } = useDateDisplay();
  const t = useTranslation('forms');
  const usual = useUsualAnswer();
  const refusalMessage = useRefusalMessage();

  const [form, setForm] = useState<PublicForm | null>(null);
  // Which failure, not its wording: the words are chosen when they are drawn, so a
  // language loading late can't restart the fetch below.
  const [loadError, setLoadError] = useState<'notValid' | 'loadFailed' | null>(null);
  const [loading, setLoading] = useState(true);
  const [answers, setAnswers] = useState<Record<string, Answer>>({});
  const [marks, setMarks] = useState<SuggestedMarks>({});
  // Names and sizes of this visit's uploads, so moving between steps still shows them.
  const [knownFiles, setKnownFiles] = useState<KnownFiles>({});
  // The title and description show in full at the form's start only.
  const [atStart, setAtStart] = useState(true);
  const [submitted, setSubmitted] = useState(false);
  const [reference, setReference] = useState<string | null>(null);
  const [ssoOutcome, setSsoOutcome] = useState<SsoOutcome | null>(null);
  // WHIT-1549: the refused address can be fixed in the person's Whity ID.
  const [canAddAddress, setCanAddAddress] = useState(false);
  // The bot check (TM-20): a token is single use, so a fresh one is asked
  // for after every send. `website` is the trap only a bot fills in.
  const { currentLanguage } = useCurrentLanguage();
  const { resolved: theme } = useThemeMode();
  const [botToken, setBotToken] = useState<string | null>(null);
  const [botFailed, setBotFailed] = useState(false);
  const [resetKey, setResetKey] = useState(0);
  const [website, setWebsite] = useState('');
  const [intake, setIntake] = useState<string | null>(null);
  const [kiosk, setKiosk] = useState(false);
  // WHIT-1617: signed in by a code, with something already sent from this form.
  const [hasSent, setHasSent] = useState(false);
  // Still signed in here, so no new code. Not at the desk's tablet, which many
  // people use, nor right after a sign-in that was refused.
  const returning = useSignedInStart(
    form?.sign_in_required === true && form.accepts_submissions && typeof form.form_id === 'number' && !kiosk && ssoOutcome === null
      ? form.form_id
      : null
  );
  const guidedTest = useGuidedTest(async (report, keepalive) => {
    const { data, response } = await api.POST('/api/v1/public/forms/{slug}/guided-test', {
      params: { path: { slug } },
      body: report,
      keepalive,
    });
    if (!response.ok) throw new Error(String(response.status));

    return data?.data?.version ?? null;
  });
  const askVersion = guidedTest.ask;
  const onToken = useCallback((token: string | null) => {
    setBotToken(token);
    if (token !== null) setBotFailed(false);
  }, []);
  const onBotError = useCallback(() => setBotFailed(true), []);
  const newToken = useCallback(() => {
    setBotToken(null);
    setResetKey((k) => k + 1);
  }, []);
  const passes = useUploadPass(botToken, newToken);

  useEffect(() => {
    let cancelled = false;
    const search = new URLSearchParams(window.location.search);
    const returned = search.get('sso');
    const outcome = SSO_OUTCOMES.find((o) => o === returned) ?? null;
    // WHIT-1443 (AP.20): a booking's form link, and the desk's tablet.
    const intakeToken = search.get('intake');
    const token = intakeToken !== null && /^[a-f0-9]{64}$/.test(intakeToken) ? intakeToken : null;
    const atTheDesk = search.get('kiosk') === '1';

    api.GET('/api/v1/public/forms/{slug}', { params: { path: { slug }, ...(token !== null ? { query: { intake: token } } : {}) } })
      .then(async ({ data, error, response }) => {
        const body = ((data ?? error ?? {}) as unknown) as { data?: PublicForm; error?: string };
        if (cancelled) return;
        if (!response.ok || !body.data) {
          // A wrong slug, a withdrawn link and an unpublished form are one
          // refusal by design, so this page's wording can stand in for the server's.
          setLoadError('notValid');

          return;
        }
        // The desk's tablet is many people on one device, so it takes no part in a test.
        if (body.data.guided_test === true && body.data.sign_in_required !== true && body.data.accepts_submissions && !atTheDesk) {
          await askVersion();
          if (cancelled) return;
        }
        if (body.data.arabic_months !== undefined) onMonths(readArabicMonths(body.data.arabic_months));
        setForm(body.data);
        setIntake(token);
        setKiosk(atTheDesk);
        if (body.data.intake) {
          const filled = intakeAnswers(body.data.fields, body.data.intake);
          setAnswers((current) => ({ ...filled, ...current }));
        }
        setSsoOutcome(outcome);
        setCanAddAddress(outcome === 'domain' && search.get('add') === '1');
      })
      .catch(() => {
        if (!cancelled) setLoadError('loadFailed');
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });

    return () => {
      cancelled = true;
    };
  }, [slug, askVersion, onMonths]);

  function labelOf(fieldKey: string): string {
    const field = form?.fields.find((candidate) => candidate.field_key === fieldKey);

    return (field !== undefined ? localizedText(field.label, preferArabic ? 'ar' : 'en') : '') || fieldKey;
  }

  /**
   * Upload one file against the PUBLIC form, and hand back the reference the
   * `file` answer will carry.
   *
   * A `file` field used to be stripped from this surface entirely, on the
   * grounds that every upload route was gated and a stranger could not produce
   * a reference — true about the platform, not about the field. The server now
   * serves an anonymous upload route, because unlike the person and unit
   * pickers this page still never shows, a file input asks the organisation
   * NOTHING: no list, no id resolved against their records, and one opaque
   * reference to the visitor's own bytes coming back.
   *
   * With a bot check on, the first file carries its token and the rest a pass (WHIT-2078).
   */
  async function uploadAttachment(file: File, options?: SendOptions): Promise<UploadedFileRef> {
    const send = (headers: Record<string, string>) => sendFile(`/api/v1/public/forms/${encodeURIComponent(slug)}/uploads`, file, options, headers);
    const stored = storedIn<UploadedFileRef>(form?.bot_check ? await passes.send(send, options?.signal) : await send({}), (body) =>
      refusalMessage((body ?? {}) as RefusalBody, labelOf, t('field.uploadFailed', 'That file could not be uploaded. Please try again.'))
    );
    setKnownFiles((known) => ({ ...known, [stored.reference]: { filename: stored.filename, byte_size: stored.byte_size } }));

    return stored;
  }

  /**
   * WHIT-1617: after the emailed code. Somebody who has already sent this form
   * chooses between following that and starting another; anyone else goes
   * straight to the form. A full page load, so the app starts signed in.
   */
  async function afterCode(result: EmailCodeResult): Promise<void> {
    const formId = form?.form_id;
    if (typeof formId !== 'number') return;
    if (result.kind === 'pending') {
      setSsoOutcome('pending');
      return;
    }
    if (result.kind !== 'signed-in') {
      openPage(formSignInHref({ form: slug, formId, twoStep: result.kind === 'two-step' }));
      return;
    }
    try {
      const { data } = await api.GET('/api/v1/me/form-submissions', { params: { query: { form_id: formId, limit: 1 } } });
      if (((data as { data?: unknown[] } | undefined)?.data ?? []).length > 0) {
        setHasSent(true);
        return;
      }
    } catch {
      // Not knowing costs the choice, never the form.
    }
    openPage(`/forms/${formId}`);
  }

  /** Resolves with a refusal, or null once the server has the answers. */
  async function submitAnswers(toSend: Record<string, Answer>, suggested?: { kept: number; changed: number }): Promise<RefusalBody | null> {
    // A file that has just gone used the last token, so a new one may be on its way.
    const token = form?.bot_check ? await passes.tokenReady(10_000) : null;
    if (form?.bot_check && token === null) {
      return { error: t('fill.botPending', 'Wait for the check beside the button to finish, then try again.') };
    }
    await guidedTest.beforeSubmit(suggested);
    // The client sends the CSRF header (`X-Requested-With`) a cookie-authenticated write needs.
    const { data: sentBody, error: sentError, response } = await api.POST('/api/v1/public/forms/{slug}/submissions', {
      params: { path: { slug } },
      body: { data: toSend, website, ...(token !== null ? { bot_token: token } : {}), ...(intake !== null ? { intake } : {}) } as never,
    });
    const body = ((sentBody ?? sentError ?? {}) as unknown) as RefusalBody & { data?: { reference?: string | null } };
    if (!response.ok) {
      if (form?.bot_check) newToken();

      return body;
    }

    setReference(body.data?.reference ?? null);
    guidedTest.finished();
    setSubmitted(true);

    return null;
  }

  // The workspace's brand leads: its logo above the card, and its colour on the
  // card's edge, the main button and the focus rings (the theme is already the
  // workspace's, set for the whole app from its branding).
  const branding = useBranding();
  const shell = (children: React.ReactNode) => (
    <PageWorkspaceProvider name={form?.workspace_name}>
      <main className="flex min-h-screen flex-col items-center bg-background px-4 py-10">
        <div className="w-full max-w-2xl flex-1 space-y-6">
          <div className="flex justify-center">
            {branding.skin ? (
              <SkinBrand className="block text-2xl" />
            ) : (
              <TenantLogo
                name={branding.siteName}
                src={branding.logoWideUrl ?? branding.logoSquareUrl}
                shape={branding.logoWideUrl ? 'wide' : 'square'}
                size={40}
              />
            )}
          </div>
          {children}
        </div>
        <footer className="mt-10 flex w-full max-w-2xl flex-wrap items-center justify-between gap-3">
          {/* WHIT-932: the workspace's plan may remove the credit. Until the form
              is known nothing is shown, so a workspace that removed it never sees
              it flash in while the page loads. */}
          <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
            {form !== null && form.built_on_whity !== false && (
              <>
                <BuiltOnWhity label={t('fill.builtOn', 'Built on Whity')} />
                <OperatorCreditLine credit={branding.credit} />
              </>
            )}
          </div>
          <div className="flex flex-wrap items-center gap-3">
            <LanguageSwitcher
              variant="dropdown"
              className="h-10 cursor-pointer rounded-control border border-input bg-card px-2.5 text-sm text-foreground outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/30"
            />
            <ReportAtFoot known={form !== null} />
          </div>
        </footer>
      </main>
    </PageWorkspaceProvider>
  );

  if (loading) {
    return shell(
      <Card>
        <CardContent className="py-10 text-center text-sm text-muted-foreground">{t('fill.loading', 'Loading…')}</CardContent>
      </Card>
    );
  }

  if (loadError !== null || form === null) {
    return shell(
      <Card className="border-t-4 border-t-primary">
        <CardHeader>
          <CardTitle>{t('fill.notAvailable', 'This form is not available')}</CardTitle>
          <CardDescription>
            {loadError === 'loadFailed'
              ? t('fill.loadFailed', 'This form could not be loaded. Check your connection and try again.')
              : t('fill.notValid', 'This form link is not valid, or is no longer open. Check the link you were given.')}
          </CardDescription>
        </CardHeader>
      </Card>
    );
  }

  const title =
    localizedText(form.title ?? null, preferArabic ? 'ar' : 'en') || localizedText(form.name, preferArabic ? 'ar' : 'en') || t('fill.untitled', 'Form');
  const closedOn = dateTime(form.closes_at);
  const translatedDescription = Array.isArray(form.description_i18n) ? null : form.description_i18n;
  const description = localizedText(translatedDescription, preferArabic ? 'ar' : 'en') || form.description;
  const submitLabel = localizedText(form.submit_label, preferArabic ? 'ar' : 'en') || t('fill.send', 'Send');
  // WHIT-1379: the form reads in its own language's direction; the page around it keeps the interface's.
  const content = formContentLanguage(form, form.fields, form.sections ?? [], preferArabic);

  if (submitted) {
    return shell(
      <Card className="border-t-4 border-t-primary">
        <CardHeader>
          <CardTitle>{t('fill.sentPublicTitle', 'Thank you, your response has been recorded')}</CardTitle>
          <CardDescription>
            {kiosk
              ? t('fill.sentKiosk', 'Thank you. Please hand the tablet back to the desk.')
              : t('fill.sentPublic', '{title} was submitted successfully. You may close this page.', { title })}
          </CardDescription>
          {reference !== null && (
            <p className="text-sm font-medium">{t('fill.reference', 'Your reference: {reference}', { reference })}</p>
          )}
          {!kiosk && usual(form.usual_answer_days) !== null && <p className="text-sm">{usual(form.usual_answer_days)}</p>}
        </CardHeader>
      </Card>
    );
  }

  // WHIT-1611: the sign-in button is read out with the addresses it takes.
  const joinSlug = readJoinSlug(form.join_slug ?? null);
  const domainsNote = (form.allowed_domains ?? []).length > 0 ? 'form-sign-in-domains' : undefined;

  return shell(
    // A banner leads in place of the brand-coloured top edge. Clipped, not hidden: a
    // hidden edge would stop the form's bars from sticking.
    <Card className={form.banner ? 'overflow-clip' : 'overflow-clip border-t-4 border-t-primary'}>
      <FormHeading atStart={atStart} title={title} description={description} banner={form.banner} content={content} />

      <CardContent>
        {form.accepts_submissions && form.sign_in_required === true && typeof form.form_id === 'number' ? (
          <div className="space-y-3 py-6">
            {ssoOutcome !== null && (
              <Alert variant={ssoOutcome === 'pending' ? 'info' : 'warning'} data-testid="form-sso-outcome">
                <AlertDescription>
                  {ssoOutcomeText(ssoOutcome, t, form.allowed_domains ?? [])}
                  {canAddAddress && (
                    <span className="mt-2 block">
                      {t('fill.sso.addAddress', 'You can also add an address it accepts to your account, then sign in again.')}{' '}
                      <a href={WHITY_ID_ADDRESSES_HREF} target="_blank" rel="noopener noreferrer" className="font-medium underline" data-testid="form-add-address">
                        {t('fill.sso.addAddressLink', 'Add an address to your Whity ID')}
                      </a>
                    </span>
                  )}
                </AlertDescription>
              </Alert>
            )}
            {hasSent ? (
              <div className="space-y-3" data-testid="form-already-sent">
                <p role="status" className="text-sm text-foreground">
                  {t('fill.alreadySent', 'You have already sent this form. You can see where it stands, or fill in a new one.')}
                </p>
                <div className="flex flex-wrap gap-3">
                  <Button type="button" onClick={() => openPage(MY_SUBMISSIONS_PATH)}>
                    {t('fill.seeStatus', 'See where it stands')}
                  </Button>
                  <Button type="button" variant="outline" onClick={() => openPage(`/forms/${form.form_id}`)}>
                    {t('fill.fillNew', 'Fill in a new one')}
                  </Button>
                </div>
              </div>
            ) : returning.start === null ? (
              <p className="py-4 text-center text-sm text-muted-foreground" role="status">{t('fill.loading', 'Loading…')}</p>
            ) : returning.start !== false ? (
              <SignedInStartPanel formId={form.form_id} start={returning.start} onLeave={returning.leave} />
            ) : form.email_code === true ? (
              ssoOutcome !== 'pending' && (
                <>
                  <p className="text-sm text-muted-foreground">
                    {t('fill.codeIntro', 'Enter your email address and we will send you a 6-digit code. There is no account to create. Use the same address later to see where your request stands.')}
                  </p>
                  {(form.allowed_domains ?? []).length > 0 && (
                    <p id="form-sign-in-domains" className="rounded-lg bg-muted px-3 py-2 text-base text-foreground" data-testid="form-sign-in-domains">
                      <DomainSentence
                        text={
                          form.allowed_domains?.length === 1
                            ? t('fill.codeDomains.one', 'Use your {domains} email address.')
                            : t('fill.codeDomains.many', 'Use an email address ending in {domains}.')
                        }
                        domains={form.allowed_domains ?? []}
                      />
                    </p>
                  )}
                  <EmailCodeSignIn
                    form={slug}
                    botCheck={form.bot_check}
                    describedBy={domainsNote}
                    domains={form.allowed_domains ?? []}
                    onDone={afterCode}
                    otherWay
                  />
                  <p className="text-sm text-muted-foreground">
                    <a href={signInHref(slug, form.form_id, joinSlug)} className="font-medium text-link hover:underline">
                      {t('fill.signInOther', 'Sign in another way')}
                    </a>
                  </p>
                </>
              )
            ) : (
            <>
            <p className="text-sm text-muted-foreground">
              {t('fill.signInRequired', 'Sign in to fill in this form. It is sent under your own name, so you can follow it and make changes if you are asked to.')}
            </p>
            {(form.allowed_domains ?? []).length > 0 && (
              <p id="form-sign-in-domains" className="rounded-lg bg-muted px-3 py-2 text-base text-foreground" data-testid="form-sign-in-domains">
                <DomainSentence
                  text={
                    form.allowed_domains?.length === 1
                      ? t('fill.signInDomains.one', 'Sign in or create your account with your {domains} email address.')
                      : t('fill.signInDomains.many', 'Sign in or create your account with an email address ending in {domains}.')
                  }
                  domains={form.allowed_domains ?? []}
                />
              </p>
            )}
            <div className="flex flex-wrap gap-3">
              <Button asChild>
                {ssoOutcome !== null && PICK_ANOTHER.includes(ssoOutcome) ? (
                  <a href={signInHref(slug, form.form_id, joinSlug, true)} aria-describedby={domainsNote} data-testid="form-sign-in-another">
                    {t('fill.signInAnother', 'Sign in with another account')}
                  </a>
                ) : (
                  <a href={signInHref(slug, form.form_id, joinSlug)} aria-describedby={domainsNote}>{t('fill.signIn', 'Sign in to fill it in')}</a>
                )}
              </Button>
              {/* WHIT-1616: a server with no sign-in provider has no button that
                  also makes an account. Not while one waits for approval. */}
              {joinSlug !== null && ssoOutcome !== 'pending' && (
                <Button asChild variant="outline">
                  <a href={joinHref(joinSlug, { form: slug, next: `/forms/${form.form_id}` })} aria-describedby={domainsNote} data-testid="form-create-account">
                    {t('fill.createAccount', 'Create your account')}
                  </a>
                </Button>
              )}
            </div>
            </>
            )}
          </div>
        ) : !form.accepts_submissions ? (
          <p className="py-6 text-sm text-muted-foreground">
            {/*
              No `?? form.closes_at` fallback: when the formatter declines, the
              date goes, rather than printing the wire timestamp in the browser's
              locale. The form being closed is a complete answer on its own.
            */}
            {closedOn !== null
              ? t('fill.closedOn', 'This form is not accepting responses. It closed on {date}.', { date: closedOn })
              : t('fill.closed', 'This form is not accepting responses.')}
          </p>
        ) : (
          <ContentDirection content={content}>
            <FormFill
              fields={form.fields}
              sections={form.sections ?? []}
              answers={answers}
              onAnswersChange={(next, nextMarks, byPerson) => {
                if (byPerson) guidedTest.answered();
                setAnswers(next);
                setMarks(nextMarks);
              }}
              suggestions={form.suggestions}
              suggestedMarks={marks}
              preferArabic={preferArabic}
              upload={uploadAttachment}
              fileRules={PUBLIC_RULES}
              knownFiles={knownFiles}
              submitLabel={submitLabel}
              submit={submitAnswers}
              onAtStart={setAtStart}
                  guidedAvailable={form.guided_mode === true}
              version={guidedTest.version ?? (kiosk && form.guided_test === true ? 'normal' : null)}
              onVersionChange={guidedTest.switched}
              onPlaceChange={guidedTest.placed}
              footer={
                <>
                  {/* Hidden from people and from screen readers; only a bot fills it. */}
                  <div aria-hidden="true" className="pointer-events-none absolute -start-[9999px] top-0 h-px w-px overflow-hidden opacity-0">
                    <label htmlFor="form-website">Website</label>
                    <input
                      id="form-website"
                      name="website"
                      type="text"
                      tabIndex={-1}
                      autoComplete="off"
                      value={website}
                      onChange={(e) => setWebsite(e.target.value)}
                    />
                  </div>
                  {form.bot_check?.site_key && (
                    <span className="block space-y-1.5" data-testid="form-bot-check">
                      <TurnstileWidget
                        siteKey={form.bot_check.site_key}
                        language={currentLanguage ?? 'en'}
                        theme={theme === 'dark' ? 'dark' : 'light'}
                        resetKey={resetKey}
                        onToken={onToken}
                        onError={onBotError}
                      />
                      {botFailed && (
                        <span className="block text-sm text-destructive">
                          {t('fill.botFailed', 'The check didn’t load. Refresh the page and try again.')}
                        </span>
                      )}
                    </span>
                  )}
                </>
              }
            />
          </ContentDirection>
        )}
      </CardContent>
    </Card>
  );
}

/** What came back from signing in from this form, in the reader's words (#2355). */
function ssoOutcomeText(outcome: SsoOutcome, t: ReturnType<typeof useTranslation>, domains: string[]): string {
  switch (outcome) {
    case 'pending':
      return t('fill.sso.pending', 'Your request to join is waiting for the workspace to approve it. You can fill in this form once it is accepted.');
    case 'domain':
      // WHIT-1546: say which addresses, and how to get to one.
      return domains.length > 0
        ? t('fill.sso.domainNamed', 'The account you signed in with uses an email address this workspace doesn’t accept. It accepts addresses ending in {domains}. Sign in again and pick or add an account with one of those addresses.', { domains: domainList(domains) })
        : t('fill.sso.domain', 'The account you signed in with uses an email address this workspace doesn’t accept. Sign in again and pick or add an account with an address it accepts.');
    case 'refused':
      return t('fill.sso.refused', 'That account can’t join this workspace by signing up. Contact the workspace if you think this is wrong.');
    case 'closed':
      return t('fill.sso.closed', 'This workspace isn’t taking sign-ups, so only its members can fill in this form. Ask the workspace to invite you.');
    case 'email_unverified':
      return t('fill.sso.unverified', 'That account’s email isn’t verified yet. Verify it, then try again.');
    case 'link_conflict':
      return t('fill.sso.conflict', 'An account with that email already exists but its email isn’t confirmed. Sign in with email and confirm it first.');
    case 'provider_unavailable':
      return t('fill.sso.unavailable', 'The sign-in service couldn’t be reached. Try again later.');
    default:
      return t('fill.sso.failed', 'Signing in didn’t work. Try again.');
  }
}
