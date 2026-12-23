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

/** The person's own answer, and what the workspace starts them with while they have none. */
interface ModeFound {
  value: AppMode | null;
  start: AppMode;
  /** A plugin on in this workspace brings an easy mode of its own. */
  own: boolean;
}

/**
 * What this browser remembers for this person here, so the right frame shows
 * before the account answers. Undefined when it doesn't know: somebody who
 * hasn't chosen may start differently in each workspace.
 */
function storedAppMode(userId: number, tenantId: number): ModeFound | undefined {
  try {
    const stored = localStorage.getItem(APP_MODE_STORAGE_KEY) ?? '';
    if (!stored.startsWith(`${userId}:`)) return undefined;
    const own = toAppMode(stored.slice(`${userId}:`.length));
    if (own !== null) return { value: own, start: 'full', own: false };
    if (stored === `${userId}:own:${tenantId}`) return { value: null, start: 'full', own: true };
    const unanswered = `${userId}:none:${tenantId}:`;
    const start = stored.startsWith(unanswered) ? toAppMode(stored.slice(unanswered.length)) : null;
    return start === null ? undefined : { value: null, start, own: false };
  } catch {
    return undefined;
  }
}

function storeAppMode(userId: number, tenantId: number, { value, start, own }: ModeFound): void {
  try {
    localStorage.setItem(APP_MODE_STORAGE_KEY, `${userId}:${own ? `own:${tenantId}` : (value ?? `none:${tenantId}:${start}`)}`);
  } catch {
    // As for the text size.
  }
}

function toMotion(value: unknown): MotionMode {
  return (MOTION_MODES as readonly unknown[]).includes(value) ? (value as MotionMode) : 'full';
}

/** On a browser that doesn't know the person yet: longer than this and the full app shows. */
const MODE_WAIT_MS = 3000;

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

  const userId = user !== null ? user.id : null;
  const tenantId = user?.tenant_id ?? 0;
  // Kept with whose it is: the next person to sign in here never gets the last one's frame.
  const [mode, setMode] = useState<(ModeFound & { userId: number; tenantId: number; asked: boolean }) | null>(null);

  const accept = useCallback((next: DisplayPreferences) => {
    setPreferences(next);
    applyTextSize(next.textSize);
    storeTextSize(next.textSize);
    applyMotion(next.animations);
    storeMotion(next.animations);
    applyContrast(next.contrast ?? 'standard');
    storeContrast(next.contrast ?? 'standard');
  }, []);

  // Whose mode, and where, is not worth waiting for any longer: the account didn't answer, or not in time.
  const [gaveUp, setGaveUp] = useState<string | null>(null);
  useEffect(() => {
    if (userId === null) return;
    let cancelled = false;
    const timer = setTimeout(() => setGaveUp(`${userId}:${tenantId}`), MODE_WAIT_MS);
    void (async () => {
      try {
        const { data, response } = await api.GET('/api/v1/me/display-preferences');
        if (!response.ok || cancelled) return;
        const body = (data ?? {}) as { data?: Partial<DisplayPreferences> & { appModeStart?: unknown; appModeAsked?: unknown; appModeOwn?: unknown } };
        if (cancelled || body.data === undefined) return;
        accept({
          textSize: body.data.textSize === 'larger' ? 'larger' : 'standard',
          showTechnicalDetails: body.data.showTechnicalDetails === true,
          animations: toMotion(body.data.animations),
          contrast: body.data.contrast === 'high' ? 'high' : 'standard',
          askAppMode: body.data.askAppMode !== false,
        });
        const found = { value: toAppMode(body.data.appMode), start: toAppMode(body.data.appModeStart) ?? 'full', own: body.data.appModeOwn === true };
        setMode({ ...found, userId, tenantId, asked: body.data.appModeAsked === true });
        storeAppMode(userId, tenantId, found);
      } catch {
        // Offline or a failed request: keep what's showing.
      } finally {
        if (!cancelled) setGaveUp(`${userId}:${tenantId}`);
      }
    })();
    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [userId, tenantId, accept]);

  const update = useCallback(
    (patch: Partial<DisplayPreferences>) => {
      const value = patch.appMode;
      if (value !== undefined && userId !== null) {
        setMode((current) => ({ start: 'full', asked: false, own: false, ...(current?.userId === userId ? current : {}), userId, tenantId, value }));
        storeAppMode(userId, tenantId, { value, start: 'full', own: false });
      }
      setPreferences((current) => {
        const next = { ...current, ...patch };
        accept(next);
        return next;
      });
      void api.PUT('/api/v1/me/display-preferences', { body: patch as never }).catch(() => {
        // The browser keeps the choice; the next change retries the account.
      });
    },
    [accept, userId, tenantId],
  );

  // Theirs, and for this workspace unless they chose, which holds in all of them.
  const answered = mode !== null && mode.userId === userId && (mode.tenantId === tenantId || mode.value !== null) ? mode : null;
  // Read only once somebody is signed in, which is never so on the server.
  const found = useMemo(() => (userId === null ? null : (answered ?? storedAppMode(userId, tenantId))), [userId, tenantId, answered]);
  const waitedFor = gaveUp === `${userId}:${tenantId}`;
  const appMode = found?.value ?? null;
  const appModeStart = found?.start ?? 'full';
  // About this workspace, unlike the person's answer, which holds in all of them.
  const appModeOwn = found?.own === true && (answered === null || answered.tenantId === tenantId);
  const appModeKnown = found !== undefined || waitedFor;
  const appModeAsked = answered?.asked ?? (waitedFor ? false : null);
  const value = useMemo(
    () => ({ ...preferences, appMode, appModeStart, appModeKnown, appModeAsked, appModeOwn, update }),
    [preferences, appMode, appModeStart, appModeKnown, appModeAsked, appModeOwn, update],
  );

  return <DisplayPreferencesContextProvider value={value}>{children}</DisplayPreferencesContextProvider>;
}
