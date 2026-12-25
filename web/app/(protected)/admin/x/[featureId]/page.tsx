'use client';

import { useState } from 'react';
import Link from 'next/link';
import { useParams, useSearchParams } from 'next/navigation';
import { api } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import type { PluginFeature } from '@/lib/plugin-features';
import { usePluginFeatures } from '@/lib/plugin-features-context';
import {
  resolvePluginScreen,
  type PluginScreenComponent,
} from '@/lib/plugin-ui-registry';
import { CrudScreen } from '@/components/plugin/crud-screen';
import { ActionScreen } from '@/components/plugin/action-screen';
import { EmbedScreen } from '@/components/plugin/embed-screen';
import { BlockRenderer } from '@/components/plugin/blocks/block-renderer';
import {
  PrintCollector,
  PrintCollectorProvider,
  PrintScreenButton,
} from '@/components/plugin/blocks/print-snapshot';
import { AdminHeader } from '@/components/admin/admin-header';
import { Button } from '@whity/ui/button';
import { Skeleton } from '@whity/ui/skeleton';
import { AccessDenied } from '@/components/ui/access-denied';
import { IconPuzzle } from '@tabler/icons-react';
import { useTranslation } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';

/**
 * Renders a registry override. Declared at module level and fed the component
 * via props so the screen reference (a stable module-level registration, not
 * a render-time creation) satisfies react-hooks/static-components.
 */
function OverrideScreen({
  screen: Screen,
  feature,
}: {
  screen: PluginScreenComponent;
  feature: PluginFeature;
}) {
  return <Screen feature={feature} />;
}

/**
 * Dynamic plugin feature host (WC-169): /admin/x/[featureId].
 *
 * Resolves the feature id from the URL against the permission-filtered
 * feature list and renders, in order of precedence:
 *   1. a registry override registered for the feature id,
 *   2. the generic schema-driven CRUD screen (crud features with a resource),
 *   3. the generic action form (action features with an action route),
 *   4. the generic embed screen (embed features with an embed route, WC-246),
 *   5. a placeholder asking the app to register a custom screen.
 */
export default function PluginFeaturePage() {
  return (
    <>
      <PluginAccessBanner />
      <PluginFeatureScreen />
    </>
  );
}

/**
 * WHIT-1127: a paid plugin in its grace period or read-only says so on every
 * one of its screens, in plain words, with who can fix it.
 */
function PluginAccessBanner() {
  const params = useParams<{ featureId: string | string[] }>();
  const featureId = Array.isArray(params.featureId) ? params.featureId[0] : params.featureId;
  const { features } = usePluginFeatures();
  const t = useTranslation('plugin');
  const dates = useDateDisplay();
  const access = features.find((candidate) => candidate.id === featureId)?.pluginAccess;
  if (!access) {
    return null;
  }

  const message =
    access.reason === 'grace'
      ? t('access.grace', 'This plugin’s access has ended. It keeps working until {date}, then becomes read-only. Someone who manages billing can buy it in Settings › Plugins.', {
          date: dates.date(access.graceUntil ?? '') ?? '',
        })
      : access.reason === 'installation_grace'
        ? t('access.licenceGrace', 'Your platform’s licence for this plugin needs renewing soon.')
        : access.reason === 'installation_unlicensed'
          ? t('access.unlicensed', 'Read-only: your platform’s licence for this plugin has ended. Ask your platform operator.')
          : t('access.readOnly', 'Read-only: you can see everything here, but not change it. Nothing was deleted. Someone who manages billing can buy it again in Settings › Plugins.');

  return (
    <div role="status" className="mb-6 rounded-card border border-warning/30 bg-warning-tint p-4 text-sm text-warning-text">
      {message}
    </div>
  );
}

/**
 * A `screen: 'blocks'` feature, with "Print or save as PDF" unless its plugin
 * opted out (#2864): the button prints what the blocks below show right now.
 */
function BlocksScreen({ feature, urlQuery }: { feature: PluginFeature; urlQuery: string }) {
  const t = useTranslation('plugin');
  // One collector per screen, kept across renders.
  const [collector] = useState(() => new PrintCollector());
  const printable = feature.print?.printable !== false;
  const renderer = <BlockRenderer blocks={feature.blocks ?? []} urlQuery={urlQuery} />;
  return (
    <div className="space-y-8">
      <AdminHeader
        title={feature.label}
        description={t('feature.providedBy', 'Provided by the {plugin} plugin.', {
          plugin: feature.plugin,
        })}
        action={printable ? <PrintScreenButton featureId={feature.id} collector={collector} /> : undefined}
      />
      {printable ? <PrintCollectorProvider collector={collector}>{renderer}</PrintCollectorProvider> : renderer}
    </div>
  );
}

/**
 * WHIT-1960: a link to a screen that isn't there. When it belongs to a paid
 * plugin that is off here because it is not paid for, the server's sentence
 * says so, with the way to turn it on for whoever may pay. Anything else,
 * known or not, reads as before.
 */
function MissingFeature({ featureId }: { featureId: string }) {
  const t = useTranslation('plugin');
  const { data: unpaid, loading } = useFetch(async () => {
    const { data: body } = await api.GET('/api/v1/frontend/features/{id}/unpaid', { params: { path: { id: featureId } } });
    return body?.data ?? null;
  }, [featureId]);

  if (loading) {
    return <Skeleton className="h-64 w-full rounded-lg" />;
  }
  if (unpaid) {
    return (
      <div className="space-y-8">
        <AdminHeader title={unpaid.plugin} description={unpaid.message} />
        {unpaid.mayTurnOn ? (
          <Button asChild>
            <Link href="/admin/plugins">{t('access.openPlugins', 'Open Settings › Plugins')}</Link>
          </Button>
        ) : null}
      </div>
    );
  }

  return (
    <div className="space-y-8">
      <AdminHeader
        title={t('feature.unavailable.title', 'Feature unavailable')}
        description={t(
          'feature.unavailable.description',
          'This plugin feature could not be resolved.'
        )}
      />
      <AccessDenied
        title={t('feature.notAvailable.title', 'Not available')}
        description={t(
          'feature.notAvailable.description',
          "The feature '{id}' does not exist or you do not have permission to use it.",
          { id: featureId }
        )}
      />
    </div>
  );
}

function PluginFeatureScreen() {
  // Client pages read dynamic segments via useParams (Next 16 app router).
  // The single [featureId] segment is always a string, but the hook's honest
  // type allows string[] for catch-alls, so narrow defensively.
  const params = useParams<{ featureId: string | string[] }>();
  const featureId = Array.isArray(params.featureId)
    ? params.featureId[0]
    : params.featureId;
  // #2861: a blocks screen's selectors keep their values in the URL, so a
  // filtered screen can be bookmarked, shared or linked to.
  const urlQuery = useSearchParams()?.toString() ?? '';

  const { features, isLoading } = usePluginFeatures();
  // The `plugin` domain, not `admin`: this screen is the host every plugin
  // feature renders inside, and its header shares `feature.providedBy` with
  // ActionScreen/EmbedScreen — one key, one English string, translated once.
  const t = useTranslation('plugin');

  if (isLoading) {
    return (
      <div className="space-y-8">
        <div className="space-y-2 border-b border-border pb-6">
          <Skeleton className="h-9 w-64" />
          <Skeleton className="h-4 w-96" />
        </div>
        <Skeleton className="h-64 w-full rounded-lg" />
      </div>
    );
  }

  const feature = features.find((candidate) => candidate.id === featureId);

  // The server already filtered the list by permission, so "not in the list"
  // covers both unknown ids and features the user may not use.
  if (feature === undefined) {
    return <MissingFeature featureId={featureId} />;
  }

  // A registered bespoke screen always wins — and is the only way to render
  // screen='custom' features.
  const override = resolvePluginScreen(feature.id);
  if (override !== undefined) {
    return <OverrideScreen screen={override} feature={feature} />;
  }

  if (feature.screen === 'crud' && feature.resource !== null) {
    return <CrudScreen feature={feature} />;
  }

  if (feature.screen === 'action' && feature.action !== null) {
    return <ActionScreen feature={feature} />;
  }

  if (feature.screen === 'embed' && feature.embed !== null) {
    return <EmbedScreen feature={feature} />;
  }

  if (feature.screen === 'blocks') {
    return <BlocksScreen feature={feature} urlQuery={urlQuery} />;
  }

  return (
    <div className="space-y-8">
      <AdminHeader
        title={feature.label}
        description={t('feature.providedBy', 'Provided by the {plugin} plugin.', {
          plugin: feature.plugin,
        })}
      />
      <div className="rounded-lg border border-dashed border-border bg-card p-10 text-center">
        <IconPuzzle size={32} className="mx-auto mb-3 text-muted-foreground" />
        <h2 className="font-heading text-sm font-medium">
          {t('feature.noScreen.title', 'No screen registered')}
        </h2>
        <p className="mt-1 text-xs text-muted-foreground">
          {t(
            'feature.noScreen.description',
            "This feature provides its own screen — register a component for '{id}' in the " +
              "plugin UI registry.",
            { id: feature.id }
          )}
        </p>
      </div>
    </div>
  );
}
