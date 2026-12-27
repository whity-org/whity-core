'use client';

/**
 * The tenant RECORD page (#882/#884) — what `/admin/tenants/[id]` renders.
 *
 * WHY THIS SCREEN MOVED OFF A MODAL, when its form is only two fields. The form
 * was never the reason. A tenant is the one record on this platform that other
 * subsystems describe from the outside — a subscription, a plan, an entitlement
 * override — and every one of those endpoints already existed with NO UI in
 * front of it. `EditTenantModal` could not have shown them: a dialog over a list
 * is sized for the fields it edits, and each of those reads sits behind a
 * DIFFERENT permission (`subscriptions:manage`, `entitlements:manage`) that the
 * operator opening the dialog may or may not hold. The record-page shell's side
 * column is built for exactly that shape — a panel per gate, absent rather than
 * refused when the gate says no.
 *
 * READ-ONLY IS A STATE HERE, and it is the state most callers will actually be
 * in. `TenantsApiHandler::canManageTenant()` lets a system-tenant operator write
 * any tenant and everyone else only their own, so a tenant admin browsing the
 * list is looking at rows they cannot change. The modal offered them a full
 * editable form and a Save button that 403'd; this page states the record and
 * says which rule holds.
 *
 * WHERE THE RECORD COMES FROM, and why it is not `GET /api/v1/tenants/{id}`:
 * there is no such route (index.php registers GET on the collection, then POST /
 * PATCH / DELETE on the item). So the record is read from the collection, walked
 * to the end — the same call the plugin record page makes for the same reason
 * (#960): row 26 of a paginated resource is not a deleted row, so a walk that
 * could not finish reports a LOAD FAILURE and only an exhausted walk may say
 * "not found".
 */

import { useCallback, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { api, apiFetch } from '@/lib/api/client';
import type { components } from '@whity/api-client';
import { fetchAllPages } from '@/lib/api/fetch-all-pages';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import {
  RecordCollectionPanel,
  RecordList,
  RecordListItem,
  RecordPageError,
  RecordPageShell,
  RecordPageSkeleton,
  resolveAccess,
  useRecordResource,
  type RecordFactsFn,
  type RecordResource,
} from '@whity/features/record';
import { useDateDisplay } from '@whity/features/datetime';
import { useToast } from '@/lib/toast-context';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { TechnicalDetails } from '@whity/ui/display-preferences';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Input } from '@/components/ui/input';
import { LocalizedNameField } from '@/components/localized-name-field';
import { IconBuildingCommunity } from '@tabler/icons-react';
import { AddonPacksPanel } from './addon-packs-panel';
import { HANDLE_PATTERN, normalizeHandle, useHandleProblem } from '@/lib/workspaces/handle';
import { type BilingualLanguage, cleanLocalizedText, localizedText, type LocalizedText, sameLocalizedText } from '@whity/ui/localized-text';

export type Tenant = components['schemas']['Tenant'];
type Subscription = components['schemas']['Subscription'];
type Entitlements = components['schemas']['TenantEntitlementsResponse']['data'];

/** The editable half of the record, stamped with the workspace it belongs to. */
interface TenantForm {
  id: number;
  /** The name in Arabic and English (#821). */
  names: LocalizedText;
  /** Which of them is the original, legal name. */
  nameLanguage: BilingualLanguage;
  slug: string;
}

/** The record's original language, as one the form offers. */
function formLanguage(code: string | undefined): BilingualLanguage {
  return code === 'ar' ? 'ar' : 'en';
}

/** One entitlement the operator changed for this workspace specifically. */
interface EntitlementOverride {
  key: string;
  value: boolean | number | undefined;
  description: string | null;
}

/** The reserved tenant whose holders administer the platform. */
const SYSTEM_TENANT_ID = 0;

/** The em dash a stated value shows when the record carries none. */
const EMPTY_VALUE = '—';

/**
 * What the SERVER says this workspace IS.
 *
 * No `manageable`, no `canEdit`, and — the near miss worth naming — no
 * "is this the caller's own workspace" either. That last one is not a permission
 * flag, so `RecordFields` would have admitted it, but it is still a statement
 * about the CALLER wearing a fact's clothes, and #895 is the story of exactly
 * that inference reading correctly until the one caller who can act on it looks
 * at it. Whose workspace this is decides what the page LETS you do, so it lives
 * in `resolveAccess` below and nowhere else.
 */
interface TenantRecordFields {
  /** The name in the reader's language, or the original when it has none (#821). */
  name: string;
  slug: string | null;
  userCount: number;
  createdAt: string | null;
}

/** A pure projection of the record and the dictionary, at module scope (#895). */
const tenantFacts: RecordFactsFn<TenantRecordFields> = (tenant, t, dates) => ({
  title: tenant.name,
  subtitle: t('tenants.record.subtitle', 'Workspace record'),
  stats: [
    {
      key: 'users',
      label: t('tenants.record.stat.users', 'People'),
      value: tenant.userCount,
    },
    {
      key: 'slug',
      label: t('tenants.record.handle.label', 'Handle'),
      value: tenant.slug,
    },
    // #1068: the stat GOES when this tenant hides dates, rather than
    // surviving as "Created —".
    ...(dates.hidden
      ? []
      : [
          {
            key: 'created',
            label: t('tenants.record.stat.created', 'Created'),
            value: dates.date(tenant.createdAt),
          },
        ]),
  ],
});

/**
 * What each enforcement mode does when a workspace lapses.
 *
 * @i18n-keys admin
 *   tenants.record.billing.enforcement.off = Nothing is blocked
 *   tenants.record.billing.enforcement.warn = Shows a warning, blocks nothing
 *   tenants.record.billing.enforcement.block_writes = People can read but not change anything
 *   tenants.record.billing.enforcement.block_all = Blocks everything
 */
function enforcementWords(mode: string, t: (key: string, fallback: string) => string): string {
  switch (mode) {
    case 'off':
      return t('tenants.record.billing.enforcement.off', 'Nothing is blocked');
    case 'warn':
      return t('tenants.record.billing.enforcement.warn', 'Shows a warning, blocks nothing');
    case 'block_writes':
      return t('tenants.record.billing.enforcement.block_writes', 'People can read but not change anything');
    case 'block_all':
      return t('tenants.record.billing.enforcement.block_all', 'Blocks everything');
    default:
      return mode;
  }
}

export interface TenantRecordScreenProps {
  tenantId: number;
  /** Whether the caller holds `tenants:write`. */
  canWrite: boolean;
  /** The tenant the caller is ACTING IN — decides the cross-tenant write rule. */
  callerTenantId: number | null;
  onNotify: (message: string, tone: 'success' | 'error' | 'info' | 'warning') => void;
  onBack: () => void;
  /** Where Back goes, in words. Defaults to the workspaces list. */
  backLabel?: string;
}

export function TenantRecordScreen({
  tenantId,
  canWrite,
  callerTenantId,
  onNotify,
  onBack,
  backLabel,
}: TenantRecordScreenProps) {
  const t = useTranslation('admin');
  const currentLanguage = useLanguageCode();
  const handleProblem = useHandleProblem();

  const loaded = useRecordResource<Tenant | 'not-found'>(
    async () => {
      // The whole list, walked to the end. `complete: false` is a LOAD failure,
      // never "not found" — see the file docblock.
      // apiFetch: the spec declares no pagination parameters for the tenants list.
      const result = await fetchAllPages<Tenant>(apiFetch, '/api/v1/tenants');
      if (!result.complete) {
        throw new Error(
          t('tenants.record.error.partial', 'The workspace list could not be read in full.')
        );
      }
      return result.items.find((tenant) => tenant.id === tenantId) ?? 'not-found';
    },
    [tenantId],
    t('tenants.record.error.load', 'Failed to load this workspace')
  );

  // Both of these describe the tenant from OUTSIDE the tenants table and sit
  // behind their own permissions, so a 403 is a clean absence: an operator who
  // administers workspaces but not billing should see no billing section at
  // all, rather than a panel explaining a capability nobody gave them.
  const [billingReads, setBillingReads] = useState(0);
  const subscription = useRecordResource<Subscription>(
    async () => {
      const { data, response } = await api.GET('/api/v1/tenants/{id}/subscription', {
        params: { path: { id: tenantId } },
      });
      if (response.status === 403) return 'forbidden';
      if (data === undefined) {
        throw new Error(t('tenants.record.billing.error', "Failed to load this workspace's plan"));
      }
      return data.data;
    },
    [tenantId, billingReads],
    t('tenants.record.billing.error', "Failed to load this workspace's plan")
  );

  const entitlements = useRecordResource<Entitlements>(
    async () => {
      const { data, response } = await api.GET('/api/v1/tenants/{id}/entitlements', {
        params: { path: { id: tenantId } },
      });
      if (response.status === 403) return 'forbidden';
      if (data === undefined) {
        throw new Error(
          t('tenants.record.entitlements.error', "Failed to load this workspace's entitlements")
        );
      }
      return data.data;
    },
    [tenantId],
    t('tenants.record.entitlements.error', "Failed to load this workspace's entitlements")
  );

  /** The record as last SAVED, so a successful write costs no refetch. */
  const [saved, setSaved] = useState<Tenant | null>(null);
  /** What the operator has TYPED, or null while the form is untouched. */
  const [draft, setDraft] = useState<TenantForm | null>(null);
  const [slugError, setSlugError] = useState<string | null>(null);
  const [nameError, setNameError] = useState<string | null>(null);
  const [isSaving, setIsSaving] = useState(false);

  const record = loaded.status === 'ready' && loaded.value !== 'not-found' ? loaded.value : null;
  // Both pieces of state carry the id they belong to and are IGNORED when it
  // does not match: a record page is addressable, so `tenantId` can change under
  // a mounted component, and state left over from the previous workspace is
  // stale the instant that happens. Checking the id rather than clearing it in
  // an effect means there is no frame in which one workspace's typing is showing
  // under another's name.
  const current = saved !== null && record !== null && saved.id === record.id ? saved : record;

  // The form as the RECORD stands — what an untouched page shows, and what
  // "discard" returns to. Derived rather than copied into state on load: a
  // seeding effect is a render behind the record it seeds from, and this page
  // has no moment where the two can disagree.
  const pristine: TenantForm | null =
    current === null
      ? null
      : {
          id: current.id,
          // A record from before #821 carries only `name`: it is the original.
          names:
            current.names && Object.keys(current.names).length > 0
              ? { ...current.names }
              : { [formLanguage(current.nameLanguage)]: current.name },
          nameLanguage: formLanguage(current.nameLanguage),
          slug: current.slug ?? '',
        };
  const form = draft !== null && pristine !== null && draft.id === pristine.id ? draft : pristine;

  const discard = useCallback(() => {
    setSlugError(null);
    setNameError(null);
    setDraft(null);
  }, []);

  // The two gates, in the order they should be EXPLAINED. A caller who lacks the
  // capability entirely is told that first: it is the more fundamental of the
  // two, and telling them about the cross-tenant rule instead would suggest that
  // switching workspaces would help.
  const access = resolveAccess([
    {
      allowed: canWrite,
      reason: t(
        'tenants.record.readOnly.noPermission',
        "You don't have permission to edit workspaces, so this record is read-only."
      ),
    },
    {
      allowed: callerTenantId === SYSTEM_TENANT_ID || callerTenantId === tenantId,
      reason: t(
        'tenants.record.readOnly.otherTenant',
        'Only an operator in the system workspace can change another workspace, so this record is read-only.'
      ),
    },
  ]);

  const isDirty =
    form !== null &&
    pristine !== null &&
    (!sameLocalizedText(form.names, pristine.names) ||
      form.nameLanguage !== pristine.nameLanguage ||
      form.slug !== pristine.slug);

  const back = { label: backLabel ?? t('tenants.record.back', 'Back to workspaces'), onBack };

  const handleSubmit = async (event: FormEvent) => {
    event.preventDefault();
    if (!current || !form || !access.editable) return;

    const names = cleanLocalizedText(form.names);
    const nameLanguage = form.nameLanguage;
    const name = names[nameLanguage] ?? '';
    const slug = normalizeHandle(form.slug);
    if (name === '') {
      // The original is what every other language falls back to.
      setNameError(
        t('tenants.record.name.originalRequired', 'Fill in the name in the original language.')
      );
      return;
    }
    setNameError(null);
    // A workspace created without a slug can still be renamed: an empty slug that
    // was already empty is left alone rather than rejected.
    const leaveSlug = slug === '' && (pristine?.slug ?? '') === '';
    const handleChanged = slug !== (pristine?.slug ?? '');
    if (!leaveSlug && handleChanged && !HANDLE_PATTERN.test(slug)) {
      setSlugError(
        t(
          'tenants.record.handle.invalid',
          'Use 3 to 30 Latin letters (a to z), numbers and single dashes, starting with a letter.'
        )
      );
      return;
    }
    setSlugError(null);

    try {
      setIsSaving(true);
      const { response, error: errorBody } = await api.PATCH('/api/v1/tenants/{id}', {
        params: { path: { id: current.id } },
        body: leaveSlug || !handleChanged ? { names, nameLanguage } : { names, nameLanguage, slug },
      });
      const code =
        errorBody !== null && typeof errorBody === 'object' && 'details' in errorBody
          ? String(((errorBody as { details?: { code?: unknown } }).details?.code ?? ''))
          : '';
      const problem = handleProblem(code);
      if (problem !== null) {
        setSlugError(problem);
        return;
      }
      if (response.status === 409) {
        onNotify(
          t('tenants.record.error.conflict', 'Another workspace already uses that name or slug.'),
          'error'
        );
        return;
      }
      if (!response.ok) {
        const body: unknown = errorBody ?? {};
        const message =
          body !== null && typeof body === 'object' && 'error' in body
            ? String((body as { error: unknown }).error)
            : t('tenants.record.error.save', 'Failed to save this workspace');
        throw new Error(message);
      }

      onNotify(t('tenants.record.save.success', 'Workspace updated'), 'success');
      // Re-seat on the saved values so the stat strip states what was actually
      // persisted, without a refetch nobody asked for. Dropping the draft is
      // what makes the form read from the new record rather than from typing
      // that now matches it.
      setSaved({ ...current, name, names, nameLanguage, slug });
      setDraft(null);
    } catch (error) {
      onNotify(
        error instanceof Error && error.message
          ? error.message
          : t('tenants.record.error.save', 'Failed to save this workspace'),
        'error'
      );
    } finally {
      setIsSaving(false);
    }
  };

  if (loaded.status === 'error') {
    return (
      <RecordPageError
        testId="tenant-record-error"
        title={t('tenants.record.error.title', 'This workspace could not be loaded')}
        description={
          loaded.detail ?? t('tenants.record.error.load', 'Failed to load this workspace')
        }
        back={back}
      />
    );
  }

  // An unknown id KEEPS ITS URL and names the cause, rather than bouncing to the
  // list: "deleted", "never existed" and "not yours to see" are three different
  // answers, and a redirect renders all three as the same silent event (#951).
  if (loaded.status === 'ready' && loaded.value === 'not-found') {
    return (
      <RecordPageError
        testId="tenant-record-missing"
        title={t('tenants.record.error.title', 'This workspace could not be loaded')}
        description={t(
          'tenants.record.error.notFound',
          'No workspace with this id is visible to you. It may have been deleted, or belong to an operator you are not.'
        )}
        back={back}
      />
    );
  }

  if (loaded.status !== 'ready' || current === null || form === null) {
    return (
      <RecordPageSkeleton
        testId="tenant-record-loading"
        back={back}
        label={t('tenants.record.loading', 'Loading workspace…')}
        stats={3}
      />
    );
  }

  const fields: TenantRecordFields = {
    name: localizedText(current.names, currentLanguage, current.nameLanguage, current.name),
    slug: current.slug,
    userCount: current.userCount,
    createdAt: current.createdAt,
  };

  const detailsCard = (children: ReactNode) => (
    <Card>
      <CardHeader>
        <CardTitle>{t('tenants.record.details.title', 'Details')}</CardTitle>
        <CardDescription>
          {t(
            'tenants.record.details.subtitle',
            'What this workspace is called, and where it lives.'
          )}
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-4">{children}</CardContent>
    </Card>
  );

  const editor = (
    <form id="tenant-record-form" onSubmit={handleSubmit}>
      {detailsCard(
        <>
          <LocalizedNameField
            id="tenant-record-name"
            label={t('tenants.record.name.label', 'Name')}
            names={form.names}
            originalLanguage={form.nameLanguage}
            onNamesChange={(names) => setDraft({ ...form, names })}
            onOriginalLanguageChange={(nameLanguage) => setDraft({ ...form, nameLanguage })}
            error={nameError}
          />

          <div className="space-y-1.5">
            <label
              htmlFor="tenant-record-slug"
              className="block text-sm font-medium text-foreground"
            >
              {t('tenants.record.handle.label', 'Handle')}
            </label>
            <Input
              id="tenant-record-slug"
              data-testid="tenant-record-slug"
              value={form.slug}
              autoComplete="off"
              onChange={(event) => setDraft({ ...form, slug: event.target.value })}
            />
            <p className="text-sm text-muted-foreground">
              {t(
                'tenants.record.handle.hint',
                'How customers find this workspace, like @example-bakery, in its booking, sign-up and chat links. Only an owner can change it, once every 30 days; the old handle keeps working for 90 days.'
              )}
            </p>
            {slugError !== null && (
              <p className="text-xs text-destructive" data-testid="tenant-record-slug-error">
                {slugError}
              </p>
            )}
          </div>
        </>
      )}
    </form>
  );

  const readOnly = detailsCard(
    <dl className="space-y-4">
      <div className="space-y-1.5">
        <dt className="text-sm font-medium text-foreground">
          {t('tenants.record.name.label', 'Name')}
        </dt>
        {(['ar', 'en'] as const).map((code) => {
          const text = current.names?.[code];
          const original = formLanguage(current.nameLanguage) === code;
          return (
            <dd
              key={code}
              className="flex flex-wrap items-baseline gap-2 text-sm text-foreground"
              data-testid={`tenant-record-name-${code}`}
            >
              <span className="text-muted-foreground">
                {code === 'ar'
                  ? t('tenants.record.name.arabic', 'Arabic')
                  : t('tenants.record.name.english', 'English')}
                {original ? ` · ${t('tenants.record.name.original', 'original')}` : ''}
              </span>
              <span dir={code === 'ar' ? 'rtl' : 'ltr'} lang={code}>
                {text && text !== '' ? text : EMPTY_VALUE}
              </span>
            </dd>
          );
        })}
      </div>
      <div className="space-y-1.5">
        <dt className="text-sm font-medium text-foreground">
          {t('tenants.record.handle.label', 'Handle')}
        </dt>
        <dd className="text-sm text-foreground" dir="ltr">{current.slug ? `@${current.slug}` : EMPTY_VALUE}</dd>
      </div>
    </dl>
  );

  return (
    <RecordPageShell
      testId="tenant-record"
      fields={fields}
      facts={tenantFacts}
      t={t}
      access={access}
      back={back}
      icon={<IconBuildingCommunity />}
      actions={
        <div className="flex items-center gap-2">
          <Button
            type="button"
            variant="outline"
            disabled={!isDirty || isSaving}
            onClick={discard}
          >
            {t('tenants.record.cancel', 'Discard changes')}
          </Button>
          <Button
            type="submit"
            form="tenant-record-form"
            data-testid="tenant-record-save"
            disabled={isSaving || !isDirty}
          >
            {isSaving
              ? t('tenants.record.saving', 'Saving…')
              : t('tenants.record.save', 'Save changes')}
          </Button>
        </div>
      }
      main={{ editor, readOnly }}
      side={
        <>
          <BillingPanel subscription={subscription} onEnded={() => setBillingReads((n) => n + 1)} />
          <AddonPacksPanel tenantId={tenantId} />
          <EntitlementOverridesPanel entitlements={entitlements} />
        </>
      }
    />
  );
}

/**
 * What this workspace is PAYING for — the first UI anywhere in the product for
 * `GET /api/v1/tenants/{id}/subscription`, which has been serving nothing.
 *
 * A single record rather than a collection, so it is wrapped in a one-item array
 * for the panel's list primitives: one line per fact, rather than a table
 * pretending a subscription has rows.
 */
function BillingPanel({ subscription, onEnded }: { subscription: RecordResource<Subscription>; onEnded: () => void }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();

  const resource: RecordResource<readonly Subscription[]> =
    subscription.status === 'ready'
      ? { status: 'ready', value: [subscription.value] }
      : subscription;

  return (
    <RecordCollectionPanel
      testId="tenant-record-billing"
      title={t('tenants.record.billing.title', 'Plan and billing')}
      subtitle={t(
        'tenants.record.billing.subtitle',
        'What this workspace is subscribed to, and what happens when it lapses.'
      )}
      resource={resource}
      emptyLabel={t('tenants.record.billing.empty', 'This workspace has no subscription.')}
    >
      {(items) => {
        const value = items[0];
        return (
          <RecordList>
            <RecordListItem
              primary={value.plan?.name ?? t('tenants.record.billing.noPlan', 'No plan applied')}
              secondary={
                value.status ?? t('tenants.record.billing.noStatus', 'No billing status recorded')
              }
            />
            <RecordListItem
              primary={t('tenants.record.billing.enforcement', 'Enforcement')}
              // In words; the machine value (`block_writes`) is kept for technical details.
              secondary={
                <>
                  {enforcementWords(value.effective_enforcement_mode, t)}
                  <TechnicalDetails>
                    <code className="ms-2 text-xs" dir="ltr">
                      {value.effective_enforcement_mode}
                    </code>
                  </TechnicalDetails>
                </>
              }
            />
            {/*
              #1068: the whole ROW goes, not just its value. "Current period
              ends —" is a billing statement with the only fact it carries
              removed; a reader is better served by the row not being there.
            */}
            {(() => {
              const periodEnd = dates.dateTime(value.current_period_end);
              if (periodEnd === null) return null;

              return (
                <RecordListItem
                  primary={t('tenants.record.billing.periodEnd', 'Current period ends')}
                  secondary={periodEnd}
                />
              );
            })()}
            {value.out_of_reach && <EndedElsewhere tenantId={value.tenant_id} onEnded={onEnded} />}
          </RecordList>
        );
      }}
    </RecordCollectionPanel>
  );
}

/**
 * The way out when the payment plugin is gone (WHIT-2130): Whity can't stop the
 * subscription, so the operator does it at the provider and says so here.
 */
function EndedElsewhere({ tenantId, onEnded }: { tenantId: number; onEnded: () => void }) {
  const t = useTranslation('admin');
  const { addToast } = useToast();
  const [asking, setAsking] = useState(false);

  const save = async () => {
    try {
      const { response } = await api.POST('/api/v1/tenants/{id}/subscription/ended', { params: { path: { id: tenantId } } });
      if (response.ok) {
        addToast(t('tenants.record.billing.ended.done', 'Noted. The workspace can be deleted now.'), 'success');
      } else {
        addToast(t('tenants.record.billing.ended.error', 'That could not be noted. Look again at its plan and billing.'), 'error');
      }
    } catch {
      addToast(t('tenants.record.billing.ended.error', 'That could not be noted. Look again at its plan and billing.'), 'error');
    }
    onEnded();
  };

  return (
    <li className="space-y-2 py-3 text-sm">
      <p>{t('tenants.record.billing.ended.text', 'No payment plugin is on, so Whity can’t stop this subscription. The workspace isn’t deleted until it is over. If the plugin is gone for good, end the subscription at the payment provider first, then say so here.')}</p>
      <Button variant="outline" onClick={() => setAsking(true)}>
        {t('tenants.record.billing.ended.button', 'I ended it at the provider')}
      </Button>
      <ConfirmAction
        open={asking}
        onOpenChange={setAsking}
        title={t('tenants.record.billing.ended.title', 'Is the subscription ended at the payment provider?')}
        description={t('tenants.record.billing.ended.consequence', 'Whity can’t check this. If it still runs there, the customer goes on paying. The workspace counts as cancelled from now on and may lose what its plan gives. It is noted in the activity log with your name.')}
        confirmLabel={t('tenants.record.billing.ended.confirm', 'Yes, it is ended')}
        cancelLabel={t('tenants.delete.cancel', 'Cancel')}
        onConfirm={save}
      />
    </li>
  );
}

/**
 * The entitlements this workspace has been given SEPARATELY from its plan.
 *
 * Only the overrides, deliberately. The effective set is the plan's answer plus
 * these, and listing all of it would bury the three keys somebody deliberately
 * changed for this one workspace under thirty they never touched — which is the
 * only question this panel exists to answer.
 */
function EntitlementOverridesPanel({
  entitlements,
}: {
  entitlements: RecordResource<Entitlements>;
}) {
  const t = useTranslation('admin');

  const resource: RecordResource<readonly EntitlementOverride[]> =
    entitlements.status === 'ready'
      ? {
          status: 'ready',
          value: entitlements.value.overridden.map((key) => ({
            key,
            value: entitlements.value.effective[key],
            description: entitlements.value.registry[key]?.description ?? null,
          })),
        }
      : entitlements;

  return (
    <RecordCollectionPanel
      testId="tenant-record-entitlements"
      title={t('tenants.record.entitlements.title', 'Entitlement overrides')}
      subtitle={t(
        'tenants.record.entitlements.subtitle',
        'Limits set for this workspace specifically, on top of whatever its plan grants.'
      )}
      resource={resource}
      emptyLabel={t(
        'tenants.record.entitlements.empty',
        'None — this workspace uses the entitlements its plan grants, unchanged.'
      )}
    >
      {(items) => (
        <RecordList>
          {items.map((entry) => (
            <RecordListItem
              key={entry.key}
              // The entitlement key is a stable machine identifier, rendered
              // verbatim; its description is the catalogue's own English.
              primary={entry.key}
              secondary={entry.description ?? undefined}
              action={
                <span className="text-sm font-medium text-foreground">
                  {typeof entry.value === 'boolean'
                    ? entry.value
                      ? t('tenants.record.entitlements.on', 'On')
                      : t('tenants.record.entitlements.off', 'Off')
                    : String(entry.value ?? EMPTY_VALUE)}
                </span>
              }
            />
          ))}
        </RecordList>
      )}
    </RecordCollectionPanel>
  );
}
