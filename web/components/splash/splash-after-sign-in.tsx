'use client';

/**
 * The splash waiting for this person, in the moment after sign-in (WHIT-1803,
 * docs/design/52-splash-screens.md). The queue decides whether it may open; this
 * asks which one, shows it and keeps the answer with the account.
 *
 * It never holds anybody up: when a call fails or is slow, nothing opens. An
 * answer that could not be kept means only that it comes back next time.
 */
import { useEffect, useRef, useState } from 'react';
import { Dialog as DialogPrimitive } from 'radix-ui';
import type { components } from '@whity/api-client';
import { DialogOverlay, DialogPortal } from '@whity/ui/dialog';
import { cn, useIsDarkMode } from '@whity/ui/utils';
import { DEFAULT_PRODUCT_NAME } from '@whity/features/i18n';
import { SplashCard } from '@/components/splash/splash-card';
import { AFTER_SIGN_IN_WAIT_MS, useAfterSignIn, useAfterSignInState } from '@/lib/after-sign-in';
import { api } from '@/lib/api/client';
import { useBranding } from '@/lib/branding-context';

type Waiting = Omit<components['schemas']['SplashWaiting'], 'picture_url'> & { picture_url: string | null };
type Answer = components['schemas']['SplashAnswerRequest']['answer'];

/** The picture may take what is left of this, so waiting for it never costs the splash its turn. */
const PICTURE_WAIT_MS = AFTER_SIGN_IN_WAIT_MS - 700;

export function SplashAfterSignIn({ easy = false }: { easy?: boolean }) {
  const { siteName, productName = DEFAULT_PRODUCT_NAME } = useBranding();
  const isDark = useIsDarkMode();
  const undecided = useAfterSignInState() === 'deciding';
  // `undefined` until the server has answered.
  const [splash, setSplash] = useState<Waiting | null | undefined>(undefined);

  const asked = useRef(false);
  useEffect(() => {
    if (!undecided || asked.current) return;
    asked.current = true;
    const started = performance.now();
    void (async () => {
      try {
        const { data } = await api.GET('/api/v1/me/splash');
        const waiting = data?.data ?? null;
        // With its picture ready, or without one: never with an empty box, and never waiting long.
        const left = Math.max(0, PICTURE_WAIT_MS - (performance.now() - started));
        const url = waiting?.picture_url;
        const inTime = !!url && (await Promise.race([ready(url), new Promise<false>((go) => setTimeout(go, left, false))]));
        setSplash(waiting && { ...waiting, picture_url: inTime ? url : null });
      } catch {
        setSplash(null);
      }
    })();
  }, [undecided]);

  const place = useAfterSignIn({ id: 'splash', kind: 'splash', wants: splash === undefined ? null : splash !== null });
  const id = splash?.id;

  const shown = useRef(false);
  useEffect(() => {
    if (!place.active || id === undefined || shown.current) return;
    shown.current = true;
    void keep(id, 'shown');
  }, [place.active, id]);

  if (!splash || !place.active) return null;

  const answer = (how: Answer) => {
    void keep(splash.id, how);
    place.done();
  };

  return (
    <DialogPrimitive.Root open onOpenChange={(open) => !open && answer('later')}>
      <DialogPortal>
        <DialogOverlay />
        <DialogPrimitive.Content
          data-testid="splash"
          aria-describedby={undefined}
          // The card takes the focus, not a button: a key pressed too early answers nothing.
          onOpenAutoFocus={(event) => {
            event.preventDefault();
            (event.currentTarget as HTMLElement | null)?.focus();
          }}
          className={cn(
            isDark && 'dark',
            '@container-size fixed inset-0 z-50 overflow-y-auto overscroll-contain outline-none print:hidden',
            'data-open:animate-in data-open:fade-in-0 data-open:slide-in-from-bottom-2 data-open:duration-(--dur-slow)'
          )}
        >
          <SplashCard
            texts={splash.texts}
            from={splash.from === 'operator' ? productName : siteName}
            link={splash.link}
            pictureUrl={splash.picture_url}
            easy={easy}
            required={splash.required}
            heading={(heading) => <DialogPrimitive.Title asChild>{heading}</DialogPrimitive.Title>}
            onOpen={() => answer('opened')}
            onLater={() => answer('later')}
            onDismiss={() => answer('dismissed')}
            onNotNow={() => answer('not_now')}
          />
        </DialogPrimitive.Content>
      </DialogPortal>
    </DialogPrimitive.Root>
  );
}

/** Loaded and ready to paint. False when it is broken. */
async function ready(url: string): Promise<boolean> {
  try {
    const picture = new Image();
    picture.src = url;
    await picture.decode();
    return true;
  } catch {
    return false;
  }
}

async function keep(id: number, answer: Answer): Promise<void> {
  try {
    await api.POST('/api/v1/me/splash/{id}', { params: { path: { id } }, body: { answer }, keepalive: true });
  } catch {
    // It comes back at the next sign-in.
  }
}
