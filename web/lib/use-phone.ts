'use client';

import { useSyncExternalStore } from 'react';

/** Under 640px, the same break as the shell's tab bar. */
const PHONE = '(max-width: 639.98px)';
const query = () => (typeof window.matchMedia === 'function' ? window.matchMedia(PHONE) : null);

function subscribe(changed: () => void): () => void {
  const mq = query();
  mq?.addEventListener?.('change', changed);
  return () => mq?.removeEventListener?.('change', changed);
}

/** Whether the page is as narrow as a phone. */
export function usePhone(): boolean {
  return useSyncExternalStore(subscribe, () => query()?.matches ?? false, () => false);
}
