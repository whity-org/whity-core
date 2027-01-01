'use client';

import { useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { useAuth } from '@/lib/auth-context';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useApproverCoverage } from '@/hooks/useApproverCoverage';
import { AdminHeader } from '@/components/admin/admin-header';
import { Input } from '@whity/ui/input';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { AccessDenied } from '@/components/ui/access-denied';
import { IconDeviceFloppy } from '@tabler/icons-react';
import { useTranslation } from '@whity/features/i18n';
import {
  SETTINGS_MANAGE,
  SYSTEM_TENANT_ID,
  RegistrySettingControl,
  featureFlagEntries,
  type RegistryEntry,
  type SettingsMap,
  type AddToast,
} from '../settings-shared';
import { useSettingErrors, useSettingsRefusal } from '../use-settings-refusal';

/**
 * Feature Flags — a generic admin surface over the registry's curated
 * capability toggles (see `SettingsRegistry::FEATURE_FLAG_KEYS` /
 * `isFeatureFlag()` server-side). Deliberately narrow: this reuses the
 * EXISTING SettingsRegistry-backed boolean settings only — no new storage, no
 * per-tenant overrides, no plugin-facing declaration system. A broader
 * platform-level feature-flags registry (dedicated table, plugin SDK
 * contribution point, percentage rollouts, ...) is tracked separately as
 * GitHub issue #326 ("Platform-level feature-flags registry", `post-launch`)
 * and is explicitly out of scope here.
 *
 * The flag SET is NOT hardcoded on the client: every registry entry carrying
 * `isFlag: true` renders here automatically ({@link featureFlagEntries}), so a
 * future flag needs only one line added to FEATURE_FLAG_KEYS server-side —
 * zero changes anywhere on the frontend.
 *
 * A SYSTEM-TENANT resource (the underlying settings are global-only, like
 * Sign-up/Email/Storage): gated on the system tenant (id 0) AND
 * settings:manage, mirroring the backend, which returns 403 for a non-system
 * caller even if they hold settings:manage (a regular tenant's admin does).
 */
export default function FeatureFlagsSettingsPage() {
  const { addToast } = useToast();
  const { user } = useAuth();
  const { hasPermission, loading: isCapabilitiesLoading } = useCapabilities();
  const t = useTranslation('admin');

  const canManage = hasPermission(SETTINGS_MANAGE);
  const isSystemTenant = user?.tenant_id === SYSTEM_TENANT_ID;

  if (isCapabilitiesLoading) {
    return (
      <div className="flex items-center justify-center min-h-[400px]">
        <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-primary"></div>
      </div>
    );
  }

  if (!isSystemTenant || !canManage) {
    // ONE translatable sentence with a {link} hole, split at render time so the
    // General link stays a link without fragmenting the sentence for translators.
    const [beforeLink, afterLink] = t(
      'settings.featureFlags.accessDenied',
      'Feature flags can only be managed from the system tenant. Your tenant’s settings are on the {link} page.'
    ).split('{link}');

    return (
      <AccessDenied
        description={
          <>
            {beforeLink}
            <Link href="/admin/settings" className="font-medium underline">
              {t('settings.featureFlags.accessDenied.link', 'General')}
            </Link>
            {afterLink}
          </>
        }
        action={
          <Button onClick={() => window.history.back()} variant="outline">
            {t('settings.featureFlags.goBack', 'Go Back')}
          </Button>
        }
      />
    );
  }

  return (
    <div className="space-y-8 max-w-4xl mx-auto px-4 md:px-0 pb-16">
      <AdminHeader
        title={t('settings.featureFlags.title', 'Feature flags')}
        description={t(
          'settings.featureFlags.description',
          'Turn platform-wide capabilities on or off for this instance.'
        )}
      />
      <FeatureFlagsForm addToast={addToast} />
    </div>
  );
}

/**
 * The one flag on this page that can produce a state the product cannot leave:
 * with approval required, a tenant whose only approver is the person whose reset
 * is parked has no way to approve it (WC-797 §4). Every other flag here only
 * turns a capability on or off, so this is the only place the deliberately
 * generic renderer above is joined by flag-specific copy — a registry entry has
 * nowhere to declare "this toggle has a precondition", and inventing that
 * mechanism for a single flag would be the larger change.
 */
const PASSWORD_RESET_APPROVAL_REQUIRED = 'auth.password_reset_approval_required';

const MAINTENANCE_ACTIVE = 'maintenance.active';
const MAINTENANCE_UNTIL = 'maintenance.until';

/** The stored ISO 8601 value as a `datetime-local` input wants it, in the reader's zone. */
function toLocalInput(value: string): string {
  if (value === '') return '';
  const when = new Date(value);
  if (Number.isNaN(when.getTime())) return '';
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${when.getFullYear()}-${pad(when.getMonth() + 1)}-${pad(when.getDate())}T${pad(when.getHours())}:${pad(when.getMinutes())}`;
}

/** What the reader picked as ISO 8601 with their offset, which is what the setting stores. */
function fromLocalInput(value: string): string {
  if (value === '') return '';
  const when = new Date(value);
  if (Number.isNaN(when.getTime())) return '';
  const offset = -when.getTimezoneOffset();
  const pad = (n: number) => String(Math.floor(Math.abs(n))).padStart(2, '0');
  return `${value}:00${offset < 0 ? '-' : '+'}${pad(offset / 60)}:${pad(offset % 60)}`;
}

function FeatureFlagsForm({ addToast }: { addToast: AddToast }) {
  const t = useTranslation('admin');
  const refusal = useSettingsRefusal();
  const errorsOf = useSettingErrors();
  const { coverage } = useApproverCoverage(true);

  const { data, loading, error, refetch } = useFetch(async () => {
    const { data: body, error: getError, response: answered } = await api.GET('/api/v1/settings/global');
    if (body === undefined) {
      throw new Error(
        refusal(getError, t('settings.featureFlags.error.load', 'Failed to load feature flags'), answered.status)
      );
    }
    return body.data;
  }, []);

  const [draft, setDraft] = useState<Record<string, string>>({});
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);

  const global = data?.global as SettingsMap | undefined;
  const registry = useMemo<RegistryEntry[]>(() => data?.registry ?? [], [data]);
  const flags = useMemo(() => featureFlagEntries(registry), [registry]);
  const dirty = Object.keys(draft).length > 0;

  useEffect(() => {
    if (error) {
      addToast(error, 'error');
    }
  }, [error, addToast]);

  const valueOf = (entry: RegistryEntry): string =>
    draft[entry.key] ?? global?.[entry.key] ?? entry.default;

  const setField = (key: string, value: string) => {
    setDraft((prev) => ({ ...prev, [key]: value }));
    setFieldErrors((prev) => {
      if (!(key in prev)) return prev;
      const next = { ...prev };
      delete next[key];
      return next;
    });
  };

  const handleSave = async () => {
    if (!global || !dirty) return;

    const settings: Record<string, string> = {};
    for (const key of Object.keys(draft)) {
      settings[key] = draft[key].trim();
    }

    setSaving(true);
    setFieldErrors({});
    try {
      const { error: patchError, response: answered } = await api.PATCH('/api/v1/settings/global', {
        body: { settings },
      });
      if (patchError) {
        setFieldErrors(errorsOf(patchError));
        throw new Error(
          refusal(patchError, t('settings.featureFlags.error.save', 'Failed to save feature flags'), answered.status)
        );
      }
      addToast(t('settings.featureFlags.saved', 'Feature flags saved.'), 'success');
      setDraft({});
      refetch();
    } catch (err) {
      addToast(
        err instanceof Error
          ? err.message
          : t('settings.featureFlags.error.save', 'Failed to save feature flags'),
        'error'
      );
    } finally {
      setSaving(false);
    }
  };

  if (loading || !global) {
    return (
      <Card className="border border-border bg-card shadow-sm">
        <CardHeader>
          <CardTitle className="text-lg font-semibold font-heading">
            <h2>{t('settings.featureFlags.card.title', 'Feature flags')}</h2>
          </CardTitle>
        </CardHeader>
        <CardContent className="space-y-4">
          {Array.from({ length: 4 }).map((_, i) => (
            <div key={i} className="h-12 animate-pulse rounded-md bg-muted/40" />
          ))}
        </CardContent>
      </Card>
    );
  }

  return (
    <div className="space-y-6">
      <Card
        data-testid="settings-section-feature-flags"
        className="border border-border bg-card shadow-sm"
      >
        <CardHeader>
          <CardTitle className="text-lg font-semibold font-heading">
            <h2>{t('settings.featureFlags.card.title', 'Feature flags')}</h2>
          </CardTitle>
          <CardDescription className="text-sm">
            {t(
              'settings.featureFlags.card.description',
              'Capability toggles for this instance. Per-tenant overrides and plugin-declared flags are not supported here (tracked separately).'
            )}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-5">
          {flags.length === 0 ? (
            <p className="text-sm text-muted-foreground">
              {t('settings.featureFlags.empty', 'No feature flags are published by this instance.')}
            </p>
          ) : (
            flags.map((entry) => (
              <div key={entry.key} className="space-y-2">
                <RegistrySettingControl
                  entry={entry}
                  idPrefix="feature-flags"
                  value={valueOf(entry)}
                  error={fieldErrors[entry.key]}
                  onChange={(value) => setField(entry.key, value)}
                />
                {entry.key === MAINTENANCE_ACTIVE && valueOf(entry) === 'true' && (
                  <div className="space-y-1">
                    <label htmlFor="maintenance-until" className="text-sm font-medium">
                      {t('settings.featureFlags.maintenance.until', 'Expected back at (optional)')}
                    </label>
                    <Input
                      id="maintenance-until"
                      type="datetime-local"
                      value={toLocalInput(draft[MAINTENANCE_UNTIL] ?? global?.[MAINTENANCE_UNTIL] ?? '')}
                      onChange={(e) => setField(MAINTENANCE_UNTIL, fromLocalInput(e.target.value))}
                    />
                    {fieldErrors[MAINTENANCE_UNTIL] && (
                      <p role="alert" className="text-sm text-destructive">
                        {fieldErrors[MAINTENANCE_UNTIL]}
                      </p>
                    )}
                  </div>
                )}
                {entry.key === PASSWORD_RESET_APPROVAL_REQUIRED &&
                  valueOf(entry) === 'true' && (
                    <p
                      role="alert"
                      data-testid="feature-flags-approval-gate-warning"
                      className="rounded-md border border-warning/50 bg-warning/10 p-3 text-xs text-warning-foreground"
                    >
                      {t(
                        'settings.featureFlags.passwordResetApproval.warning',
                        'This applies to every tenant. A tenant where only one account can approve a password reset cannot approve that account’s own reset, so give each tenant at least two accounts holding the password-reset approval permission before relying on this. A system-tenant operator can approve a reset in any tenant, which is the way out if one does get stuck.'
                      )}
                      {coverage?.belowMinimum === true && (
                        <>
                          {' '}
                          {t(
                            'settings.featureFlags.passwordResetApproval.belowMinimum',
                            'The system tenant itself is currently below that: {count} account(s) here can approve.',
                            { count: coverage.approverCount }
                          )}
                        </>
                      )}
                    </p>
                  )}
              </div>
            ))
          )}
        </CardContent>
      </Card>

      <div className="flex justify-end">
        <Button
          onClick={handleSave}
          disabled={saving || !dirty || flags.length === 0}
          className="gap-2"
          data-testid="feature-flags-settings-save"
        >
          <IconDeviceFloppy className="w-4 h-4" />
          {saving
            ? t('settings.featureFlags.saving', 'Saving…')
            : t('settings.featureFlags.save', 'Save feature flags')}
        </Button>
      </div>
    </div>
  );
}
