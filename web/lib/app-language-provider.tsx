'use client';

import { usePathname } from 'next/navigation';
import { LanguageProvider } from '@whity/features/i18n';
import { useAuth } from '@/lib/auth-context';
import { useBranding } from '@/lib/branding-context';

/**
 * Binds the shared LanguageProvider to THIS app's notion of "who is signed in".
 *
 * The provider itself is deliberately auth-agnostic (non-Next shells consume
 * it too), so it takes an opaque `identityKey` rather than reading an auth
 * context. This component is the Next binding: it hands over the profile id.
 *
 * Why it matters: signing in is a client-side navigation, so without this the
 * provider would keep the language it resolved for the anonymous visitor —
 * a user whose profile says Arabic would land on an English, left-to-right
 * dashboard until they happened to reload the page. The layout cannot do this
 * itself; it is a server component and cannot read auth state.
 *
 * It also hands over the installation's product name (PI.1), so `{product}`
 * in any string reads the name this installation goes by.
 *
 * A workspace's customer area (`/@handle`) opens in the browser's language on a
 * first visit (WHIT-1779): most of its visitors have no account yet to say.
 */
export function AppLanguageProvider({ children }: { children: React.ReactNode }) {
  const { user } = useAuth();
  const { productName, skin } = useBranding();
  // The skin's names only while its English one is the product's name: a name set by hand wins.
  const names = skin?.brand.name ?? skin?.name;
  // Pages a first visitor opens: they start in the browser's language (sign-up since WHIT-1956).
  const forVisitors = /^\/(@|w\/|register$)/.test(usePathname() ?? '');

  return (
    <LanguageProvider
      identityKey={user?.id ?? null}
      productName={productName}
      productNames={names && names.en === productName ? { en: names.en, ar: names.ar } : undefined}
      words={skin?.words.strings}
      startInBrowserLanguage={forVisitors}
    >
      {children}
    </LanguageProvider>
  );
}
