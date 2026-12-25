'use client';

import { useCallback } from 'react';
import { useTranslation } from '@whity/features/i18n';

/** Which plugin a screen comes from, in words. Whity's own screens say nothing: "core" means nothing to a reader. */
export function useProvidedBy(): (plugin: string) => string | undefined {
  const t = useTranslation('plugin');
  return useCallback(
    (plugin: string) =>
      plugin === 'core' ? undefined : t('feature.providedBy', 'Provided by the {plugin} plugin.', { plugin }),
    [t]
  );
}
