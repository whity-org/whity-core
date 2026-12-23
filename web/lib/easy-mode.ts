'use client';

import { useCallback } from 'react';
import { useDisplayPreferences } from '@whity/ui/display-preferences';
import { useTranslation } from '@whity/features/i18n';
import { useToast } from '@/lib/toast-context';

/** Long enough to read the message and reach its button. */
const BACK_MESSAGE_MS = 12000;

/**
 * Whether this person uses easy mode (WHIT-1800, docs/design/53-easy-mode.md).
 * Until they choose, what their workspace starts people with (WHIT-1812): full,
 * unless it says otherwise. Never where a plugin brings its own (WHIT-1820).
 */
export function useEasyMode(): boolean {
  const { appMode, appModeStart, appModeOwn } = useDisplayPreferences();
  return appModeOwn !== true && (appMode ?? appModeStart) === 'easy';
}

/** Leaving happens at once, on the same page, with a message that offers the way back. */
export function useLeaveEasyMode(): () => void {
  const { update } = useDisplayPreferences();
  const { addToast } = useToast();
  const t = useTranslation('common');
  return useCallback(() => {
    update({ appMode: 'full' });
    addToast(t('easy.left', 'You’re in full {product} now.'), 'info', BACK_MESSAGE_MS, {
      label: t('easy.back', 'Back to easy mode'),
      onClick: () => update({ appMode: 'easy' }),
    });
  }, [update, addToast, t]);
}
