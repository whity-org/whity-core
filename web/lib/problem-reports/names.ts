'use client';

/**
 * What a problem report holds, in plain words (WHIT-2180).
 *
 * A report never holds text from the page: a page is its route, such as
 * `/sales/orders/[id]`, and a button is the key of its words, such as
 * `forms:form.send`. Here both become words again, in the reader's language.
 */

import { useCallback, useContext, useEffect, useMemo } from 'react';
import { LanguageContext, useTranslation } from '@whity/features/i18n';
import { useNavItemLabels } from '@/lib/nav-item-labels';
import stableIds from '@/lib/routes/stable-ids.json';

const KEY = /^([a-z]{1,30}):(.+)$/;

/** The words behind `domain:key`, or null when there are none. Names the domains it will need. */
export function useOwnWords(refs: readonly (string | null | undefined)[]): (ref: string | null | undefined) => string | null {
  const context = useContext(LanguageContext);
  const ensureDomain = context?.ensureDomain;
  const getTranslation = context?.getTranslation;
  const product = context?.productName ?? 'Whity';
  const domains = [...new Set(refs.map((ref) => KEY.exec(ref ?? '')?.[1] ?? ''))].filter(Boolean).sort().join(',');
  useEffect(() => {
    for (const domain of domains.split(',')) if (domain !== '') ensureDomain?.(domain);
  }, [domains, ensureDomain]);

  return useCallback(
    (ref) => {
      const [, domain, key] = KEY.exec(ref ?? '') ?? [];
      if (domain === undefined || key === undefined || getTranslation === undefined) return null;
      const words = getTranslation(domain, key, key);
      return words === key ? null : words.replaceAll('{product}', product);
    },
    [getTranslation, product]
  );
}

/** `/sales/orders/[id]` is inside `/sales`; `/salesroom` is not. */
const inside = (page: string, area: string) => page === area || page.startsWith(`${area}/`);

/** The name of a page a report speaks of: "Inbox", "A page in Sales", "Public form". */
export function usePageName(refs: readonly (string | null | undefined)[]): (page: string | null) => string {
  const t = useTranslation('common');
  const menu = useNavItemLabels();
  const ownWords = useOwnWords(refs);

  const named = useMemo<Record<string, string>>(
    () => ({
      '/f': t('problemReport.page.publicForm', 'Public form'),
      '/verify': t('problemReport.page.verify', 'Checking a document'),
      '/booking': t('problemReport.page.booking', 'Changing a booking'),
      '/booking/offer': t('problemReport.page.offer', 'A free time from the waiting list'),
      '/book': t('problemReport.page.book', 'Booking page'),
      '/quote': t('problemReport.page.quote', 'A quote, for the customer'),
      '/proposal': t('problemReport.page.proposal', 'A proposal, for the customer'),
      '/proposal-scope': t('problemReport.page.proposal', 'A proposal, for the customer'),
      '/proposal-questions': t('problemReport.page.proposal', 'A proposal, for the customer'),
      '/menu': t('problemReport.page.menu', 'Menu, for customers'),
      '/chat/[workspace]': t('problemReport.page.chat', 'Chat, for customers'),
      '/join': t('problemReport.page.join', 'Joining the workspace'),
      '/w': t('problemReport.page.customerArea', 'Customer area'),
      '/login': t('problemReport.page.signIn', 'Signing in'),
      '/forgot-password': t('problemReport.page.signIn', 'Signing in'),
      '/reset-password': t('problemReport.page.signIn', 'Signing in'),
      '/account-recovery': t('problemReport.page.signIn', 'Signing in'),
      '/register': t('problemReport.page.signUp', 'Signing up'),
      '/accept-invitation': t('problemReport.page.signUp', 'Signing up'),
      '/verify-email': t('problemReport.page.signUp', 'Signing up'),
      '/forms': t('problemReport.page.form', 'A form'),
      '/forms/responses': t('problemReport.page.response', 'A filled-in form'),
      '/admin/routes': t('problemReport.page.approval', 'An approval'),
      '/admin/document-routing': t('problemReport.page.approval', 'An approval'),
      '/admin/approval-gating': t('problemReport.page.approval', 'An approval'),
      '/admin/reviews': t('problemReport.page.review', 'A review'),
      '/admin/documents': t('problemReport.page.editor', 'Document editor'),
      '/problem-reports': t('problemReport.page.report', 'A problem report'),
      '/more': t('problemReport.page.more', 'More'),
    }),
    [t]
  );
  const places = useMemo(
    () => Object.entries(stableIds.nav).flatMap(([id, path]) => (menu[id] === undefined ? [] : [{ path, name: menu[id] }])),
    [menu]
  );

  return useCallback(
    (page) => {
      const unknown = t('problemReport.page.unknown', 'A page in {product}');
      if (page === null) return unknown;
      if (!page.startsWith('/')) return ownWords(page) ?? unknown;
      const own = Object.keys(named).filter((area) => inside(page, area)).sort((a, b) => b.length - a.length)[0];
      const place = places.filter(({ path }) => inside(page, path)).sort((a, b) => b.path.length - a.path.length)[0];
      if (own !== undefined && own.length >= (place?.path.length ?? 0)) return named[own] ?? unknown;
      if (place === undefined) return unknown;
      return place.path === page ? place.name : t('problemReport.page.inside', 'A page in {area}', { area: place.name });
    },
    [named, ownWords, places, t]
  );
}
