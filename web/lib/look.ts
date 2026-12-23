'use client';

/**
 * The person's look while the operator compares two looks (WHIT-1819,
 * docs/design/55-compare-two-looks.md). `GET /api/v1/branding` says which one
 * they have; without a comparison there is none, and nothing here shows.
 */
import { useCallback, useState } from 'react';
import { useTranslation } from '@whity/features/i18n';
import { api } from '@/lib/api/client';
import { useBranding, useRefreshBranding } from '@/lib/branding-context';
import { useToast } from '@/lib/toast-context';

export interface LookSwitch {
  label: string;
  busy: boolean;
  change: () => Promise<void>;
}

/** "Try the other look", or the way back. Null when no looks are compared. */
export function useLookSwitch(): LookSwitch | null {
  const { look } = useBranding();
  const refresh = useRefreshBranding();
  const { addToast } = useToast();
  const t = useTranslation('common');
  const [busy, setBusy] = useState(false);
  const first = look?.shown === look?.given;

  const change = useCallback(async () => {
    setBusy(true);
    try {
      const { response } = await api.POST('/api/v1/me/look', { body: { to: first ? 'other' : 'first' } });
      if (!response.ok) throw new Error(String(response.status));
      await refresh();
    } catch {
      addToast(t('look.failed', 'The look didn’t change. Try again.'), 'error');
    } finally {
      setBusy(false);
    }
  }, [addToast, first, refresh, t]);

  if (!look) return null;
  return { label: first ? t('look.other', 'Try the other look') : t('look.first', 'Go back to the first look'), busy, change };
}
