'use client';

import { useState } from 'react';
import { useToast } from '@/lib/toast-context';
import { useAuth } from '@/lib/auth-context';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { AdminHeader } from '@/components/admin/admin-header';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Input } from '@/components/ui/input';
import { FieldSelect } from '@/components/field-select';
import { Switch } from '@whity/ui/switch';
import { Badge } from '@whity/ui/badge';
import { AccessDenied } from '@/components/ui/access-denied';
import {
  IconAlertCircle,
  IconCopy,
  IconEdit,
  IconPlus,
  IconShieldLock,
  IconTrash,
} from '@tabler/icons-react';
import { useTranslation } from '@whity/features/i18n';
import { api } from '@/lib/api/client';
import {
  RegistrySettingControl,
  type RegistryEntry,
  type SettingsMap,
} from '../settings-shared';
import { useSettingsRefusal } from '../use-settings-refusal';
import { WhityIdConnectCard } from '@/components/admin/whity-id-connect-card';
import { SignInServicesCard } from '@/components/admin/sign-in-services-card';

/** Only the system tenant (id 0) is the operator/global scope. */
const SYSTEM_TENANT_ID = 0;
const AUTH_PROVIDERS_MANAGE = 'auth_providers:manage';

/** Provider keys the backend accepts (IdentityProvidersApiHandler::ALLOWED_PROVIDERS). */
const PROVIDER_KEYS = ['google', 'microsoft', 'oidc', 'whity_id'] as const;
type ProviderKey = (typeof PROVIDER_KEYS)[number];

const PROVIDER_LABELS: Record<ProviderKey, string> = {
  google: 'Google',
  microsoft: 'Microsoft',
  oidc: 'Generic OpenID Connect',
  whity_id: 'Whity ID',
};

/** Sensible issuer defaults offered when adding a provider (operator can edit). */
const ISSUER_SUGGESTIONS: Record<ProviderKey, string> = {
  google: 'https://accounts.google.com',
  microsoft: 'https://login.microsoftonline.com/common/v2.0',
  oidc: '',
  whity_id: 'https://id.whity.dev',
};

const DEFAULT_SCOPES = 'openid email profile';

/** The display-safe identity provider returned by GET /api/v1/identity-providers. */
interface IdentityProvider {
  id: number;
  provider_key: string;
  display_name: string;
  client_id: string;
  has_secret: boolean;
  issuer: string;
  discovery_url: string | null;
  scopes: string;
  domain: string | null;
  enabled: boolean;
  /** WHIT-1595: the provider's name per language, and its icon. */
  display_names?: Record<string, string> | null;
  icon_url?: string | null;
}

interface ProviderForm {
  provider_key: ProviderKey;
  display_name: string;
  client_id: string;
  client_secret: string;
  issuer: string;
  discovery_url: string;
  scopes: string;
  domain: string;
  enabled: boolean;
  /** The other languages' names, kept as they are; only Arabic is edited here. */
  display_names: Record<string, string>;
  display_name_ar: string;
  icon_url: string;
}

function emptyForm(): ProviderForm {
  return {
    provider_key: 'google',
    display_name: PROVIDER_LABELS.google,
    client_id: '',
    client_secret: '',
    issuer: ISSUER_SUGGESTIONS.google,
    discovery_url: '',
    scopes: DEFAULT_SCOPES,
    domain: '',
    enabled: true,
    display_names: {},
    display_name_ar: '',
    icon_url: '',
  };
}

function formForEdit(p: IdentityProvider): ProviderForm {
  const key = (PROVIDER_KEYS as readonly string[]).includes(p.provider_key)
    ? (p.provider_key as ProviderKey)
    : 'oidc';
  return {
    provider_key: key,
    display_name: p.display_name,
    client_id: p.client_id,
    client_secret: '', // write-only: blank keeps the stored secret
    issuer: p.issuer,
    discovery_url: p.discovery_url ?? '',
    scopes: p.scopes,
    domain: p.domain ?? '',
    enabled: p.enabled,
    display_names: { ...(p.display_names ?? {}) },
    display_name_ar: p.display_names?.ar ?? '',
    icon_url: p.icon_url ?? '',
  };
}

/**
 * Identity providers (SSO / OIDC) admin — WC-7b3d9f2c.
 *
 * Configure "Sign in with …" providers. Gated on `auth_providers:manage`. The
 * API is tenant-scoped: the system-tenant superuser manages the operator/global
 * provider; a regular tenant admin manages that tenant's own — the same
 * endpoints serve both, scoped server-side by tenant context. The client secret
 * is write-only: we only ever show whether one is set (`has_secret`) and offer a
 * "replace secret" input; on edit the field is omitted to keep the stored value.
 */
export default function SsoProvidersPage() {
  const { addToast } = useToast();
  const { user } = useAuth();
  const { hasPermission, loading: capsLoading } = useCapabilities();
  const t = useTranslation('admin');
  const refusal = useSettingsRefusal();

  const canManage = hasPermission(AUTH_PROVIDERS_MANAGE);
  const isSystemTenant = user?.tenant_id === SYSTEM_TENANT_ID;

  // Read the browser origin lazily (only used once providers load or the form
  // opens — both client-driven — so it never renders during SSR/hydration).
  const [origin] = useState(() => (typeof window !== 'undefined' ? window.location.origin : ''));

  const [editing, setEditing] = useState<IdentityProvider | null>(null);
  const [adding, setAdding] = useState(false);
  const [pendingDelete, setPendingDelete] = useState<number | null>(null);

  // Load the tenant-scoped provider list (server authorizes by cookie regardless
  // of the client capability check below). `refetch` re-runs it after mutations.
  const {
    data: providers,
    error: loadError,
    refetch,
  } = useFetch<IdentityProvider[]>(async () => {
    const { data: body, response: res, error } = await api.GET('/api/v1/identity-providers');
    if (!res.ok) {
      throw new Error(
        refusal(error, t('settings.sso.error.load', 'Failed to load identity providers'), res.status)
      );
    }
    return body && typeof body === 'object' && Array.isArray((body as { data?: unknown }).data)
      ? ((body as { data: IdentityProvider[] }).data)
      : [];
  }, []);

  const redirectUriFor = (providerKey: string): string =>
    `${origin}/api/v1/auth/sso/${providerKey}/callback`;

  if (capsLoading) {
    return (
      <div className="flex items-center justify-center min-h-[400px]">
        <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-primary" />
      </div>
    );
  }

  if (!canManage) {
    return (
      <AccessDenied
        description={t(
          'settings.sso.accessDenied',
          'You need the {permission} permission to configure single sign-on.',
          { permission: AUTH_PROVIDERS_MANAGE }
        )}
        action={
          <Button onClick={() => window.history.back()} variant="outline">
            {t('settings.sso.goBack', 'Go Back')}
          </Button>
        }
      />
    );
  }

  const closeForm = () => {
    setAdding(false);
    setEditing(null);
  };

  const handleDelete = async (id: number) => {
    const { response: res, error } = await api.DELETE('/api/v1/identity-providers/{id}', {
      params: { path: { id } },
    });
    if (!res.ok && res.status !== 204) {
      addToast(
        refusal(error, t('settings.sso.error.delete', 'Failed to delete provider'), res.status),
        'error'
      );
      return;
    }
    addToast(t('settings.sso.toast.deleted', 'Identity provider deleted.'), 'success');
    setPendingDelete(null);
    if (editing?.id === id) closeForm();
    refetch();
  };

  return (
    <div className="space-y-8 max-w-4xl mx-auto px-4 md:px-0 pb-16">
      <AdminHeader
        title={t('settings.sso.title', 'Single sign-on')}
        description={
          isSystemTenant
            ? t(
                'settings.sso.description.system',
                'Configure the operator (global) identity providers offered on every workspace that has not set its own.'
              )
            : t(
                'settings.sso.description.tenant',
                "Configure the identity providers your workspace's members can sign in with."
              )
        }
        action={
          !adding && !editing ? (
            <Button
              className="gap-2"
              data-testid="sso-add-provider"
              onClick={() => {
                setEditing(null);
                setAdding(true);
              }}
            >
              <IconPlus className="w-4 h-4" />
              {t('settings.sso.addProvider', 'Add provider')}
            </Button>
          ) : undefined
        }
      />

      {isSystemTenant && <SsoMasterToggle addToast={addToast} />}

      {/* WHIT-1623: one press registers this installation in Whity ID. */}
      {isSystemTenant && <WhityIdConnectCard addToast={addToast} onChanged={refetch} />}

      <div className="flex items-center gap-2 text-sm text-muted-foreground">
        <IconShieldLock className="w-4 h-4 text-primary" aria-hidden="true" />
        <span>
          {t('settings.sso.scope.label', 'Scope:')}{' '}
          <span className="font-medium text-foreground">
            {isSystemTenant
              ? t('settings.sso.scope.operator', 'Operator (global)')
              : t('settings.sso.scope.workspace', 'This workspace')}
          </span>
        </span>
      </div>

      {(adding || editing) && (
        <ProviderFormCard
          key={editing?.id ?? 'new'}
          initial={editing ? formForEdit(editing) : emptyForm()}
          editing={editing}
          redirectUriFor={redirectUriFor}
          onCancel={closeForm}
          onSaved={() => {
            closeForm();
            refetch();
          }}
          addToast={addToast}
        />
      )}

      {loadError && (
        <Alert>{loadError}</Alert>
      )}

      {providers === null ? (
        <div className="space-y-3">
          {[0, 1].map((i) => (
            <div key={i} className="h-24 animate-pulse rounded-lg bg-muted/40" />
          ))}
        </div>
      ) : providers.length === 0 && !adding && !editing ? (
        <Card className="border border-dashed border-border bg-card/50">
          <CardContent className="flex flex-col items-center gap-2 py-10 text-center">
            <IconShieldLock className="w-8 h-8 text-muted-foreground" aria-hidden="true" />
            <p className="text-sm text-muted-foreground">
              {t(
                'settings.sso.empty',
                'No identity providers configured yet. Add one to offer “Sign in with…” on the login screen.'
              )}
            </p>
          </CardContent>
        </Card>
      ) : (
        <div className="space-y-3">
          {providers.map((p) => (
            <Card
              key={p.id}
              data-testid={`sso-provider-${p.id}`}
              className="border border-border bg-card shadow-sm"
            >
              <CardContent className="flex flex-col gap-4 py-4 md:flex-row md:items-start md:justify-between">
                <div className="min-w-0 space-y-1.5">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-medium text-foreground">{p.display_name}</span>
                    <Badge variant="secondary" className="text-xs uppercase">
                      {p.provider_key}
                    </Badge>
                    <Badge
                      data-testid={`sso-status-${p.id}`}
                      variant={p.enabled ? 'default' : 'outline'}
                      className="text-xs"
                    >
                      {p.enabled
                        ? t('settings.sso.status.enabled', 'Enabled')
                        : t('settings.sso.status.disabled', 'Disabled')}
                    </Badge>
                    <Badge variant={p.has_secret ? 'secondary' : 'destructive'} className="text-xs">
                      {p.has_secret
                        ? t('settings.sso.secret.set', 'Secret set')
                        : t('settings.sso.secret.none', 'No secret')}
                    </Badge>
                  </div>
                  <p className="truncate text-xs text-muted-foreground">
                    <span className="text-foreground/70">
                      {t('settings.sso.provider.issuer.label', 'Issuer:')}
                    </span>{' '}
                    {p.issuer}
                  </p>
                  <RedirectUri uri={redirectUriFor(p.provider_key)} addToast={addToast} />
                </div>
                <div className="flex shrink-0 items-center gap-2">
                  {pendingDelete === p.id ? (
                    <>
                      <span className="text-xs text-muted-foreground">
                        {t('settings.sso.delete.confirm', 'Delete?')}
                      </span>
                      <Button
                        variant="destructive"
                        size="sm"
                        data-testid={`sso-confirm-delete-${p.id}`}
                        onClick={() => void handleDelete(p.id)}
                      >
                        {t('settings.sso.delete.confirmYes', 'Yes, delete')}
                      </Button>
                      <Button variant="ghost" size="sm" onClick={() => setPendingDelete(null)}>
                        {t('settings.sso.delete.cancel', 'Cancel')}
                      </Button>
                    </>
                  ) : (
                    <>
                      <Button
                        variant="outline"
                        size="sm"
                        className="gap-1"
                        data-testid={`sso-edit-${p.id}`}
                        onClick={() => {
                          setAdding(false);
                          setEditing(p);
                        }}
                      >
                        <IconEdit className="w-3.5 h-3.5" />
                        {t('settings.sso.provider.edit', 'Edit')}
                      </Button>
                      <Button
                        variant="ghost"
                        size="sm"
                        className="gap-1 text-destructive"
                        data-testid={`sso-delete-${p.id}`}
                        onClick={() => setPendingDelete(p.id)}
                      >
                        <IconTrash className="w-3.5 h-3.5" />
                        {t('settings.sso.provider.delete', 'Delete')}
                      </Button>
                    </>
                  )}
                </div>
              </CardContent>
            </Card>
          ))}
        </div>
      )}

      {/* WHIT-2344: how the services look beside each other. */}
      {isSystemTenant && providers !== null && providers.length > 0 && (
        <SignInServicesCard providers={providers} addToast={addToast} />
      )}
    </div>
  );
}

const SSO_ENABLED_KEY = 'auth.sso_enabled';
/** With that switch off: people may still link the provider, for AI apps (WHIT-2339). */
const SSO_LINK_ONLY_KEY = 'auth.sso_link_only';
/** People are matched by email for the AI apps they allow at the provider (WHIT-2340). */
const EMAIL_MATCH_KEY = 'auth.ai_app_email_match';
/** Whose people that covers: `members`, or `members_customers`. */
const EMAIL_MATCH_WHO_KEY = 'auth.ai_app_email_match_who';
/** The provider reads at most this many people; a longer list is refused whole. */
const MOST_PEOPLE_READ = 20000;

/**
 * The instance-wide "is SSO on at all" switch (formerly Global Settings'
 * "Sign-in & SSO" section). System-tenant only — when off, every configured
 * identity provider is disabled instance-wide regardless of its own
 * `enabled` flag, so it lives right above the provider list it gates. Under it,
 * the one use an operator may leave open then: linking, for AI apps; and whether
 * people are matched by email instead of linking, with whom that covers.
 */
function SsoMasterToggle({ addToast }: { addToast: ReturnType<typeof useToast>['addToast'] }) {
  const t = useTranslation('admin');
  const refusal = useSettingsRefusal();

  const { data, error, refetch } = useFetch(async () => {
    const { data: body, error: getError, response: answered } = await api.GET('/api/v1/settings/global');
    if (body === undefined) {
      throw new Error(
        refusal(
          getError,
          t('settings.sso.masterToggle.error.load', 'Failed to load the SSO master switch'), answered.status
        )
      );
    }
    return body.data;
  }, []);

  const [saving, setSaving] = useState(false);

  const global = data?.global as SettingsMap | undefined;
  const registry = (data?.registry ?? []) as RegistryEntry[];
  const entry = registry.find((e) => e.key === SSO_ENABLED_KEY);
  const value = global?.[SSO_ENABLED_KEY] ?? entry?.default ?? 'false';

  if (error) {
    return null; // Non-fatal: the provider list below still works.
  }
  if (!entry) {
    return null; // Backend hasn't published this key yet.
  }

  const linkOnly = registry.find((e) => e.key === SSO_LINK_ONLY_KEY);
  const emailMatch = registry.find((e) => e.key === EMAIL_MATCH_KEY);
  const emailMatchWho = registry.find((e) => e.key === EMAIL_MATCH_WHO_KEY);

  const handleToggle = async (key: string, next: string) => {
    setSaving(true);
    try {
      const { error: patchError, response: answered } = await api.PATCH('/api/v1/settings/global', {
        body: { settings: { [key]: next } },
      });
      if (patchError) {
        throw new Error(
          refusal(patchError, t('settings.sso.masterToggle.error.save', 'Failed to save'), answered.status)
        );
      }
      addToast(
        key !== SSO_ENABLED_KEY
          ? t('settings.sso.linkOnly.toast', 'Saved.')
          : next === 'true'
          ? t('settings.sso.masterToggle.toast.enabled', 'Single sign-on enabled.')
          : t('settings.sso.masterToggle.toast.disabled', 'Single sign-on disabled.'),
        'success'
      );
      refetch();
    } catch (err) {
      addToast(
        err instanceof Error
          ? err.message
          : t('settings.sso.masterToggle.error.save', 'Failed to save'),
        'error'
      );
    } finally {
      setSaving(false);
    }
  };

  return (
    <Card className="border border-border bg-card shadow-sm" data-testid="sso-master-toggle-card">
      <CardContent className="space-y-6 pt-6">
        <RegistrySettingControl
          entry={entry}
          idPrefix="sso-master"
          value={value}
          disabled={saving}
          onChange={(v) => void handleToggle(SSO_ENABLED_KEY, v)}
        />
        {linkOnly && (
          <RegistrySettingControl
            entry={linkOnly}
            idPrefix="sso-link-only"
            value={global?.[SSO_LINK_ONLY_KEY] ?? linkOnly.default ?? 'false'}
            disabled={saving}
            onChange={(v) => void handleToggle(SSO_LINK_ONLY_KEY, v)}
          />
        )}
        {emailMatch && (
          <div className="space-y-4">
            <RegistrySettingControl
              entry={emailMatch}
              idPrefix="sso-email-match"
              value={global?.[EMAIL_MATCH_KEY] ?? emailMatch.default ?? 'false'}
              disabled={saving}
              onChange={(v) => void handleToggle(EMAIL_MATCH_KEY, v)}
            />
            {emailMatchWho && (
              <EmailMatchWho
                entry={emailMatchWho}
                value={global?.[EMAIL_MATCH_WHO_KEY] ?? emailMatchWho.default ?? 'members'}
                saving={saving}
                onChange={(v) => void handleToggle(EMAIL_MATCH_WHO_KEY, v)}
              />
            )}
          </div>
        )}
      </CardContent>
    </Card>
  );
}

/**
 * Whose people are shared and matched, and what that means in numbers, before
 * it is turned on: how many people each choice shares, how many would match,
 * and how many link by hand and why. Never who.
 */
function EmailMatchWho({
  entry,
  value,
  saving,
  onChange,
}: {
  entry: RegistryEntry;
  value: string;
  saving: boolean;
  onChange: (value: string) => void;
}) {
  const t = useTranslation('admin');
  const { data, loading, error } = useFetch(async () => {
    const { data: body } = await api.GET('/api/v1/settings/ai-app-match');
    if (body === undefined) {
      throw new Error('ai-app-match');
    }
    return body.data;
  }, []);

  const customersToo = value === 'members_customers';
  const choice = (
    <RegistrySettingControl
      entry={entry}
      idPrefix="sso-email-match"
      value={customersToo ? value : 'members'}
      disabled={saving}
      optionLabel={(option) => {
        const name =
          option === 'members_customers'
            ? t('settings.sso.emailMatch.optionCustomers', 'Members and customers')
            : t('settings.sso.emailMatch.optionMembers', 'Members only');
        const counted = option === 'members_customers' ? data?.members_customers : data?.members;
        return counted ? `${name} (${counted.shared})` : name;
      }}
      onChange={onChange}
    />
  );

  if (loading) return choice;
  if (error || !data) {
    return (
      <>
        {choice}
        <p className="text-sm text-muted-foreground">
          {t('settings.sso.emailMatch.error', 'The counts couldn’t be loaded.')}
        </p>
      </>
    );
  }

  const counts = customersToo ? data.members_customers : data.members;
  const shared = (
    <div className="space-y-2 text-sm" data-testid="email-match-shared">
      <p>
        {customersToo
          ? t(
              'settings.sso.emailMatch.sharedCustomers',
              'While matching is on, the sign-in provider can read the name, email address and language of members and customers. Number of people: {count}',
              { count: counts.shared }
            )
          : t(
              'settings.sso.emailMatch.sharedMembers',
              'While matching is on, the sign-in provider can read the name, email address and language of members only, not customers. Number of people: {count}',
              { count: counts.shared }
            )}
      </p>
      {counts.shared > MOST_PEOPLE_READ && (
        <p role="status" className="font-medium">
          {t(
            'settings.sso.emailMatch.tooMany',
            'This is more than 20,000 people. At this size, automatic matching won’t work for new people.'
          )}
        </p>
      )}
    </div>
  );
  if (!data.provider) {
    return (
      <>
        {choice}
        {shared}
        <p className="text-sm text-muted-foreground">
          {t(
            'settings.sso.emailMatch.noProvider',
            'AI apps don’t sign in at a provider here yet, so nobody is matched.'
          )}
        </p>
      </>
    );
  }

  const byHand = [
    { key: 'operator', label: t('settings.sso.emailMatch.operator', 'Members of the System workspace'), count: counts.by_hand.operator },
    {
      key: 'administrator',
      label: t(
        'settings.sso.emailMatch.administrator',
        'Administrators: owners, and people whose role lets them manage, approve or delete'
      ),
      count: counts.by_hand.administrator,
    },
    { key: 'two_step', label: t('settings.sso.emailMatch.twoStep', 'People who have two-step on, or must turn it on'), count: counts.by_hand.two_step },
    {
      key: 'other_account',
      label: t('settings.sso.emailMatch.otherAccount', 'People with another sign-in account linked'),
      count: counts.by_hand.other_account,
    },
    {
      key: 'address',
      label: t(
        'settings.sso.emailMatch.address',
        'People with no confirmed email address here, or confirmed before a record was kept'
      ),
      count: counts.by_hand.address,
    },
  ].filter((row) => row.count > 0);
  const rows = [
    { key: 'match', label: t('settings.sso.emailMatch.match', 'Matched by email'), count: counts.match, reasons: [] as typeof byHand },
    { key: 'linked', label: t('settings.sso.emailMatch.linked', 'Already linked'), count: counts.linked, reasons: [] as typeof byHand },
    {
      key: 'by_hand',
      label: t('settings.sso.emailMatch.byHand', 'Link their account themselves'),
      count: byHand.reduce((sum, row) => sum + row.count, 0),
      reasons: byHand,
    },
  ];

  return (
    <>
      {choice}
      {shared}
      <div className="space-y-2 text-sm" data-testid="email-match-counts">
        <p className="font-medium text-foreground">{t('settings.sso.emailMatch.title', 'Who this covers')}</p>
        <ul className="space-y-2">
          {rows.map((row) => (
            <li key={row.key}>
              <div className="flex justify-between gap-4">
                <span>{row.label}</span>
                <span className="tabular-nums">{row.count}</span>
              </div>
              {row.reasons.length > 0 && (
                <ul className="mt-1 space-y-1 ps-4 text-muted-foreground">
                  {row.reasons.map((reason) => (
                    <li key={reason.key} className="flex justify-between gap-4">
                      <span>{reason.label}</span>
                      <span className="tabular-nums">{reason.count}</span>
                    </li>
                  ))}
                </ul>
              )}
            </li>
          ))}
        </ul>
      </div>
    </>
  );
}

/** A small inline alert used for the load-error state (token-styled). */
function Alert({ children }: { children: React.ReactNode }) {
  return (
    <div
      role="alert"
      className="flex items-start gap-2 rounded-lg border border-destructive/30 bg-destructive/10 p-3 text-sm text-destructive"
    >
      <IconAlertCircle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
      <span>{children}</span>
    </div>
  );
}

/** The read-only redirect URI with a copy-to-clipboard affordance. */
function RedirectUri({
  uri,
  addToast,
}: {
  uri: string;
  addToast: (m: string, t: 'success' | 'error' | 'info' | 'warning') => void;
}) {
  const t = useTranslation('admin');

  return (
    <div className="flex items-center gap-2">
      <code className="min-w-0 truncate rounded bg-muted px-1.5 py-0.5 text-xs text-muted-foreground">
        {uri}
      </code>
      <Button
        type="button"
        variant="ghost"
        size="icon-xs"
        aria-label={t('settings.sso.redirectUri.copy', 'Copy redirect URI')}
        onClick={() => {
          void navigator.clipboard?.writeText(uri).then(
            () => addToast(t('settings.sso.redirectUri.copied', 'Redirect URI copied.'), 'success'),
            () =>
              addToast(
                t('settings.sso.redirectUri.copyFailed', 'Could not copy to clipboard.'),
                'error'
              )
          );
        }}
      >
        <IconCopy className="h-3.5 w-3.5" />
      </Button>
    </div>
  );
}

function ProviderFormCard({
  initial,
  editing,
  redirectUriFor,
  onCancel,
  onSaved,
  addToast,
}: {
  initial: ProviderForm;
  editing: IdentityProvider | null;
  redirectUriFor: (key: string) => string;
  onCancel: () => void;
  onSaved: () => void;
  addToast: (m: string, t: 'success' | 'error' | 'info' | 'warning') => void;
}) {
  const t = useTranslation('admin');
  const refusal = useSettingsRefusal();
  const [form, setForm] = useState<ProviderForm>(initial);
  const [saving, setSaving] = useState(false);

  const set = <K extends keyof ProviderForm>(key: K, value: ProviderForm[K]) =>
    setForm((prev) => ({ ...prev, [key]: value }));

  // When adding, changing the provider preset also fills sensible issuer/name
  // defaults — but only while those fields still hold the previous preset value,
  // so an operator's edits are never clobbered.
  const onProviderKeyChange = (nextKey: ProviderKey) => {
    setForm((prev) => {
      const next = { ...prev, provider_key: nextKey };
      if (!editing) {
        if (prev.display_name === '' || prev.display_name === PROVIDER_LABELS[prev.provider_key]) {
          next.display_name = PROVIDER_LABELS[nextKey];
        }
        if (prev.issuer === '' || prev.issuer === ISSUER_SUGGESTIONS[prev.provider_key]) {
          next.issuer = ISSUER_SUGGESTIONS[nextKey];
        }
      }
      return next;
    });
  };

  const submit = async () => {
    if (form.display_name.trim() === '' || form.client_id.trim() === '' || form.issuer.trim() === '') {
      addToast(
        t('settings.sso.form.error.required', 'Display name, client ID and issuer are required.'),
        'error'
      );
      return;
    }
    if (!editing && form.client_secret.trim() === '') {
      addToast(
        t(
          'settings.sso.form.error.secretRequired',
          'A client secret is required when adding a provider.'
        ),
        'error'
      );
      return;
    }

    // Build the body. On edit, OMIT client_secret unless the operator typed a
    // replacement — an empty field keeps the stored secret.
    // WHIT-1595: Arabic joins the names kept for the other languages.
    const names: Record<string, string> = { ...form.display_names };
    delete names.ar;
    if (form.display_name_ar.trim() !== '') names.ar = form.display_name_ar.trim();
    const body: Record<string, string | boolean | Record<string, string>> = {
      provider_key: form.provider_key,
      display_name: form.display_name.trim(),
      client_id: form.client_id.trim(),
      issuer: form.issuer.trim(),
      discovery_url: form.discovery_url.trim(),
      scopes: form.scopes.trim() || DEFAULT_SCOPES,
      domain: form.domain.trim(),
      enabled: form.enabled,
      display_names: names,
      icon_url: form.icon_url.trim(),
    };
    if (form.client_secret.trim() !== '') {
      body.client_secret = form.client_secret;
    }

    setSaving(true);
    try {
      const { response: res, error } = editing
        ? await api.PATCH('/api/v1/identity-providers/{id}', {
            params: { path: { id: editing.id } },
            body,
          })
        : await api.POST('/api/v1/identity-providers', { body: body as never });
      if (!res.ok) {
        addToast(
          refusal(error, t('settings.sso.form.error.save', 'Failed to save provider'), res.status),
          'error'
        );
        return;
      }
      addToast(
        editing
          ? t('settings.sso.form.toast.updated', 'Identity provider updated.')
          : t('settings.sso.form.toast.added', 'Identity provider added.'),
        'success'
      );
      onSaved();
    } finally {
      setSaving(false);
    }
  };

  return (
    <Card className="border border-primary/30 bg-card shadow-sm" data-testid="sso-form">
      <CardHeader>
        <CardTitle className="text-lg font-semibold font-heading">
          <h2>
            {editing
              ? t('settings.sso.form.editTitle', 'Edit {name}', { name: editing.display_name })
              : t('settings.sso.form.addTitle', 'Add identity provider')}
          </h2>
        </CardTitle>
        <CardDescription className="text-sm">
          {t(
            'settings.sso.form.description',
            'Register this exact redirect URI with the provider’s OAuth client.'
          )}
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-5">
        <Field label={t('settings.sso.form.provider.label', 'Provider')} htmlFor="sso-provider-key">
          <FieldSelect
            id="sso-provider-key"
            value={form.provider_key}
            disabled={saving}
            onChange={(value) => onProviderKeyChange(value as ProviderKey)}
            options={PROVIDER_KEYS.map((k) => ({ value: k, label: PROVIDER_LABELS[k] }))}
          />
        </Field>

        <div className="space-y-1.5">
          <span className="text-sm font-medium text-foreground">
            {t('settings.sso.form.redirectUri.label', 'Redirect URI')}
          </span>
          <RedirectUri uri={redirectUriFor(form.provider_key)} addToast={addToast} />
        </div>

        <Field
          label={t('settings.sso.form.displayName.label', 'Display name')}
          htmlFor="sso-display-name"
        >
          <Input
            id="sso-display-name"
            value={form.display_name}
            disabled={saving}
            onChange={(e) => set('display_name', e.target.value)}
          />
        </Field>

        <Field
          label={t('settings.sso.form.displayNameAr.label', 'Name in Arabic')}
          htmlFor="sso-display-name-ar"
          hint={t('settings.sso.form.displayNameAr.hint', 'Shown on the sign-in button when the page is in Arabic.')}
        >
          <Input
            id="sso-display-name-ar"
            dir="rtl"
            lang="ar"
            value={form.display_name_ar}
            disabled={saving}
            onChange={(e) => set('display_name_ar', e.target.value)}
          />
        </Field>

        <Field
          label={t('settings.sso.form.iconUrl.label', 'Icon')}
          htmlFor="sso-icon-url"
          hint={t(
            'settings.sso.form.iconUrl.hint',
            'Optional. An https address or a path on this site, shown on the sign-in button.'
          )}
        >
          <Input
            id="sso-icon-url"
            dir="ltr"
            value={form.icon_url}
            disabled={saving}
            onChange={(e) => set('icon_url', e.target.value)}
          />
        </Field>

        <Field label={t('settings.sso.form.clientId.label', 'Client ID')} htmlFor="sso-client-id">
          <Input
            id="sso-client-id"
            value={form.client_id}
            disabled={saving}
            onChange={(e) => set('client_id', e.target.value)}
          />
        </Field>

        <Field
          label={t('settings.sso.form.clientSecret.label', 'Client secret')}
          htmlFor="sso-client-secret"
          hint={
            editing
              ? editing.has_secret
                ? t(
                    'settings.sso.form.clientSecret.hint.set',
                    'A secret is set. Leave blank to keep it, or type a new one to replace it.'
                  )
                : t(
                    'settings.sso.form.clientSecret.hint.unset',
                    'No secret set. Enter one to enable this provider.'
                  )
              : t(
                  'settings.sso.form.clientSecret.hint.new',
                  'Encrypted at rest; never shown again after saving.'
                )
          }
        >
          <Input
            id="sso-client-secret"
            type="password"
            autoComplete="new-password"
            placeholder={
              editing && editing.has_secret
                ? t('settings.sso.form.clientSecret.placeholder', '•••••••• (unchanged)')
                : ''
            }
            value={form.client_secret}
            disabled={saving}
            onChange={(e) => set('client_secret', e.target.value)}
          />
        </Field>

        <Field
          label={t('settings.sso.form.issuer.label', 'Issuer')}
          htmlFor="sso-issuer"
          hint={t('settings.sso.form.issuer.hint', 'https URL, e.g. https://accounts.google.com')}
        >
          <Input
            id="sso-issuer"
            type="url"
            value={form.issuer}
            disabled={saving}
            onChange={(e) => set('issuer', e.target.value)}
          />
        </Field>

        <Field
          label={t('settings.sso.form.discoveryUrl.label', 'Discovery URL')}
          htmlFor="sso-discovery-url"
          hint={t(
            'settings.sso.form.discoveryUrl.hint',
            'Optional. Defaults to <issuer>/.well-known/openid-configuration'
          )}
        >
          <Input
            id="sso-discovery-url"
            type="url"
            value={form.discovery_url}
            disabled={saving}
            onChange={(e) => set('discovery_url', e.target.value)}
          />
        </Field>

        <Field
          label={t('settings.sso.form.scopes.label', 'Scopes')}
          htmlFor="sso-scopes"
          hint={t('settings.sso.form.scopes.hint', 'Space-separated OAuth scopes.')}
        >
          <Input
            id="sso-scopes"
            value={form.scopes}
            disabled={saving}
            onChange={(e) => set('scopes', e.target.value)}
          />
        </Field>

        <Field
          label={t('settings.sso.form.domain.label', 'Domain hint')}
          htmlFor="sso-domain"
          hint={t('settings.sso.form.domain.hint', 'Optional email domain hint.')}
        >
          <Input
            id="sso-domain"
            value={form.domain}
            disabled={saving}
            onChange={(e) => set('domain', e.target.value)}
          />
        </Field>

        <div className="flex items-start justify-between gap-4 rounded-lg border border-border bg-muted/20 p-4">
          <div className="space-y-0.5">
            <label htmlFor="sso-enabled" className="text-sm font-medium text-foreground">
              {t('settings.sso.form.enabled.label', 'Enabled')}
            </label>
            <p className="text-xs text-muted-foreground">
              {t(
                'settings.sso.form.enabled.help',
                'When on, a “Sign in with {name}” button appears on the login screen.',
                {
                  name:
                    form.display_name ||
                    t('settings.sso.form.enabled.thisProvider', 'this provider'),
                }
              )}
            </p>
          </div>
          <Switch
            id="sso-enabled"
            data-testid="sso-enabled-switch"
            checked={form.enabled}
            disabled={saving}
            onCheckedChange={(v) => set('enabled', v)}
          />
        </div>

        <div className="flex justify-end gap-2 pt-2">
          <Button variant="ghost" onClick={onCancel} disabled={saving}>
            {t('settings.sso.form.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void submit()} disabled={saving} data-testid="sso-save-provider">
            {saving
              ? t('settings.sso.form.saving', 'Saving…')
              : editing
                ? t('settings.sso.form.save', 'Save changes')
                : t('settings.sso.form.add', 'Add provider')}
          </Button>
        </div>
      </CardContent>
    </Card>
  );
}

function Field({
  label,
  htmlFor,
  hint,
  children,
}: {
  label: string;
  htmlFor: string;
  hint?: string;
  children: React.ReactNode;
}) {
  return (
    <div className="space-y-1.5">
      <label htmlFor={htmlFor} className="text-sm font-medium text-foreground">
        {label}
      </label>
      {children}
      {hint && <p className="text-xs text-muted-foreground">{hint}</p>}
    </div>
  );
}
