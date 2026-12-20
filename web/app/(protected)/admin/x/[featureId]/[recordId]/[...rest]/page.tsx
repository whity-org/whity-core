'use client';

/**
 * Deeper addresses under a plugin feature — `/admin/x/[featureId]/a/b/…`.
 *
 * Only a plugin web extension (`@whity/plugin-sdk/web`) owns addresses this
 * deep: its screen reads them from `useWhityHost().path`, so a Learnco exam's
 * print view can live at `/admin/x/learnco-exams/12/print` and be linked,
 * bookmarked and reloaded like any page. Every other kind of feature has a
 * page and a record page, nothing below them, so an address here is not found.
 *
 * The same rule as the pages above it: the server's permission-filtered
 * feature list decides whether the feature exists for this person at all.
 */

import { notFound, useParams } from 'next/navigation';
import type { PluginFeature } from '@/lib/plugin-features';
import { usePluginFeatures } from '@/lib/plugin-features-context';
import { resolvePluginScreen, type PluginScreenComponent } from '@/lib/plugin-ui-registry';
import { isWebExtensionScreen } from '@/lib/plugin-web-extensions';
import { AdminHeader } from '@/components/admin/admin-header';
import { AccessDenied } from '@/components/ui/access-denied';
import { Skeleton } from '@whity/ui/skeleton';
import { useTranslation } from '@whity/features/i18n';

function ExtensionScreen({ screen: Screen, feature }: { screen: PluginScreenComponent; feature: PluginFeature }) {
  return <Screen feature={feature} />;
}

export default function PluginExtensionDeepPage() {
  const params = useParams<{ featureId: string | string[] }>();
  const featureId = Array.isArray(params.featureId) ? params.featureId[0] : params.featureId;
  const { features, isLoading } = usePluginFeatures();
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
  if (feature === undefined) {
    return (
      <div className="space-y-8">
        <AdminHeader
          title={t('feature.unavailable.title', 'Feature unavailable')}
          description={t('feature.unavailable.description', 'This plugin feature could not be resolved.')}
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

  const screen = resolvePluginScreen(feature.id);
  if (screen === undefined || !isWebExtensionScreen(feature.id)) {
    notFound();
  }

  return <ExtensionScreen screen={screen} feature={feature} />;
}
