'use client';

/** The live skin as data (SDK 1.238 `host.skin`): what a plugin's own drawing reads. */
import { useEffect, useMemo, useState } from 'react';
import type { WhityHostSkin } from '@whity/plugin-sdk/web';
import { bestLabel, fullColours } from '@whity/plugin-sdk/skin';
import { useLanguageCode } from '@whity/features/i18n';
import { useBranding } from '@/lib/branding-context';
import { useResolvedMode } from '@/lib/theme-mode-context';
import { inLanguage } from '@/lib/skin';

const FONT = 'sans-serif';

/**
 * The skin's faces as real family names. A canvas can't read a CSS variable,
 * and draws in the fallback until a face has arrived, so both are settled here
 * and a component that redraws when `skin` changes is right without knowing.
 */
function useFonts(id: string): WhityHostSkin['fonts'] {
  const [fonts, setFonts] = useState({ body: FONT, heading: FONT });
  useEffect(() => {
    let here = true;
    const style = getComputedStyle(document.documentElement);
    const body = style.getPropertyValue('--font-sans').trim() || FONT;
    const heading = style.getPropertyValue('--font-heading').trim() || body;
    const loaded = [body, heading].map((family) => document.fonts?.load(`600 16px ${family}`));
    void Promise.allSettled(loaded).then(() => here && setFonts({ body, heading }));
    return () => {
      here = false;
    };
  }, [id]);
  return fonts;
}

export function useHostSkin(): WhityHostSkin {
  const { skin, tokens, siteName, look } = useBranding();
  const compared = Boolean(look);
  const mode = useResolvedMode();
  const language = useLanguageCode();
  const fonts = useFonts(skin?.id ?? '');
  return useMemo(() => {
    const colours = fullColours(tokens?.[mode] ?? {}, mode);
    const colour = (role: string): string => {
      if (!(role in colours)) throw new Error(`host.skin.colour: there is no colour "${role}". Colours: ${Object.keys(colours).join(', ')}.`);
      return colours[role];
    };
    return {
      id: skin?.id ?? 'whity.default',
      mode,
      colour,
      charts: [1, 2, 3, 4, 5].map((n) => colour(`chart-${n}`)),
      labelOn: bestLabel,
      fonts,
      radius: parseInt(tokens?.vars['wy-radius-control'] ?? '10', 10),
      brandName: inLanguage(skin?.brand.name, language) ?? siteName,
      variants: skin?.attributes ?? {},
      compared,
      word: (key: string) => inLanguage(skin?.words.strings[key], language),
    };
  }, [skin, tokens, siteName, mode, language, fonts, compared]);
}
