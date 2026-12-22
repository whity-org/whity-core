'use client';

/**
 * The brand as the skin shows it: its logo, or its name set in its own
 * heading font. A name or logo set by hand in Settings wins over the skin's. `onBrand` picks the logo drawn for dark grounds.
 */
import { cn } from '@whity/ui/utils';
import { useLanguageCode } from '@whity/features/i18n';
import { useBranding } from '@/lib/branding-context';
import { inLanguage } from '@/lib/skin';

export function SkinBrand({ className, onBrand = false }: { className?: string; onBrand?: boolean }) {
  const branding = useBranding();
  const language = useLanguageCode();
  // The server says which name won: the skin's own, or the one set by hand.
  const own = branding.skin?.brand.name ?? branding.skin?.name;
  const name = (own?.en === branding.siteName ? inLanguage(own, language) : null) ?? branding.siteName;
  const logo = branding.skin?.brand.logo ?? (branding.logoWideUrl ? { light: branding.logoWideUrl, dark: branding.logoWideDarkUrl } : null);
  if (logo) {
    if (onBrand) return <img src={logo.dark ?? logo.light} alt={name} className={cn('h-8 w-auto object-contain', className)} />;
    // Which of the two shows comes last, so the caller's own `block` can't show both.
    return (
      <>
        <img src={logo.light} alt={name} className={cn('h-8 w-auto object-contain', className, logo.dark && 'dark:hidden')} />
        {logo.dark && <img src={logo.dark} alt={name} className={cn('h-8 w-auto object-contain', className, 'hidden dark:block')} />}
      </>
    );
  }
  return (
    <span data-slot="skin-wordmark" className={cn('font-heading leading-tight font-semibold', className)}>
      {name}
    </span>
  );
}
