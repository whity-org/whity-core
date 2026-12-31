'use client';

/** An item's photos: the first is the one the menu shows. */

import { useRef, useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { catalogueApi, type Listing } from '@/lib/catalogue/api';
import { useToast } from '@/lib/toast-context';
import type { BilingualValue } from '@whity/ui/bilingual-input';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Icon } from '@whity/ui/icon';
import { cleanLocalizedText } from '@whity/ui/localized-text';
import { useTranslation } from '@whity/features/i18n';
import { useText } from './bits';
import { WordsInput } from './fields';
import { useCatalogueErrorText } from './use-catalogue-refusal';

type Photo = Listing['media'][number];

export function ListingPhotos({ listing, canWrite, onChanged }: { listing: Listing; canWrite: boolean; onChanged: () => Promise<void> }) {
  const t = useTranslation('admin');
  const catalogueErrorText = useCatalogueErrorText();
  const text = useText();
  const { addToast } = useToast();
  const file = useRef<HTMLInputElement>(null);
  const [busy, setBusy] = useState(false);
  const [describing, setDescribing] = useState<Photo | null>(null);
  const [alt, setAlt] = useState<BilingualValue>({});

  const run = async (work: () => Promise<unknown>): Promise<boolean> => {
    setBusy(true);
    try {
      await work();
      await onChanged();
      return true;
    } catch (e) {
      addToast(catalogueErrorText(e), 'error');
      return false;
    } finally {
      setBusy(false);
    }
  };

  const saveWords = async () => {
    if (describing === null) return;
    const words = cleanLocalizedText(alt);
    const done = await run(() => catalogueApi.updatePhoto(listing.id, describing.id, { alt: Object.keys(words).length === 0 ? null : words }));
    if (done) setDescribing(null);
  };

  return (
    <Card data-testid="listing-photos">
      <CardHeader>
        <CardTitle>{t('catalogue.photos.title', 'Photos')}</CardTitle>
        <CardDescription>{t('catalogue.photos.hint', 'The menu shows the first one.')}</CardDescription>
      </CardHeader>
      <CardContent className="space-y-4">
        {listing.media.map((photo, i) => {
          const name = t('catalogue.photos.number', 'photo {number}', { number: i + 1 });
          return (
            <div key={photo.id} className="flex items-center gap-3" data-testid={`listing-photo-${photo.id}`}>
              {/* A signed-in image from the API: next/image can't send the session through its optimiser. */}
              {/* eslint-disable-next-line @next/next/no-img-element */}
              <img src={catalogueApi.photoUrl(photo.id)} alt={text(photo.alt)} className="size-20 shrink-0 rounded-control border border-border object-cover" />
              <div className="min-w-0 flex-1 text-sm">
                <p className="m-0 line-clamp-2 text-muted-foreground">{text(photo.alt, t('catalogue.photos.noWords', 'Not described yet'))}</p>
                {canWrite && (
                  <div className="flex flex-wrap items-center">
                    <Button
                      variant="ghost"
                      disabled={busy}
                      onClick={() => {
                        setAlt({ ...(photo.alt ?? {}) });
                        setDescribing(photo);
                      }}
                    >
                      {t('catalogue.photos.describe', 'Describe')}
                    </Button>
                    <Button
                      variant="ghost"
                      size="icon"
                      disabled={busy || i === 0}
                      aria-label={t('catalogue.moveUp', 'Move {name} up', { name })}
                      onClick={() => void run(() => catalogueApi.updatePhoto(listing.id, photo.id, { position: i - 1 }))}
                    >
                      <Icon name="arrow-up" />
                    </Button>
                    <Button variant="ghost" size="icon" disabled={busy} aria-label={t('catalogue.remove', 'Remove {name}', { name })} onClick={() => void run(() => catalogueApi.deletePhoto(listing.id, photo.id))}>
                      <Icon name="delete" />
                    </Button>
                  </div>
                )}
              </div>
            </div>
          );
        })}
        {listing.media.length === 0 && !canWrite && <p className="m-0 text-sm text-muted-foreground">{t('catalogue.photos.none', 'No photos')}</p>}
        {canWrite && (
          <>
            <input
              ref={file}
              type="file"
              accept="image/jpeg,image/png,image/webp"
              className="hidden"
              aria-label={t('catalogue.photos.add', 'Add a photo')}
              data-testid="listing-photo-file"
              onChange={(e) => {
                const chosen = e.target.files?.[0];
                e.target.value = '';
                if (chosen) void run(() => catalogueApi.addPhoto(listing.id, chosen));
              }}
            />
            <Button variant="outline" loading={busy} onClick={() => file.current?.click()}>
              <Icon name="upload" />
              {t('catalogue.photos.add', 'Add a photo')}
            </Button>
          </>
        )}
      </CardContent>
      <Dialog open={describing !== null} onOpenChange={(open) => !open && setDescribing(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t('catalogue.photos.describeTitle', 'Describe the photo')}</DialogTitle>
            <DialogDescription>{t('catalogue.photos.describeHint', 'For people who can’t see it: what is in it, in a few words.')}</DialogDescription>
          </DialogHeader>
          <WordsInput id="photo-alt" label={t('catalogue.photos.words', 'What it shows')} value={alt} onChange={setAlt} />
          <DialogFooter>
            <Button variant="outline" onClick={() => setDescribing(null)}>
              {t('action.cancel', 'Cancel')}
            </Button>
            <Button loading={busy} onClick={() => void saveWords()}>
              {t('action.save', 'Save')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </Card>
  );
}
