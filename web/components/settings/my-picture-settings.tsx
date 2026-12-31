'use client';

/**
 * My settings › Profile › Picture (M.34, M.36, M.38; WHIT-2301): a person picks
 * another pattern, or uses a photo of their own. Theirs in every workspace.
 */

import { useCallback, useEffect, useRef, useState } from 'react';
import { Avatar, personSeed } from '@whity/ui/avatar';
import { Button } from '@whity/ui/button';
import {
  Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@whity/ui/dialog';
import { PhotoCrop, drawPhoto, type PhotoPlace } from '@whity/ui/photo-crop';
import { Skeleton } from '@whity/ui/skeleton';
import { cn } from '@whity/ui/utils';
import { api } from '@/lib/api/client';
import { useAuth } from '@/lib/auth-context';
import { usePeoplePictures, type ChosenPicture } from '@/lib/people-pictures';
import { useToast } from '@/lib/toast-context';
import { useTranslation } from '@whity/features/i18n';

/** The choices beside the person's first pattern: six in the row (M.36). */
const OTHERS = 5;

function newSeed(): string {
  const letters = 'abcdefghijklmnopqrstuvwxyz0123456789';
  return `own-${Array.from(crypto.getRandomValues(new Uint8Array(10)), (n) => letters[n % letters.length]).join('')}`;
}

const newSeeds = () => Array.from({ length: OTHERS }, newSeed);

/** The file's bytes as the API takes them. */
async function base64(blob: Blob): Promise<string> {
  const url = await new Promise<string>((done, failed) => {
    const reader = new FileReader();
    reader.onload = () => done(String(reader.result));
    reader.onerror = () => failed(new Error('unreadable'));
    reader.readAsDataURL(blob);
  });
  return url.slice(url.indexOf(',') + 1);
}

export function MyPictureSettings() {
  const t = useTranslation('auth');
  const { user } = useAuth();
  const { addToast } = useToast();
  const pictures = usePeoplePictures();
  const [saved, setSaved] = useState<ChosenPicture | null>(null);
  // Undefined while nothing is picked; null is the first pattern, made from their id.
  const [picked, setPicked] = useState<string | null | undefined>(undefined);
  const [others, setOthers] = useState<string[]>([]);
  const [saving, setSaving] = useState(false);
  const [image, setImage] = useState<HTMLImageElement | null>(null);
  const file = useRef<HTMLInputElement>(null);
  const me = user?.id;

  useEffect(() => {
    let left = false;
    const load = async () => {
      const mine = await api.GET('/api/v1/me/picture').then(({ data }) => data?.data, () => undefined);
      if (left) return;
      const chosen = mine ?? { seed: null, photo: null };
      setSaved(chosen);
      // The pattern they have is always among the choices.
      setOthers(chosen.seed === null ? newSeeds() : [chosen.seed, ...newSeeds().slice(1)]);
    };
    void load();
    return () => {
      left = true;
    };
  }, []);

  const save = async (body: { seed: string | null } | { photo: string | null }, done: string) => {
    setSaving(true);
    try {
      const { data, response } = await api.PUT('/api/v1/me/picture', { body });
      if (!data) {
        addToast(
          response.status === 403
            ? t('settings.picture.refused', 'You signed in through this workspace’s own sign-in, so you can’t change your picture here.')
            : t('settings.picture.saveFailed', 'Your picture wasn’t saved. Try again.'),
          'error'
        );
        return false;
      }
      setSaved(data.data);
      setPicked(undefined);
      if (me != null) pictures?.set(String(me), data.data);
      addToast(done, 'success');
      return true;
    } catch {
      addToast(t('settings.picture.saveFailed', 'Your picture wasn’t saved. Try again.'), 'error');
      return false;
    } finally {
      setSaving(false);
    }
  };

  const open = (chosen: File | undefined) => {
    if (!chosen) return;
    const next = new Image();
    next.onload = () => setImage(next);
    next.onerror = () => {
      URL.revokeObjectURL(next.src);
      addToast(t('settings.picture.unreadable', 'This file can’t be opened as a photo. Choose a JPEG or PNG.'), 'error');
    };
    next.src = URL.createObjectURL(chosen);
  };
  const close = () => {
    if (image) URL.revokeObjectURL(image.src);
    setImage(null);
  };

  if (saved === null || me == null) return <Skeleton className="h-48 max-w-md" />;

  const photo = saved.photo !== null && picked === undefined;
  const current = picked === undefined ? saved.seed : picked;
  const choices = [null, ...others];

  return (
    <div className="max-w-md space-y-5">
      <div className="flex items-center gap-4">
        {photo ? (
          <Avatar name={user?.display_name ?? ''} personId={me} src={`/api/v1/people/${me}/picture?v=${saved.photo}`} size={96} />
        ) : (
          <Avatar name={user?.display_name ?? ''} pattern={current ?? personSeed({ personId: me })} size={96} />
        )}
        <p className="min-w-0 flex-1 text-sm text-muted-foreground">
          {photo
            ? t('settings.picture.photoHint', 'This is your photo. A pattern takes its place if you pick one.')
            : t('settings.picture.patternHint', 'Tap a pattern you like, or Shuffle for new ones.')}
        </p>
      </div>
      <div role="group" aria-label={t('settings.picture.patterns', 'Patterns')} className="flex flex-wrap gap-2">
        {choices.map((seed, index) => {
          const chosen = !photo && seed === current;
          return (
            <button
              key={seed ?? 'first'}
              type="button"
              aria-pressed={chosen}
              aria-label={
                seed === null
                  ? t('settings.picture.first', 'Your first pattern')
                  : t('settings.picture.pattern', 'Pattern {number}', { number: index + 1 })
              }
              disabled={saving}
              onClick={() => setPicked(seed)}
              className={cn(
                'rounded-full p-0.5 outline-none ring-2 ring-transparent focus-visible:ring-ring/50',
                chosen && 'ring-primary focus-visible:ring-primary'
              )}
            >
              <span aria-hidden="true" className="block">
                <Avatar name="" pattern={seed ?? personSeed({ personId: me })} size={44} />
              </span>
            </button>
          );
        })}
      </div>
      <div className="flex flex-wrap gap-2">
        {picked !== undefined && (picked !== saved.seed || saved.photo !== null) && (
          <Button type="button" disabled={saving} onClick={() => void save({ seed: picked }, t('settings.picture.saved', 'Picture saved.'))}>
            {saving ? t('settings.picture.saving', 'Saving…') : t('settings.picture.save', 'Save picture')}
          </Button>
        )}
        <Button
          type="button"
          variant="outline"
          disabled={saving}
          onClick={() => {
            const next = newSeeds();
            setOthers(next);
            setPicked(next[0]);
          }}
        >
          {t('settings.picture.shuffle', 'Shuffle')}
        </Button>
        <Button type="button" variant="outline" disabled={saving} onClick={() => file.current?.click()}>
          {saved.photo === null ? t('settings.picture.usePhoto', 'Use a photo') : t('settings.picture.changePhoto', 'Change photo')}
        </Button>
        {saved.photo !== null && (
          <Button
            type="button"
            variant="outline"
            disabled={saving}
            onClick={() => void save({ photo: null }, t('settings.picture.removed', 'Photo removed. Your pattern is back.'))}
          >
            {t('settings.picture.removePhoto', 'Remove photo')}
          </Button>
        )}
      </div>
      {/* A phone offers its camera and its photos here by itself. */}
      <input
        ref={file}
        type="file"
        accept="image/*"
        hidden
        data-testid="picture-file"
        onChange={(event) => {
          open(event.target.files?.[0]);
          event.target.value = '';
        }}
      />
      <Dialog open={image !== null} onOpenChange={(isOpen) => !isOpen && !saving && close()}>
        {image && (
          <CropDialog
            image={image}
            saving={saving}
            onCancel={close}
            onUse={async (place) => {
              const drawn = await drawPhoto(image, place).then(base64).catch(() => null);
              if (drawn === null) {
                addToast(t('settings.picture.unreadable', 'This file can’t be opened as a photo. Choose a JPEG or PNG.'), 'error');
              } else if (await save({ photo: drawn }, t('settings.picture.saved', 'Picture saved.'))) {
                close();
              }
            }}
          />
        )}
      </Dialog>
    </div>
  );
}

function CropDialog({
  image, saving, onUse, onCancel,
}: {
  image: HTMLImageElement;
  saving: boolean;
  onUse: (place: PhotoPlace) => Promise<void>;
  onCancel: () => void;
}) {
  const t = useTranslation('auth');
  const place = useRef<PhotoPlace>({ zoom: 1, x: 0, y: 0, turn: 0 });
  const remember = useCallback((next: PhotoPlace) => {
    place.current = next;
  }, []);
  return (
    <DialogContent closeLabel={t('settings.picture.crop.cancel', 'Cancel')}>
      <DialogHeader>
        <DialogTitle>{t('settings.picture.crop.title', 'Place your photo')}</DialogTitle>
        <DialogDescription>
          {t('settings.picture.crop.description', 'Only the part in the circle is kept, without the place or time it was taken.')}
        </DialogDescription>
      </DialogHeader>
      <PhotoCrop
        image={image}
        onChange={remember}
        labels={{
          area: t('settings.picture.crop.area', 'Your photo. The arrow keys move it.'),
          hint: t('settings.picture.crop.hint', 'Drag to move it, pinch to zoom.'),
          zoom: t('settings.picture.crop.zoom', 'Zoom'),
          turn: t('settings.picture.crop.turn', 'Turn'),
          preview: t('settings.picture.crop.preview', 'How it’ll look'),
        }}
      />
      <DialogFooter>
        <Button type="button" variant="outline" disabled={saving} onClick={onCancel}>
          {t('settings.picture.crop.cancel', 'Cancel')}
        </Button>
        <Button type="button" disabled={saving} onClick={() => void onUse(place.current)}>
          {saving ? t('settings.picture.saving', 'Saving…') : t('settings.picture.crop.use', 'Use this photo')}
        </Button>
      </DialogFooter>
    </DialogContent>
  );
}
