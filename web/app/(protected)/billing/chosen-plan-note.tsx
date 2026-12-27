'use client';

import { useRef } from 'react';
import { useRouter } from 'next/navigation';
import { Button } from '@whity/ui/button';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { useTranslation } from '@whity/features/i18n';
import { useHomePath } from '@/lib/branding-context';
import { demoEntry } from '@/lib/demo-setup';
import { templatePickerPath } from '@/lib/workspace-template';

/**
 * Above the plans, for somebody who picked one on the website before signing
 * up (WHIT-1983): what they picked, that nothing was charged, and the way on
 * without it, which is where the sign-up would have gone.
 */
export function ChosenPlanNote({ plan, current }: { plan: string; current: string | null }) {
  const t = useTranslation('admin');
  const router = useRouter();
  const homePath = useHomePath();
  const leaving = useRef(false);

  const goOn = async () => {
    if (leaving.current) return;
    leaving.current = true;
    router.push((await demoEntry()).path ?? (await templatePickerPath()) ?? homePath);
  };

  return (
    <Alert data-testid="chosen-plan">
      <AlertDescription className="flex flex-wrap items-center justify-between gap-3">
        <span>{t('billing.plans.picked.note', 'You picked {plan}. Nothing is charged until you choose it here and pay.', { plan })}</span>
        <Button variant="outline" onClick={() => void goOn()} data-testid="chosen-plan-stay">
          {current !== null
            ? t('billing.plans.picked.stay', 'Stay on {plan}', { plan: current })
            : t('billing.plans.picked.notNow', 'Not now')}
        </Button>
      </AlertDescription>
    </Alert>
  );
}
