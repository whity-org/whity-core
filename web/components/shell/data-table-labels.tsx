'use client';

/**
 * The words of every data table's phone controls (PwLists), translated once
 * for the whole app, and the way from a list's search to the app's own.
 */

import { useMemo } from 'react';
import { DataTablePhoneLabelsProvider } from '@whity/ui/data-table';
import type { SearchScopeLabels } from '@whity/ui/search-scope';
import { useTranslation } from '@whity/features/i18n';
import { openSearch } from './open-search';

export function useSearchScopeLabels(): SearchScopeLabels {
  const t = useTranslation('common');
  return useMemo(
    () => ({
      label: t('search.in', 'Search in'),
      list: t('search.inList', 'In this list'),
      everywhere: t('search.everywhere', 'Everywhere'),
    }),
    [t],
  );
}

/** `everywhere` is off where the shell has no search of its own (easy mode). */
export function DataTableLabels({ everywhere = false, children }: { everywhere?: boolean; children: React.ReactNode }) {
  const t = useTranslation('common');
  const scope = useSearchScopeLabels();
  const searchEverywhere = useMemo(
    () => (everywhere ? { labels: scope, onOpen: (words: string, back: (words: string) => void) => openSearch({ words, back }) } : null),
    [everywhere, scope],
  );
  const labels = useMemo(
    () => ({
      sort: t('list.sort', 'Sort'),
      sortTitle: t('list.sortTitle', 'Sort'),
      ascending: (column: string) => t('list.ascending', '{column}, lowest first').replace('{column}', column),
      descending: (column: string) => t('list.descending', '{column}, highest first').replace('{column}', column),
      defaultOrder: t('list.defaultOrder', 'Default order'),
      select: t('list.select', 'Select'),
      cancel: t('list.cancel', 'Cancel'),
      chosen: (count: number) => t('list.chosen', '{count} chosen').replace('{count}', String(count)),
      clearAll: t('list.clearAll', 'Clear all'),
      chooseAll: t('list.chooseAll', 'Choose all'),
      filter: t('list.filter', 'Filter'),
      filtersTitle: t('list.filtersTitle', 'Filters'),
      clearFilters: t('list.clearFilters', 'Clear all'),
      done: t('list.done', 'Done'),
      removeFilter: (label: string) => t('list.removeFilter', 'Remove filter: {label}').replace('{label}', label),
    }),
    [t],
  );
  return <DataTablePhoneLabelsProvider labels={labels} searchEverywhere={searchEverywhere}>{children}</DataTablePhoneLabelsProvider>;
}
