'use client';

import { useAccountRefusal } from '@/components/use-account-refusal';
import { useEffect, useState } from 'react';
import { useSearchParams } from 'next/navigation';
import { api } from '@/lib/api/client';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { ProviderIcon, providerName, type SsoProvider } from '@/components/sso-login-buttons';

type Provider = SsoProvider;

interface LinkedIdentity {
  id: number;
  provider_key: string;
  email: string | null;
  /** Linked through a workspace's own provider, not the server's. */
  from_workspace?: boolean;
  /** Linked because an email address matched; AI apps can’t use it until the person links it (WHIT-2340). */
  stopped?: boolean;
}

/** The rows of a list answer, or none when the request failed. */
function rowsOf<T>(body: unknown): T[] {
  return body && typeof body === 'object' && Array.isArray((body as { data?: unknown }).data)
    ? (body as { data: T[] }).data
    : [];
}

/**
 * My settings › Password and two-step: link the server's sign-in provider, such
 * as Whity ID, to this account (WHIT-1350).
 *
 * A first sign-in with the provider links only when its verified address
 * matches this account's. Linking here works whatever the address: the person
 * is already signed in, and the provider proves who they are there. It is how
 * a platform operator who came in with a one-time link keeps a way in once
 * password sign-in is off.
 *
 * What may be linked is asked for with `link=1`: always the server's own
 * providers, while the plain list answers for the workspace that owns the
 * address. The plain list only names accounts linked through that workspace.
 *
 * Starting the link is a full navigation: the server sends the person to the
 * provider and back to this page with `?identity_link=<outcome>`.
 */
export function IdentityLinkCard() {
  const t = useTranslation('auth');
  const refused = useAccountRefusal();
  const language = useLanguageCode();
  const searchParams = useSearchParams();
  const outcome = searchParams.get('identity_link');
  const fromOperatorLink = searchParams.get('link') === 'whity_id';
  const [providers, setProviders] = useState<Provider[]>([]);
  const [addressProviders, setAddressProviders] = useState<Provider[]>([]);
  const [linked, setLinked] = useState<LinkedIdentity[]>([]);
  /** The operator keeps sign-in with the provider off: a link is for AI apps only. */
  const [linkOnly, setLinkOnly] = useState(false);
  const [loaded, setLoaded] = useState(false);
  const [removeError, setRemoveError] = useState<string | null>(null);
  const [removing, setRemoving] = useState<number | null>(null);

  const remove = async (id: number) => {
    setRemoveError(null);
    setRemoving(id);
    try {
      const { response, error } = await api.DELETE('/api/v1/me/identities/{id}', { params: { path: { id } } });
      if (response.status === 204) {
        setLinked((rows) => rows.filter((row) => row.id !== id));
        return;
      }
      setRemoveError(refused(error, t('identityLink.removeFailed', 'It wasn’t removed. Try again.')));
    } catch {
      setRemoveError(t('identityLink.removeFailed', 'It wasn’t removed. Try again.'));
    } finally {
      setRemoving(null);
    }
  };

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      try {
        const [list, here, mine] = await Promise.all([
          api.GET('/api/v1/auth/sso/providers', { params: { query: { link: '1' } } }),
          api.GET('/api/v1/auth/sso/providers'),
          api.GET('/api/v1/me/identities'),
        ]);
        if (cancelled) return;
        setProviders(rowsOf<Provider>(list.data));
        setLinkOnly((list.data as { link_only?: boolean } | undefined)?.link_only === true);
        setAddressProviders(rowsOf<Provider>(here.data));
        setLinked(rowsOf<LinkedIdentity>(mine.data));
      } catch {
        // Nothing to show: the card stays hidden.
      } finally {
        if (!cancelled) setLoaded(true);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  if (!loaded || (providers.length === 0 && linked.length === 0)) return null;

  // WHIT-2344: with several services, say which one; with one, "the provider" is clear.
  const several = new Set([...providers, ...addressProviders].map((p) => p.provider_key)).size > 1;
  const about = several ? providers.find((p) => p.provider_key === searchParams.get('provider')) : undefined;
  const provider = about ? providerName(about, language) : '';
  const namedText: Record<string, string> = {
    linked: linkOnly
      ? t(
          'identityLink.named.linkOnly',
          '{provider} is linked. AI apps that sign in with it can now work for you here. You keep signing in to this site as you do now.',
          { provider },
        )
      : t('identityLink.named.linked', '{provider} is linked. You can now sign in with it too.', { provider }),
    taken: t(
      'identityLink.named.taken',
      'That {provider} account is already linked to someone else here. Sign in there with a different account and try again.',
      { provider },
    ),
    already_linked: t(
      'identityLink.named.alreadyLinked',
      'You already have an account at {provider} linked. Remove it first to link a different one.',
      { provider },
    ),
    provider_unavailable: t(
      'identityLink.named.unavailable',
      '{provider} can’t be reached right now. Try again in a few minutes.',
      { provider },
    ),
    failed: t('identityLink.named.failed', '{provider} wasn’t linked. Try again.', { provider }),
  };
  const outcomeText: Record<string, string> = {
    linked: linkOnly
      ? t(
          'identityLink.linkOnly.linked',
          'Linked. AI apps that sign in with it can now work for you here. You keep signing in to this site as you do now.',
        )
      : t('identityLink.outcome.linked', 'Linked. From now on, sign in with it.'),
    taken: t(
      'identityLink.outcome.taken',
      'That account is already linked to someone else here. Sign in at the provider with a different account and try again.',
    ),
    already_linked: t(
      'identityLink.outcome.alreadyLinked',
      'You already have an account at this provider linked. Remove it first to link a different one.',
    ),
    sign_in_first: t('identityLink.outcome.signInFirst', 'Your session ended. Sign in again, then link.'),
    provider_unavailable: t(
      'identityLink.outcome.providerUnavailable',
      'The provider can’t be reached right now. Try again in a few minutes.',
    ),
    failed: t('identityLink.outcome.failed', 'Nothing was linked. Try again.'),
  };
  const linkedKeys = new Set(linked.filter((row) => !row.from_workspace && !row.stopped).map((row) => row.provider_key));
  const unlinkedProviders = providers.filter((p) => !linkedKeys.has(p.provider_key));
  // The hint after a one-time link asks for Whity ID, so that is the main button then.
  const mainKey = (fromOperatorLink && unlinkedProviders.find((p) => p.provider_key === 'whity_id') ? 'whity_id' : unlinkedProviders[0]?.provider_key) ?? null;
  const providerOf = (row: LinkedIdentity) =>
    (row.from_workspace ? addressProviders : [...providers, ...addressProviders]).find((p) => p.provider_key === row.provider_key);
  const nameOf = (row: LinkedIdentity) => {
    const p = providerOf(row);
    return p ? providerName(p, language) : row.provider_key;
  };

  return (
    <Card data-testid="identity-link-card">
      <CardHeader>
        <CardTitle>
          {linkOnly ? t('identityLink.linkOnly.title', 'Account for AI apps') : t('identityLink.title', 'Sign-in accounts')}
        </CardTitle>
        <CardDescription>
          {linkOnly
            ? t(
                'identityLink.linkOnly.description',
                'Link the account your AI apps sign in with, so they can work for you here. It works even if its email is different from this account’s. You keep signing in to this site as you do now.',
              )
            : t(
                'identityLink.description',
                'Link the account you sign in with, such as Whity ID. It works even if its email is different from this account’s.',
              )}
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-4">
        {outcome && outcomeText[outcome] && (
          <Alert variant={outcome === 'linked' ? 'default' : 'destructive'} data-testid="identity-link-outcome">
            <AlertDescription>{(about && namedText[outcome]) || outcomeText[outcome]}</AlertDescription>
          </Alert>
        )}
        {fromOperatorLink && !linkOnly && !outcome && unlinkedProviders.length > 0 && (
          <Alert data-testid="identity-link-operator">
            <AlertDescription>
              {t(
                'identityLink.operatorHint',
                'You signed in with a one-time link. Link your Whity ID now: the link won’t work again.',
              )}
            </AlertDescription>
          </Alert>
        )}

        {removeError && (
          <Alert variant="destructive" data-testid="identity-link-remove-error">
            <AlertDescription>{removeError}</AlertDescription>
          </Alert>
        )}

        {linked.length > 0 && (
          <ul className="space-y-2">
            {linked.map((row) => (
              <li key={row.id} className="flex items-center gap-3 text-sm">
                <ProviderIcon providerKey={row.provider_key} iconUrl={providerOf(row)?.icon_url} />
                <span className="font-medium">{nameOf(row)}</span>
                {row.email && <span className="text-muted-foreground">{row.email}</span>}
                <Button
                  variant="outline"
                  size="sm"
                  className="ms-auto"
                  disabled={removing === row.id}
                  onClick={() => void remove(row.id)}
                >
                  {t('identityLink.remove', 'Remove')}
                </Button>
              </li>
            ))}
          </ul>
        )}

        {linked.some((row) => row.stopped) && (
          <Alert data-testid="identity-link-stopped">
            <AlertDescription>
              {t(
                'identityLink.stopped',
                'AI apps can’t work for you through this account any more. It was linked automatically because your email address matched, and what you can do here now, or two-step, means you must link it yourself. Link it again below.',
              )}
            </AlertDescription>
          </Alert>
        )}

        {unlinkedProviders.length > 0 && (
          <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
            {unlinkedProviders.map((p) => (
              <Button
                key={p.provider_key}
                asChild
                variant={p.provider_key === mainKey ? 'default' : 'outline'}
                className="w-full sm:w-auto"
              >
                <a href={`/api/v1/auth/sso/${encodeURIComponent(p.provider_key)}/start?link=1`}>
                  <ProviderIcon providerKey={p.provider_key} iconUrl={p.icon_url} filled={p.provider_key === mainKey} />
                  {t('identityLink.link', 'Link {provider}', { provider: providerName(p, language) })}
                </a>
              </Button>
            ))}
          </div>
        )}
      </CardContent>
    </Card>
  );
}
