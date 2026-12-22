'use client';

/**
 * The brand as the skin shows it: its logo, or its name set in its own
 * heading font. `onBrand` picks the logo drawn for dark grounds.
 */
import { cn } from '@whity/ui/utils';
import { useLanguageCode } from '@whity/features/i18n';
import { useBranding } from '@/lib/branding-context';
import { inLanguage } from '@/lib/skin';

export function SkinBrand({ className, onBrand = false }: { className?: string; onBrand?: boolean }) {
  const branding = useBranding();
  const language = useLanguageCode();
  const name = inLanguage(branding.skin?.brand.name ?? branding.skin?.name, language) ?? branding.siteName;
  const logo = branding.skin?.brand.logo;
  if (logo) {
    if (onBrand) return <img src={logo.dark ?? logo.light} alt={name} className={cn('h-8 w-auto object-contain', className)} />;
    return (
      <>
        <img src={logo.light} alt={name} className={cn('h-8 w-auto object-contain', logo.dark && 'dark:hidden', className)} />
        {logo.dark && <img src={logo.dark} alt={name} className={cn('hidden h-8 w-auto object-contain dark:block', className)} />}
      </>
    );
  }
  return (
    <span data-slot="skin-wordmark" className={cn('font-heading leading-tight font-semibold', className)}>
      {name}
    </span>
  );
}
