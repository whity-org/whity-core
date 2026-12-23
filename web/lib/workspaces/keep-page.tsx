'use client';

import { useEffect } from 'react';
import { usePathname, useRouter } from 'next/navigation';
import { useTranslation } from '@whity/features/i18n';
import { useAuth } from '@/lib/auth-context';
import { useHomePath } from '@/lib/branding-context';
import { useNavigation } from '@/lib/navigation-context';
import { useToast } from '@/lib/toast-context';
import { pageIsGone } from '@/lib/workspaces/recent';

/** The menu last on screen and the session it was for. This tab's; a switch remounts everything inside `SessionScope`. */
let last: { epoch: number; hrefs: string[] } | null = null;

/** For tests: forget the menu of the last workspace. */
export function forgetLastMenuForTests(): void {
  last = null;
}

/**
 * After a switch the person stays on their page (`SessionScope`). When the
 * workspace they entered has no such page, a plugin it doesn't use or a screen
 * their role there can't open, they get its home and a line saying why, not a
 * dead page (WHIT-1801).
 */
export function KeepPage() {
  const { session } = useAuth();
  const { items, isLoading } = useNavigation();
  const pathname = usePathname();
  const router = useRouter();
  const homePath = useHomePath();
  const { addToast } = useToast();
  const t = useTranslation('common');

  useEffect(() => {
    // An empty menu is one that failed to load: it says nothing about pages.
    if (isLoading || items.length === 0) return;
    const hrefs = items.map((item) => item.href);
    const before = last;
    last = { epoch: session.epoch, hrefs };
    if (before === null || before.epoch === session.epoch || !session.land || pathname === null) return;
    if (!pageIsGone(pathname, before.hrefs, hrefs)) return;
    router.replace(homePath);
    addToast(t('workspaceSwitch.pageGone', 'This workspace doesn’t have the page you were on, so here is its home.'), 'info');
  }, [items, isLoading, session, pathname, router, homePath, addToast, t]);

  return null;
}
