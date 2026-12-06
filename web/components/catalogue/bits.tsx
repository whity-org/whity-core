'use client';

/** Small pieces the menu's screens share (WHIT-1520, design section 45 §6). */

import { useCallback } from 'react';
import { Badge } from '@whity/ui/badge';
import { Icon } from '@whity/ui/icon';
import { localizedText, type LocalizedText } from '@whity/ui/localized-text';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { catalogueApi, type Listing, type MenuSettings } from '@/lib/catalogue/api';

type Text = LocalizedText | Record<string, string> | null | undefined;

/** Words the workspace wrote, in the reader's language. */
export function useText(): (text: Text, fallback?: string) => string {
  const language = useLanguageCode();
  return useCallback((text, fallback = '') => localizedText(text, language, null, fallback), [language]);
}

/** What a state is called; plugins' come with the settings. */
export function useStateLabel(settings: MenuSettings | null): (key: string) => string {
  const t = useTranslation('admin');
  const text = useText();
  return (key) => {
    switch (key) {
      case 'draft':
        return t('catalogue.status.draft', 'Draft');
      case 'live':
        return t('catalogue.status.live', 'On sale');
      case 'sold_out':
        return t('catalogue.status.soldOut', 'Sold out');
      case 'hidden':
        return t('catalogue.status.hidden', 'Hidden');
      default:
        return text(settings?.states.find((s) => s.key === key)?.label, t('catalogue.status.other', 'Being worked on'));
    }
  };
}

export function ListingStatus({ status, label }: { status: string; label: string }) {
  const variant = status === 'live' ? 'success' : status === 'sold_out' ? 'warning' : status === 'draft' || status === 'hidden' ? 'outline' : 'info';
  return (
    <Badge variant={variant} data-testid="listing-status">
      {label}
    </Badge>
  );
}

/** The photo the menu shows first, or a plain tile. */
export function ListingPhoto({ listing, className = 'size-10' }: { listing: Listing; className?: string }) {
  const photo = listing.media[0];
  return photo ? (
    // A signed-in image from the API: next/image can't send the session through its optimiser.
    // eslint-disable-next-line @next/next/no-img-element
    <img src={catalogueApi.photoUrl(photo.id)} alt="" className={`${className} shrink-0 rounded-control border border-border object-cover`} />
  ) : (
    <span className={`${className} flex shrink-0 items-center justify-center rounded-control bg-muted text-muted-foreground`}>
      <Icon name="image" size={16} />
    </span>
  );
}

/** A field's label, its control, and a line of help under it. */
export function Field({ id, label, hint, children }: { id: string; label: string; hint?: string; children: React.ReactNode }) {
  return (
    <div className="grid min-w-0 content-start gap-1.5">
      <label htmlFor={id} className="text-sm font-medium text-foreground">
        {label}
      </label>
      {children}
      {hint && (
        <p id={`${id}-hint`} className="m-0 text-sm text-muted-foreground">
          {hint}
        </p>
      )}
    </div>
  );
}
