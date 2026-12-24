'use client';

import type { SystemStateProps } from '@whity/ui/system-state';
import { OutcomeIcon } from '@/components/auth/public-outcome';
import { SkinArt } from '@/components/skin/skin-art';
import { SkinBrand } from '@/components/skin/skin-brand';
import { useBranding } from '@/lib/branding-context';

/**
 * The brand and drawing of a full-page state while a skin is in use
 * (WHIT-1739): its logo or name, and its own drawing in place of Whity's.
 * Nothing without a skin, so the page keeps Whity's.
 */
export function useSkinSystemState(icon: SystemStateProps['icon']): Pick<SystemStateProps, 'brand' | 'art'> {
  const { skin } = useBranding();
  if (!skin) return {};
  const drawing = skin.art.error ?? skin.art.empty;
  return {
    brand: <SkinBrand alone className="block text-2xl" />,
    art: drawing ? <SkinArt art={drawing} className="h-32 w-48 object-contain" /> : <OutcomeIcon name={icon} tone="muted" />,
  };
}
