'use client';

import { useEffect, useState } from 'react';
import { api } from '@/lib/api/client';
import { Button } from '@whity/ui/button';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { Mark } from '@whity/ui/mark';
import { IconBrandGoogle, IconBrandWindows, IconLock } from '@tabler/icons-react';

/**
 * The public, display-safe shape of an enabled SSO provider, from
 * GET /api/v1/auth/sso/providers (tenant resolved by host; empty when the
 * instance SSO kill-switch is off). Only provider_key, display_name and the
 * provider's own brand are exposed — never client_id/secret/issuer.
 */
export interface SsoProvider {
  provider_key: string;
  /** The name older clients read; `display_names` wins when it has the reader's language. */
  display_name: string;
  /** WHIT-1595: the provider's name per language, `{ en: 'Orbit', ar: 'مدار' }`. */
  display_names?: Record<string, string> | null;
  /** WHIT-1595: the provider's own icon, an https address or a path on this site. */
  icon_url?: string | null;
  /** WHIT-2344: somebody new who signs in with it may make a workspace of their own here. */
  creates_workspace?: boolean;
}

/** WHIT-2344: what the operator wrote under the buttons: one line, one link, or nothing. */
export interface BesideServices {
  note?: Record<string, string> | null;
  link?: { url: string; text: Record<string, string> } | null;
}

/** The two fields as the server sends them, on the providers list and on a join page. */
export function readBeside(body: unknown): BesideServices {
  const raw = (body && typeof body === 'object' ? body : {}) as {
    sign_in_note?: BesideServices['note'];
    sign_in_link?: BesideServices['link'];
  };
  return { note: raw.sign_in_note ?? null, link: raw.sign_in_link ?? null };
}

/** The reader's language, else whichever language the operator wrote. */
function inReadersLanguage(text: Record<string, string> | null | undefined, language: string | null): string | null {
  const base = (language ?? '').toLowerCase().split('-')[0] ?? '';
  return text?.[base] || text?.en || text?.ar || null;
}

/**
 * The provider's name in `language` (or its base language, `pt` for `pt-br`),
 * else its display_name (WHIT-1595). A white-labelled Whity ID says its own
 * name in each language this way.
 */
export function providerName(provider: SsoProvider, language: string | null): string {
  const names = provider.display_names && typeof provider.display_names === 'object' ? provider.display_names : {};
  const code = (language ?? '').toLowerCase();
  const pick = (key: string): string | null => {
    const value = names[key];
    return typeof value === 'string' && value.trim() !== '' ? value.trim() : null;
  };
  return (code !== '' ? pick(code) ?? pick(code.split('-')[0] ?? '') : null) ?? provider.display_name;
}

/** Begin the hosted OIDC flow. A full-page navigation (NOT a client route):
 * the backend 302s to the provider and, on return, back to the page asked for,
 * home or /login?sso_error=… — so this must be a real document navigation. */
function startUrl(
  providerKey: string,
  { invite, form, choose, next, language }: { invite?: string; form?: string; choose?: boolean; next?: string; language: string | null },
): string {
  const base = `/api/v1/auth/sso/${encodeURIComponent(providerKey)}/start`;
  // WHIT-1168: an invitation accepted by signing in rides along to the callback,
  // with the language it was read in, which a new account starts with.
  if (invite) return `${base}?invite=${encodeURIComponent(invite)}${language ? `&lang=${encodeURIComponent(language)}` : ''}`;
  // #2355: signing in from a form's public link joins the form's workspace
  // under its sign-up rules and comes back to the form.
  // WHIT-1546: `choose` has the provider ask which account, after the form refused one.
  if (form) return `${base}?form=${encodeURIComponent(form)}${choose ? '&choose=1' : ''}`;
  // WHIT-2342: the page they asked for. The server checks it again and keeps it in its signed cookie.
  return next ? `${base}?next=${encodeURIComponent(next)}` : base;
}

/** WHIT-1549: sends the browser on to the operator's Whity ID, where a person keeps their own addresses. */
export const WHITY_ID_ADDRESSES_HREF = '/api/v1/auth/sso/email-addresses';

/**
 * The services beside each other, in the operator's order, with the operator's
 * line and link under them (WHIT-2344). Shared by every page that offers them.
 *
 * `onlyWay`: nothing else on the page has a main button. Of several services
 * the first is then the filled one. Beside an email form the form's button is
 * the main one, and a service on its own looks as it always did: outline.
 */
export function SignInServices({
  providers,
  href,
  testId,
  onlyWay,
  beside,
}: {
  providers: SsoProvider[];
  href: (providerKey: string) => string;
  /** The start of each button's test id. */
  testId: string;
  onlyWay: boolean;
  beside: BesideServices;
}) {
  const t = useTranslation('auth');
  const language = useLanguageCode();
  const note = inReadersLanguage(beside.note, language);
  const linkText = inReadersLanguage(beside.link?.text, language);

  return (
    <>
      {providers.map((provider, index) => {
        const filled = onlyWay && providers.length > 1 && index === 0;
        return (
          <Button
            key={provider.provider_key}
            asChild
            variant={filled ? 'default' : 'outline'}
            className="w-full gap-2"
            data-testid={`${testId}-${provider.provider_key}`}
          >
            <a href={href(provider.provider_key)}>
              <ProviderIcon providerKey={provider.provider_key} iconUrl={provider.icon_url} filled={filled} />
              {t('sso.signInWith', 'Continue with {provider}', {
                provider: providerName(provider, language),
              })}
            </a>
          </Button>
        );
      })}
      {(note !== null || (beside.link && linkText !== null)) && (
        <p className="text-center text-sm text-muted-foreground" dir="auto" data-testid="sign-in-note">
          {note}
          {beside.link && linkText !== null && (
            <>
              {note !== null && ' '}
              <a href={beside.link.url} className="font-medium text-link hover:underline">
                {linkText}
              </a>
            </>
          )}
        </p>
      )}
    </>
  );
}

/** What the sign-in, sign-up and invitation pages learn from the providers list. */
export interface SsoSignInInfo {
  providers: SsoProvider[];
  /** WHIT-2344: every service here makes a newcomer's workspace too, so a page may say so. */
  createsWorkspace: boolean;
  /** False when the server signs people in only through its identity provider (WHIT-1168). */
  passwordSignIn: boolean;
  /**
   * What "New here?" may offer: workspace sign-up only when the operator opened
   * it, or the one workspace's join link. A server that does not say keeps
   * "Create a workspace".
   */
  signUp: SignUpHint;
  /** WHIT-1617: people may sign in with an emailed code. */
  emailCode: boolean;
  /** The check to show before asking for that code, or null. */
  botCheck: { provider: string; site_key: string } | null;
}

export interface SignUpHint {
  workspace: boolean;
  joinSlug: string | null;
  /** WHIT-1686: the public domains the sign-in page's workspace takes sign-ups from; empty for any or none. */
  domains?: string[];
  /** WHIT-1687: a newcomer's emailed code from the sign-in page creates their account. */
  emailCode?: boolean;
}

function readSignUpHint(body: unknown): SignUpHint {
  const raw = body && typeof body === 'object' ? (body as { sign_up?: unknown }).sign_up : undefined;
  if (!raw || typeof raw !== 'object') return { workspace: true, joinSlug: null, domains: [], emailCode: false };
  const hint = raw as { workspace?: unknown; join_slug?: unknown; domains?: unknown; email_code?: unknown };
  return {
    workspace: hint.workspace !== false,
    joinSlug: typeof hint.join_slug === 'string' && hint.join_slug !== '' ? hint.join_slug : null,
    domains: Array.isArray(hint.domains)
      ? hint.domains.filter((domain): domain is string => typeof domain === 'string' && domain !== '')
      : [],
    emailCode: hint.email_code === true,
  };
}

function readEmailCode(body: unknown): Pick<SsoSignInInfo, 'emailCode' | 'botCheck'> {
  const raw = (body && typeof body === 'object' ? body : {}) as { email_code?: unknown; bot_check?: unknown };
  const check = raw.bot_check as { provider?: unknown; site_key?: unknown } | null | undefined;
  return {
    emailCode: raw.email_code === true,
    botCheck:
      check && typeof check.provider === 'string' && typeof check.site_key === 'string'
        ? { provider: check.provider, site_key: check.site_key }
        : null,
  };
}

export function ProviderIcon({
  providerKey,
  iconUrl,
  filled = false,
}: {
  providerKey: string;
  iconUrl?: string | null;
  /** On the main button, where a mark in the brand colour would not show. */
  filled?: boolean;
}) {
  // WHIT-1595: a provider's own icon wins, so a white-labelled Whity ID shows its brand.
  if (typeof iconUrl === 'string' && iconUrl !== '') {
    // eslint-disable-next-line @next/next/no-img-element -- a provider's icon from its own address
    return <img src={iconUrl} alt="" aria-hidden="true" className="h-4 w-4 object-contain" />;
  }
  if (providerKey === 'google') return <IconBrandGoogle className="h-4 w-4" aria-hidden="true" />;
  // Whity ID, the Whity identity service, keyed whity_id (SSO provider keys are [a-z0-9_]+).
  if (providerKey === 'whity_id') return <Mark size={16} label="" tone={filled ? 'onbrand' : 'auto'} />;
  if (providerKey === 'microsoft') return <IconBrandWindows className="h-4 w-4" aria-hidden="true" />;
  return <IconLock className="h-4 w-4" aria-hidden="true" />;
}

/**
 * Renders a "Sign in with <Provider>" button for each ENABLED identity provider
 * configured for the current tenant. Fetches the public providers list on mount
 * and renders nothing (no divider, no buttons) when there are none — so a
 * password-only instance is visually unchanged.
 */
export function SsoLoginButtons({
  onLoaded,
  onFailed,
  invite,
  form,
  choose,
  next,
  codeForm = false,
}: {
  /** Told once the list is in, so the page can drop the password form when it is off. */
  onLoaded?: (info: SsoSignInInfo) => void;
  /** Told when the list could not be read, so a page waiting for it can go on. */
  onFailed?: () => void;
  /** An invitation token to accept by signing in. */
  invite?: string;
  /** A form's public slug: signing in joins its workspace and returns to it (#2355). */
  form?: string;
  /** With `form`: ask the provider which account to use (WHIT-1546). */
  choose?: boolean;
  /** The page to open afterwards (WHIT-2342). A form or an invitation has its own way back. */
  next?: string;
  /** The page shows the emailed-code form when the server has it, so that form has the main button. */
  codeForm?: boolean;
} = {}) {
  const t = useTranslation('auth');
  const language = useLanguageCode();
  const [beside, setBeside] = useState<BesideServices>({});
  const [emailCode, setEmailCode] = useState(false);
  const [providers, setProviders] = useState<SsoProvider[]>([]);
  const [passwordSignIn, setPasswordSignIn] = useState(true);

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      try {
        const { data: listing, response: res } = await api.GET('/api/v1/auth/sso/providers');
        if (!res.ok) {
          if (!cancelled) onFailed?.();
          return;
        }
        const body: unknown = listing;
        const data =
          body && typeof body === 'object' && Array.isArray((body as { data?: unknown }).data)
            ? ((body as { data: unknown[] }).data as SsoProvider[])
            : [];
        const valid = data.filter(
          (p): p is SsoProvider =>
            !!p && typeof p.provider_key === 'string' && typeof p.display_name === 'string'
        );
        // Anything but an explicit false keeps the password form: the flag
        // only ever takes a way in away.
        const passwords =
          !(body && typeof body === 'object' && (body as { password_sign_in?: unknown }).password_sign_in === false);
        if (!cancelled) {
          setProviders(valid);
          setPasswordSignIn(passwords);
          setBeside(readBeside(body));
          setEmailCode(readEmailCode(body).emailCode);
          onLoaded?.({
            providers: valid,
            createsWorkspace: valid.length > 0 && valid.every((p) => p.creates_workspace === true),
            passwordSignIn: passwords,
            signUp: readSignUpHint(body),
            ...readEmailCode(body),
          });
        }
      } catch {
        // Fail closed: no buttons rendered if the listing is unavailable.
        if (!cancelled) onFailed?.();
      }
    })();
    return () => {
      cancelled = true;
    };
    // Read once on mount; onLoaded is a page callback, not a reason to refetch.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  if (providers.length === 0) {
    return null;
  }

  return (
    <div className="flex flex-col gap-3" data-testid="sso-login-buttons">
      <SignInServices
        providers={providers}
        href={(key) => startUrl(key, { invite, form, choose, next, language })}
        testId="sso-start"
        onlyWay={!passwordSignIn && !(codeForm && emailCode)}
        beside={beside}
      />
      {passwordSignIn ? (
        <div className="flex items-center gap-3">
          <span className="h-px flex-1 bg-border" />
          <span className="text-sm text-muted-foreground">{t('sso.divider', 'or with email')}</span>
          <span className="h-px flex-1 bg-border" />
        </div>
      ) : null}
    </div>
  );
}
