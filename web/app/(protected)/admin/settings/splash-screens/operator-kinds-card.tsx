'use client';

/**
 * Which of the operator's splash screens this workspace shows, a switch for each
 * kind (docs/design/52-splash-screens.md section 3). Without a plan that lets it
 * choose, the switches are on and locked, with one line saying why. A required
 * notice has no switch.
 */
import { Card, CardContent } from '@whity/ui/card';
import { Icon } from '@whity/ui/icon';
import { Switch } from '@whity/ui/switch';
import { useTranslation } from '@whity/features/i18n';
import { SWITCH_KINDS, useSplashWords, type SplashSettings, type SwitchKind } from './splash-shared';

export function OperatorKindsCard({ settings, onChange }: { settings: SplashSettings; onChange: (kind: SwitchKind, on: boolean) => Promise<void> }) {
  const t = useTranslation('admin');
  const words = useSplashWords(false);
  const hints: Record<SwitchKind, string> = {
    new: t('splashes.show.newHint', 'New features in {product}.'),
    tips: t('splashes.show.tipsHint', 'How to do more with {product}.'),
    offers: t('splashes.show.offersHint', 'Plans, prices and events.'),
  };

  return (
    <Card>
      <CardContent className="grid gap-4">
        <div className="grid gap-1">
          <h2 className="text-base font-semibold">{t('splashes.show.title', 'Splash screens from {product}')}</h2>
          <p className="text-sm text-muted-foreground">
            {t('splashes.show.hint', 'Choose which ones your staff see after signing in. The ones you make yourself always show.')}
          </p>
        </div>
        {!settings.may_choose && (
          <p id="splash-show-locked" className="flex items-start gap-2 text-sm">
            <Icon name="lock" size={16} className="mt-0.5 shrink-0" />
            {t('splashes.show.locked', 'Choosing comes with a paid plan. On your plan all of them show.')}
          </p>
        )}
        <div className="divide-y divide-divider">
          {SWITCH_KINDS.map((kind) => (
            <label key={kind} className="flex min-h-14 items-center justify-between gap-4 py-2">
              <span className="grid gap-0.5">
                <span id={`splash-show-${kind}`} className="text-sm font-medium">
                  {words.kind(kind)}
                </span>
                <span id={`splash-show-${kind}-hint`} className="text-xs text-muted-foreground">
                  {hints[kind]}
                </span>
              </span>
              <Switch
                checked={settings.shows[kind]}
                disabled={!settings.may_choose}
                onCheckedChange={(on) => void onChange(kind, on)}
                aria-labelledby={`splash-show-${kind}`}
                aria-describedby={settings.may_choose ? `splash-show-${kind}-hint` : `splash-show-${kind}-hint splash-show-locked`}
              />
            </label>
          ))}
        </div>
        <p className="text-xs text-muted-foreground">
          {t('splashes.show.required', 'Required notices always show: security, maintenance, changed terms or a payment problem.')}
        </p>
      </CardContent>
    </Card>
  );
}
