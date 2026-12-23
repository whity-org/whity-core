'use client';

/**
 * The product's logo as the app's own menu shows it: the logos in use (set by
 * hand, or the skin's), the Whity lockup when nobody has renamed the
 * installation, else its name. The server decides whose brand that is, so skins
 * and white-labeling need nothing here. `square` is the mark alone.
 */
import { useLanguageCode } from '@whity/features/i18n';
import { Lockup } from '@whity/ui/lockup';
import { Mark } from '@whity/ui/mark';
import { cn } from '@whity/ui/utils';
import { useBranding } from '@/lib/branding-context';
import { inLanguage } from '@/lib/skin';

/** The installation's name when nobody has renamed it: it shows the lockup. */
const DEFAULT_SITE_NAME = 'Whity';

/** `onSidebar`: on the sidebar's own ground, which a theme may make dark in light mode too (brand-theme-css.ts). */
export function ProductBrand({ square = false, onSidebar = false }: { square?: boolean; onSidebar?: boolean }) {
  const branding = useBranding();
  const language = useLanguageCode();
  const light = square ? branding.logoSquareUrl : branding.logoWideUrl;
  const dark = square ? branding.logoSquareDarkUrl : branding.logoWideDarkUrl;

  if (light) {
    const size = square ? 'mx-auto h-8 w-8 object-contain' : 'h-8 w-auto max-w-[180px] object-contain';
    return (
      <>
        <img src={light} alt={branding.siteName} data-sidebar-logo={onSidebar ? (dark ? 'light' : 'only') : undefined} className={cn(size, dark && 'dark:hidden')} />
        {/* WHIT-1553: the dark-mode logo, when the workspace has one. */}
        {dark && <img src={dark} alt={branding.siteName} data-sidebar-logo={onSidebar ? 'dark' : undefined} className={cn(size, 'hidden dark:block')} />}
      </>
    );
  }
  if (square) {
    return branding.siteName === DEFAULT_SITE_NAME ? (
      <div className="flex justify-center">
        <Mark size={24} />
      </div>
    ) : (
      <div className="text-center text-xl font-semibold">{branding.siteName.charAt(0).toUpperCase()}</div>
    );
  }
  // Not a heading: each page's own title is its one h1 (WHIT-1202).
  return branding.siteName === DEFAULT_SITE_NAME ? (
    <p className="m-0" data-slot="sidebar-brand">
      <Lockup size={24} />
    </p>
  ) : (
    <p className="text-xl font-semibold" data-slot="sidebar-brand">
      {inLanguage(branding.skin?.brand.name, language) ?? branding.siteName}
    </p>
  );
}
