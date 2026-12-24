import type { ArtFiles } from '@whity/plugin-sdk/skin';
import { cn } from '@whity/ui/utils';

/** A picture of the skin's, light or dark with the page. Which of the two shows comes last, so the caller's own `block` can't show both. */
export function SkinArt({ art, alt = '', className, ...rest }: { art: ArtFiles; alt?: string; className?: string } & { 'data-slot'?: string }) {
  return (
    <>
      <img {...rest} src={art.light} alt={alt} className={cn(className, art.dark && 'dark:hidden')} />
      {art.dark && <img {...rest} src={art.dark} alt={alt} className={cn(className, 'hidden dark:block')} />}
    </>
  );
}
