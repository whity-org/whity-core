'use client';

import { useFetch } from '@/hooks/useFetch';
import { catalogueApi } from './api';

/** What every part of the menu needs: its settings, sections, add-ons and the shop's clock. */
export function useMenuBasics() {
  return useFetch(async () => {
    const [settings, sections, addons, hours] = await Promise.all([
      catalogueApi.settings(),
      catalogueApi.sections(),
      catalogueApi.addonGroups(),
      catalogueApi.hours('workspace', 0),
    ]);
    return { settings, sections, addons, timeZone: hours.own.time_zone };
  }, []);
}

export type MenuBasics = NonNullable<ReturnType<typeof useMenuBasics>['data']>;
