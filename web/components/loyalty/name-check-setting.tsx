'use client';

/** Whether staff ask a customer their name before a reward (WHIT-1988). Saved at once; only people who manage loyalty change it. */

import { useId, useState } from 'react';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { LOYALTY_MANAGE, loyaltyApi } from '@/lib/loyalty/api';
import { useToast } from '@/lib/toast-context';
import { Switch } from '@whity/ui/switch';
import { useTranslation } from '@whity/features/i18n';
import { useLoyaltyError } from './staff-bits';

export function NameCheckSetting() {
  const t = useTranslation('admin');
  const id = useId();
  const { has } = useCapabilities();
  const { addToast } = useToast();
  const errorText = useLoyaltyError();
  const settings = useFetch(() => loyaltyApi.settings(), []);
  const [busy, setBusy] = useState(false);
  if (settings.data === null) return null;
  const on = settings.data.redeem_check !== 'off';

  const turn = async (next: boolean) => {
    setBusy(true);
    try {
      await loyaltyApi.updateSettings({ redeem_check: next ? 'name' : 'off' });
      await settings.refetchSilent();
      addToast(next ? t('loyalty.check.turnedOn', 'Staff ask for the name before a reward') : t('loyalty.check.turnedOff', 'Staff don’t ask for the name any more'), 'success');
    } catch (e) {
      addToast(errorText(e), 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="flex items-start gap-3 rounded-lg border border-border bg-card p-5" data-testid="loyalty-check-setting">
      <Switch id={id} aria-describedby={`${id}-hint`} checked={on} disabled={busy || !has(LOYALTY_MANAGE)} onCheckedChange={(next) => void turn(next)} />
      <div>
        <label htmlFor={id} className="font-medium">
          {t('loyalty.check.setting', 'Ask for the customer’s name before a reward')}
        </label>
        <p id={`${id}-hint`} className="text-sm text-muted-foreground">
          {t('loyalty.check.settingHint', 'A code shows whose card it is, not who is holding it. Adding stamps and points never needs this.')}
        </p>
      </div>
    </section>
  );
}
