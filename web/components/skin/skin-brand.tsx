'use client';

/**
 * The brand as the skin shows it: its logo, or its name set in its own
 * heading font. A name or logo set by hand in Settings wins over the skin's. `onBrand` picks the logo drawn for dark grounds,
 * `alone` the one for a page where the product stands alone, such as sign-in (SDK 1.256).
 */
import { cn } from '@whity/ui/utils';
import { useLanguageCode } from '@whity/features/i18n';
import { useBranding } from '@/lib/branding-context';
import { inLanguage } from '@/lib/skin';
import { SkinArt } from './skin-art';

export function SkinBrand({ className, onBrand = false, alone = false }: { className?: string; onBrand?: boolean; alone?: boolean }) {
  const branding = useBranding();
  const language = useLanguageCode();
  // The server says which name won: the skin's own, or the one set by hand.
  const own = branding.skin?.brand.name ?? branding.skin?.name;
  const name = (own?.en === branding.siteName ? inLanguage(own, language) : null) ?? branding.siteName;
  const standalone = (alone && branding.skin?.brand.standalone) || null;
  // It often carries a second line, so it stands taller.
  const size = standalone ? 'h-11 w-auto object-contain' : 'h-8 w-auto object-contain';
  const logo = standalone ?? branding.skin?.brand.logo ?? (branding.logoWideUrl ? { light: branding.logoWideUrl, dark: branding.logoWideDarkUrl ?? null } : null);
  if (logo) {
    if (onBrand) return <img src={logo.dark ?? logo.light} alt={name} className={cn(size, className)} />;
    return <SkinArt art={logo} alt={name} className={cn(size, className)} />;
  }
  return (
    <span data-slot="skin-wordmark" className={cn('font-heading leading-tight font-semibold', className)}>
      {name}
    </span>
  );
}
