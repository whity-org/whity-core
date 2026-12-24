'use client';

import { useMemo, useState } from 'react';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { FigureCell, phoneBody, phoneHead, phoneRow, phoneTable } from '@/components/money/phone-figures';
import { useFetch } from '@/hooks/useFetch';
import { useTranslation } from '@whity/features/i18n';
import { Button } from '@whity/ui/button';
import { Badge } from '@whity/ui/badge';
import { Checkbox } from '@whity/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';

/**
 * WHAT EACH TIER INCLUDES — the screen this feature exists for.
 *
 * Three tiers were priced at 5, 15 and 100 JOD and granted identical access,
 * because nothing ever read a plan's feature bundle at the moment access was
 * decided. Now it does, live, so the numbers typed here reach every workspace
 * on that tier immediately — including ones that subscribed months ago.
 *
 * ── Why a matrix and not a form per tier ───────────────────────────────────
 *
 * Pricing is a COMPARISON. Nobody decides what Pro includes in isolation; they
 * decide it against what Plus includes and what Professional includes, and the
 * question being answered is "is there a reason to move up". A form per tier
 * makes that comparison happen in the reader's memory, one screen at a time,
 * which is how you end up selling two tiers that differ in nothing.
 *
 * ── Live means live in both directions ─────────────────────────────────────
 *
 * Raising a limit needs no ceremony. LOWERING one is refused by the server with
 * a 409 naming how many workspaces it would restrict, and this turns that into
 * a confirmation carrying the number. It is deliberately not a checkbox on the
 * form: somebody reducing a limit should be told the consequence at the moment
 * they do it, not asked to have pre-agreed to it.
 *
 * ── Unlimited is not a big number ──────────────────────────────────────────
 *
 * -1 means no cap, so it is offered as its own control rather than expecting
 * anybody to know the convention. A blank field means "this tier says nothing
 * about it", which falls through to the platform baseline — different again
 * from both, and the difference is somebody's bill.
 */

interface CatalogueEntry {
  type: 'bool' | 'int';
  default: string;
  description: string;
  /** 'day' | 'week' | 'month' when the limit is consumed and resets. */
  period: string | null;
  /** The plugin that sells this limit, or null for core. */
  owner: string | null;
}

interface Tier {
  id: number;
  plan_key: string;
  name: string;
  is_active: boolean;
  is_addon: boolean;
  /**
   * The plugin that shipped this tier, or null for one the platform or the
   * operator owns. Shown so nobody wonders where a tier they never created came
   * from — a vertical product can replace the default catalogue with its own.
   */
  provider: string | null;
}

/** key => value, exactly as the tier stores it. A missing key is inherited. */
type Bundle = Record<string, string>;

interface LoadedTiers {
  catalogue: Record<string, CatalogueEntry>;
  tiers: Tier[];
  bundles: Record<number, Bundle>;
}

export function TierFeatures() {
  const { addToast } = useToast();
  const t = useTranslation('admin');

  const [edits, setEdits] = useState<Record<number, Bundle>>({});
  const [saving, setSaving] = useState<number | null>(null);
  const [reduction, setReduction] = useState<{ tierId: number; reason: string } | null>(null);

  // ONE FETCH FOR THE WHOLE SCREEN, through the shared hook rather than a
  // hand-rolled effect. The first draft called setState inside useEffect and
  // the lint rule caught it: that pattern cascades renders, and the hook exists
  // so every screen does not re-derive the cancellation and refetch logic.
  const { data, loading, refetch } = useFetch(async () => {
    const [
      { data: catBody, response: catRes },
      { data: plansBody, response: plansRes },
    ] = await Promise.all([
      api.GET('/api/v1/plans/entitlement-catalogue'),
      api.GET('/api/v1/plans'),
    ]);

    // Not shouted about with a red banner: the commonest reason to land here
    // without permission is being an ordinary admin rather than whoever owns
    // pricing, and that is not an error state.
    if (!catRes.ok || !plansRes.ok) {
      return { catalogue: {}, tiers: [], bundles: {} } as LoadedTiers;
    }

    const catalogue = ((catBody as unknown as { data?: Record<string, CatalogueEntry> } | undefined)?.data ?? {}) as Record<string, CatalogueEntry>;
    const all = ((plansBody as unknown as { data?: Tier[] } | undefined)?.data ?? []) as Tier[];

    // ADD-ON PACKS GET A COLUMN TOO, after the tiers and marked as packs
    // (WHIT-932). A pack's numbers are ADDED to the tier's for each pack a
    // workspace holds, so "10 extra staff" is priced here as members.max = 10.
    // This screen is the only place a pack's limits can be edited.
    const tiers = [...all.filter((p) => !p.is_addon), ...all.filter((p) => p.is_addon)];

    const bundles: Record<number, Bundle> = {};
    await Promise.all(
      tiers.map(async (tier) => {
        const { data: tierBody, response: res } = await api.GET('/api/v1/plans/{id}', {
          params: { path: { id: tier.id } },
        });
        if (!res.ok) {
          bundles[tier.id] = {};
          return;
        }

        // The API returns each value already CAST — booleans as booleans,
        // limits as numbers. The editor works in the text form the API takes
        // back, so it is converted here rather than asking the server for a
        // second representation of the same rows.
        const typed = ((tierBody as unknown as { data?: { entitlements?: unknown } } | undefined)?.data?.entitlements ?? {}) as Record<
          string,
          boolean | number
        >;
        bundles[tier.id] = Object.fromEntries(
          Object.entries(typed).map(([k, v]) => [
            k,
            typeof v === 'boolean' ? (v ? 'true' : 'false') : String(v),
          ])
        );
      })
    );

    return { catalogue, tiers, bundles };
  }, []);

  const catalogue = data?.catalogue ?? {};
  const tiers = data?.tiers ?? [];
  const bundles = data?.bundles ?? {};

  /** The value showing in a cell: an unsaved edit, else what is stored. */
  const valueOf = (tierId: number, key: string): string | undefined =>
    edits[tierId]?.[key] ?? bundles[tierId]?.[key];

  const setValue = (tierId: number, key: string, value: string) => {
    setEdits((prev) => ({ ...prev, [tierId]: { ...(prev[tierId] ?? {}), [key]: value } }));
  };

  const dirty = (tierId: number): boolean => Object.keys(edits[tierId] ?? {}).length > 0;

  const save = async (tierId: number, confirmReduction = false) => {
    const changed = edits[tierId];
    if (changed === undefined) {
      return;
    }

    setSaving(tierId);
    try {
      const { data, error: failure, response: res } = await api.PUT('/api/v1/plans/{id}/entitlements', {
        params: { path: { id: tierId } },
        body: {
          // An empty string means "say nothing about this", which the API takes
          // as null and removes — so the tier inherits the baseline again.
          entitlements: Object.fromEntries(
            Object.entries(changed).map(([k, v]) => [k, v === '' ? null : v])
          ),
          confirm_reduction: confirmReduction,
        },
      });

      if (res.status === 409) {
        // The server refused because this takes something away from live
        // workspaces, and its message carries the count. Shown as-is rather
        // than reworded: the number is the whole point.
        const body = (failure ?? data) as { details?: unknown; error?: unknown } | null | undefined;
        const reason =
          typeof body?.details === 'object' && body.details !== null
            ? String(Object.values(body.details)[0] ?? '')
            : String(body?.error ?? '');
        setReduction({ tierId, reason });
        return;
      }

      if (!res.ok) {
        addToast(t('tiers.error.save', 'Could not save these changes.'), 'error');
        return;
      }

      addToast(t('tiers.saved', 'Tier updated. Everyone on it sees this now.'), 'success');
      setReduction(null);
      // The saved edits are now the stored values, so they stop being edits —
      // cleared before the refetch rather than after, so a slow reload cannot
      // leave the Save button live against changes that already landed.
      setEdits((prev) => {
        const next = { ...prev };
        delete next[tierId];
        return next;
      });
      refetch();
    } finally {
      setSaving(null);
    }
  };

  // Core limits first, then each plugin's, so a vertical product's own limits
  // sit together under the plugin that sells them instead of being scattered
  // through the platform's.
  const grouped = useMemo(() => {
    const groups = new Map<string, string[]>();
    for (const [key, entry] of Object.entries(data?.catalogue ?? {})) {
      const owner = entry.owner ?? '';
      groups.set(owner, [...(groups.get(owner) ?? []), key]);
    }
    return [...groups.entries()].sort(([a], [b]) => a.localeCompare(b));
    // Keyed on the fetch result itself, not on the derived `catalogue`: the
    // derivation is a fresh object literal every render, so depending on it
    // would rebuild these groups on every keystroke in the matrix.
  }, [data]);

  if (loading) {
    return null;
  }

  if (tiers.length === 0) {
    return (
      <section className="space-y-2" data-testid="tier-features-empty">
        <h2 className="text-base font-medium">{t('tiers.title', 'What each tier includes')}</h2>
        <p className="text-sm text-muted-foreground">
          {t('tiers.empty', 'Create a plan first, then decide what it includes.')}
        </p>
      </section>
    );
  }

  return (
    <section className="space-y-4" data-testid="tier-features">
      <div>
        <h2 className="text-base font-medium">{t('tiers.title', 'What each tier includes')}</h2>
        <p className="text-sm text-muted-foreground">
          {t(
            'tiers.description',
            'Changes apply immediately to every workspace already on the tier. Leave a box empty to use the platform default.'
          )}
        </p>
      </div>

      {/* The table scrolls inside its own container: a tier per column means the
          width grows with the price list, and the page itself must never scroll
          sideways. */}
      <div className="overflow-x-auto rounded-lg border">
        <table className={`${phoneTable} w-full text-sm sm:min-w-[40rem]`}>
          <thead className={phoneHead}>
            <tr className="border-b bg-muted/40">
              <th className="p-3 text-start font-medium">{t('tiers.feature', 'Feature')}</th>
              {tiers.map((tier) => (
                <th key={tier.id} className="p-3 text-start font-medium">
                  <span className="flex flex-wrap items-center gap-2">
                    {tier.name}
                    {!tier.is_active && (
                      <Badge variant="secondary">{t('tiers.inactive', 'Not on sale')}</Badge>
                    )}
                    {tier.is_addon && (
                      <Badge variant="info">{t('tiers.addon', 'Add-on pack')}</Badge>
                    )}
                    {tier.provider !== null && tier.provider !== undefined && (
                      <Badge variant="outline" title={tier.provider}>
                        {tier.provider}
                      </Badge>
                    )}
                  </span>
                </th>
              ))}
            </tr>
          </thead>
          <tbody className={phoneBody}>
            {grouped.map(([owner, keys]) => (
              <>
                {owner !== '' && (
                  <tr key={`group-${owner}`} className="border-b bg-muted/20 max-sm:block">
                    <td className="p-2 ps-3 max-sm:block text-xs font-medium uppercase tracking-wide" colSpan={tiers.length + 1}>
                      {t('tiers.providedBy', 'Provided by')} {owner}
                    </td>
                  </tr>
                )}
                {keys.map((key) => {
                  const entry = catalogue[key];
                  return (
                    <tr key={key} className={`${phoneRow} border-b last:border-0 align-top`}>
                      <td className="p-3 max-sm:p-0">
                        <p className="font-medium">{featureLabel(key, t)}</p>
                        <p className="text-xs text-muted-foreground">{entry.description}</p>
                      </td>
                      {tiers.map((tier) => (
                        <FigureCell key={tier.id} label={tier.name} className="p-3 text-start max-sm:items-center max-sm:px-0 max-sm:py-1">
                          <Cell
                            entry={entry}
                            value={valueOf(tier.id, key)}
                            onChange={(v) => setValue(tier.id, key, v)}
                            testId={`tier-${tier.plan_key}-${key}`}
                            unlimitedLabel={t('tiers.unlimited', 'Unlimited')}
                            inheritLabel={t('tiers.inherit', 'Default')}
                            periodLabel={periodLabel(entry.period, t)}
                          />
                        </FigureCell>
                      ))}
                    </tr>
                  );
                })}
              </>
            ))}
          </tbody>
          <tfoot>
            <tr className="bg-muted/40">
              <td className="p-3" />
              {tiers.map((tier) => (
                <td key={tier.id} className="p-3">
                  <Button
                    onClick={() => void save(tier.id)}
                    disabled={!dirty(tier.id) || saving !== null}
                    data-testid={`save-${tier.plan_key}`}
                  >
                    {saving === tier.id
                      ? t('tiers.saving', 'Saving…')
                      : t('tiers.save', 'Save')}
                  </Button>
                </td>
              ))}
            </tr>
          </tfoot>
        </table>
      </div>

      <Dialog open={reduction !== null} onOpenChange={(open) => !open && setReduction(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t('tiers.reduce.title', 'This takes something away')}</DialogTitle>
            <DialogDescription>{reduction?.reason}</DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button variant="outline" onClick={() => setReduction(null)}>
              {t('tiers.reduce.cancel', 'Cancel')}
            </Button>
            <Button
              variant="destructive"
              onClick={() => reduction !== null && void save(reduction.tierId, true)}
              data-testid="confirm-reduction"
            >
              {t('tiers.reduce.confirm', 'Apply anyway')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </section>
  );
}

/**
 * One tier's answer for one limit.
 *
 * THREE STATES, NOT TWO, for a numeric limit: a number, unlimited, and "this
 * tier does not say". The third is not the same as unlimited — it inherits
 * whatever the platform baseline is, which an operator may change later — and
 * collapsing them would quietly turn every unset row into a promise.
 */
function Cell({
  entry,
  value,
  onChange,
  testId,
  unlimitedLabel,
  inheritLabel,
  periodLabel,
}: {
  entry: CatalogueEntry;
  value: string | undefined;
  onChange: (value: string) => void;
  testId: string;
  unlimitedLabel: string;
  inheritLabel: string;
  periodLabel: string | null;
}) {
  if (entry.type === 'bool') {
    return (
      <Checkbox
        checked={value === 'true'}
        onCheckedChange={(checked) => onChange(checked === true ? 'true' : 'false')}
        data-testid={testId}
        aria-label={testId}
      />
    );
  }

  const unlimited = value === '-1';

  return (
    <div className="flex flex-col gap-1">
      <div className="flex items-center gap-2">
        <Input
          type="number"
          min={0}
          className="w-24"
          value={unlimited || value === undefined ? '' : value}
          placeholder={unlimited ? unlimitedLabel : inheritLabel}
          onChange={(e) => onChange(e.target.value)}
          disabled={unlimited}
          data-testid={testId}
          aria-label={testId}
        />
        {periodLabel !== null && (
          <span className="text-xs text-muted-foreground">{periodLabel}</span>
        )}
      </div>
      <label className="flex items-center gap-1.5 text-xs text-muted-foreground">
        <Checkbox
          checked={unlimited}
          onCheckedChange={(checked) => onChange(checked === true ? '-1' : '')}
          data-testid={`${testId}-unlimited`}
          aria-label={`${testId}-unlimited`}
        />
        {unlimitedLabel}
      </label>
    </div>
  );
}

/**
 * The plain name of a plan feature, in the reader's language.
 *
 * Core's keys (EntitlementRegistry) each have a written, translated name:
 * deriving one from the key gave "Mcp Access" and "Sso Tenant Idp" (WHIT-1537).
 * Keys a plugin invents at runtime can't be listed here, so they still fall
 * back to a name derived from the key; the description beside it is the
 * plugin's authored text.
 */
export function featureLabel(key: string, t: (k: string, d: string) => string): string {
  switch (key) {
    case 'storage.custom_backend':
      return t('tiers.key.storageCustomBackend', 'Own file storage');
    case 'storage.quota_bytes':
      return t('tiers.key.storageQuota', 'File storage space');
    case 'sso.tenant_idp':
      return t('tiers.key.ssoTenantIdp', 'Own sign-in provider');
    case 'members.max':
      return t('tiers.key.membersMax', 'Staff members');
    case 'ratelimit.rpm':
      return t('tiers.key.ratelimitRpm', 'Requests a minute');
    case 'devices.max':
      return t('tiers.key.devicesMax', 'Devices');
    case 'documents.render.per_day':
      return t('tiers.key.renderPerDay', 'Documents made a day');
    case 'documents.render.per_month':
      return t('tiers.key.renderPerMonth', 'Documents made a month');
    case 'documents.form_printouts':
      return t('tiers.key.formPrintouts', 'Custom form printouts');
    case 'splash.hide_news':
      return t('tiers.key.splashHideNews', 'Choosing which of the operator’s splash screens to show');
    case 'mcp.access':
      return t('tiers.key.mcpAccess', 'AI agents and assistants');
    case 'customers.per_month':
      return t('tiers.key.customersPerMonth', 'Customers a month');
    case 'brand.custom_domain':
      return t('tiers.key.brandCustomDomain', 'Own web address');
    case 'brand.remove_badge':
      return t('tiers.key.brandRemoveBadge', 'No “Built on Whity” badge');
    case 'brand.replace_product':
      return t('tiers.key.brandReplaceProduct', 'Own logo and name in place of the product’s');
    case 'brand.own_email_sender':
      return t('tiers.key.brandOwnEmailSender', 'Email from own address');
    case 'brand.own_app':
      return t('tiers.key.brandOwnApp', 'Own app in the app stores');
    case 'agents.runs.per_month':
      return t('tiers.key.agentRunsPerMonth', 'Agent runs a month');
    case 'messages.outbound.per_month':
      return t('tiers.key.messagesPerMonth', 'Messages to customers a month');
    case 'inventory.items.max':
      return t('tiers.key.inventoryItemsMax', 'Inventory items');
    case 'invoices.per_month':
      return t('tiers.key.invoicesPerMonth', 'Invoices a month');
    case 'api.calls.per_month':
      return t('tiers.key.apiCallsPerMonth', 'API calls a month');
    case 'feed.rows.per_day':
      return t('tiers.key.feedRowsPerDay', 'Data feed rows a day');
    default:
      return labelFor(key);
  }
}

/** A readable name derived from a dotted key, for keys a plugin adds. */
function labelFor(key: string): string {
  const last = key.split('.').slice(-2).join(' ');

  return last.replace(/[._]/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
}

function periodLabel(period: string | null, t: (k: string, d: string) => string): string | null {
  if (period === null) {
    return null;
  }

  return period === 'day'
    ? t('tiers.perDay', 'per day')
    : period === 'week'
      ? t('tiers.perWeek', 'per week')
      : t('tiers.perMonth', 'per month');
}
