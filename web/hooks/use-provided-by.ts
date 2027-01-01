'use client';

import { useCallback } from 'react';
import { useTranslation } from '@whity/features/i18n';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useDisplayPreferences } from '@whity/ui/display-preferences';

/**
 * Which plugin a screen comes from, in words, for the people who look after
 * plugins (WHIT-2320) and turned on Show technical details (WHIT-2330). To
 * everyone else it is the workspace's own page, so it says nothing. Whity's own screens say nothing to anyone.
 */
export function useProvidedBy(): (plugin: string) => string | undefined {
  const t = useTranslation('plugin');
  const { hasPermission } = useCapabilities();
  const { showTechnicalDetails } = useDisplayPreferences();
  const shown = hasPermission('plugins:read') && showTechnicalDetails;
  return useCallback(
    (plugin: string) =>
      plugin === 'core' || !shown ? undefined : t('feature.providedBy', 'Provided by the {plugin} plugin.', { plugin }),
    [t, shown]
  );
}
