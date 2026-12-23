'use client';

import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react';
import {
  APP_MODE_STORAGE_KEY,
  type AppMode,
  DisplayPreferencesContextProvider,
  MOTION_STORAGE_KEY,
  CONTRAST_STORAGE_KEY,
  type Contrast,
  TEXT_SIZE_STORAGE_KEY,
  type DisplayPreferences,
  type TextSize,
} from '@whity/ui/display-preferences';
import { MOTION_MODES, type MotionMode } from '@whity/ui/lottie';

import { useAuth } from '@/lib/auth-context';
import { api } from '@/lib/api/client';

/**
 * A person's text size, Show technical details and Animations (W.3, A.1, A.3, LT.4).
 *
 * The account holds them, so they follow the person across devices. localStorage
 * keeps the size so the blocking script below can set it before first paint, as
 * the theme does; the signed-in fetch then corrects it. Tokens scale from
 * `<html data-text-size>`, so nothing else has to know.
 */

function applyTextSize(size: TextSize): void {
  if (size === 'larger') document.documentElement.dataset.textSize = 'larger';
  else delete document.documentElement.dataset.textSize;
}

function storeTextSize(value: TextSize): void {
  try {
    localStorage.setItem(TEXT_SIZE_STORAGE_KEY, value);
  } catch {
    // Private windows can refuse storage; the account still holds the choice.
  }
}

/** The motion player reads `<html data-motion>`; Full is the default and needs no attribute. */
function applyMotion(mode: MotionMode): void {
  if (mode === 'full') delete document.documentElement.dataset.motion;
  else document.documentElement.dataset.motion = mode;
}

function storeMotion(mode: MotionMode): void {
  try {
    localStorage.setItem(MOTION_STORAGE_KEY, mode);
  } catch {
    // As for the text size.
  }
}

/** Higher contrast (TH.12): the theme CSS writes its colours under `<html data-contrast="high">`. */
function applyContrast(contrast: Contrast): void {
  if (contrast === 'high') document.documentElement.dataset.contrast = 'high';
  else delete document.documentElement.dataset.contrast;
}

function storeContrast(contrast: Contrast): void {
  try {
    localStorage.setItem(CONTRAST_STORAGE_KEY, contrast);
  } catch {
    // As for the text size.
  }
}

function toAppMode(value: unknown): AppMode | null {
  return value === 'easy' || value === 'full' ? value : null;
}

/** What this browser remembers for this person, so the right frame shows before the account answers. */
function storedAppMode(userId: number): AppMode | null {
  try {
    const stored = localStorage.getItem(APP_MODE_STORAGE_KEY) ?? '';
    return stored.startsWith(`${userId}:`) ? toAppMode(stored.slice(`${userId}:`.length)) : null;
  } catch {
    return null;
  }
}

function storeAppMode(userId: number, mode: AppMode | null): void {
  try {
    if (mode === null) localStorage.removeItem(APP_MODE_STORAGE_KEY);
    else localStorage.setItem(APP_MODE_STORAGE_KEY, `${userId}:${mode}`);
  } catch {
    // As for the text size.
  }
}

function toMotion(value: unknown): MotionMode {
  return (MOTION_MODES as readonly unknown[]).includes(value) ? (value as MotionMode) : 'full';
}

const INIT_SCRIPT = `try{var d=document.documentElement;if(localStorage.getItem(${JSON.stringify(TEXT_SIZE_STORAGE_KEY)})==='larger')d.dataset.textSize='larger';var m=localStorage.getItem(${JSON.stringify(MOTION_STORAGE_KEY)});if(m==='calm'||m==='off')d.dataset.motion=m;if(localStorage.getItem(${JSON.stringify(CONTRAST_STORAGE_KEY)})==='high')d.dataset.contrast='high'}catch(e){}`;

/** `nonce`: this request's CSP nonce (READINESS CE-12), from the root layout. */
export function DisplayPreferencesInitScript({ nonce }: { nonce?: string } = {}) {
  return <script nonce={nonce} dangerouslySetInnerHTML={{ __html: INIT_SCRIPT }} />;
}

export function DisplayPreferencesProvider({ children }: { children: ReactNode }) {
  const { user } = useAuth();
  const [preferences, setPreferences] = useState<DisplayPreferences>({
    textSize: 'standard',
    showTechnicalDetails: false,
    animations: 'full',
    contrast: 'standard',
  });

  // Kept with whose it is: the next person to sign in here never gets the last one's frame.
  const [mode, setMode] = useState<{ userId: number; value: AppMode | null } | null>(null);
  const acceptMode = useCallback((owner: number, value: AppMode | null) => {
    setMode({ userId: owner, value });
    storeAppMode(owner, value);
  }, []);

  const accept = useCallback((next: DisplayPreferences) => {
    setPreferences(next);
    applyTextSize(next.textSize);
    storeTextSize(next.textSize);
    applyMotion(next.animations);
    storeMotion(next.animations);
    applyContrast(next.contrast ?? 'standard');
    storeContrast(next.contrast ?? 'standard');
  }, []);

  const userId = user !== null ? user.id : null;
  useEffect(() => {
    if (userId === null) return;
    let cancelled = false;
    void (async () => {
      try {
        const { data, response } = await api.GET('/api/v1/me/display-preferences');
        if (!response.ok || cancelled) return;
        const body = (data ?? {}) as { data?: Partial<DisplayPreferences> };
        if (cancelled || body.data === undefined) return;
        accept({
          textSize: body.data.textSize === 'larger' ? 'larger' : 'standard',
          showTechnicalDetails: body.data.showTechnicalDetails === true,
          animations: toMotion(body.data.animations),
          contrast: body.data.contrast === 'high' ? 'high' : 'standard',
        });
        acceptMode(userId, toAppMode(body.data.appMode));
      } catch {
        // Offline or a failed request: keep what's showing.
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [userId, accept, acceptMode]);

  const update = useCallback(
    (patch: Partial<DisplayPreferences>) => {
      if (patch.appMode !== undefined && userId !== null) acceptMode(userId, patch.appMode);
      setPreferences((current) => {
        const next = { ...current, ...patch };
        accept(next);
        return next;
      });
      void api.PUT('/api/v1/me/display-preferences', { body: patch as never }).catch(() => {
        // The browser keeps the choice; the next change retries the account.
      });
    },
    [accept, acceptMode, userId],
  );

  // Read only once somebody is signed in, which is never so on the server.
  const appMode = useMemo(() => {
    if (userId === null) return null;
    return mode?.userId === userId ? mode.value : storedAppMode(userId);
  }, [userId, mode]);
  const value = useMemo(() => ({ ...preferences, appMode, update }), [preferences, appMode, update]);

  return <DisplayPreferencesContextProvider value={value}>{children}</DisplayPreferencesContextProvider>;
}
