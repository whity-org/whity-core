'use client';

/**
 * The way between the normal form and the guided one (beta), always in sight at the
 * top of either (WHIT-1707). It stays put while the form scrolls.
 */

import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { useTranslation } from '@whity/features/i18n';

export function VersionSwitch({ guided, onSwitch }: { guided: boolean; onSwitch: () => void }) {
  const t = useTranslation('forms');
  const words = guided
    ? t('guided.now', 'One question at a time')
    : t('guided.offer', 'One question at a time, with big buttons. Your answers stay as they are.');

  return (
    <div
      role="region"
      aria-label={t('guided.switchLabel', 'How you fill in this form')}
      data-testid="version-switch"
      className="sticky top-2 z-20 flex items-center justify-between gap-3 rounded-xl border border-border bg-card p-3 text-sm shadow-sm"
    >
      {guided && <Badge variant="info">{t('guided.beta', 'Beta')}</Badge>}
      {/* On a phone the bar stays small, so the words are read out rather than shown. */}
      <span className="min-w-0 flex-1 text-muted-foreground max-sm:sr-only">{words}</span>
      <Button type="button" variant="outline" className="flex-none max-sm:h-12 max-sm:flex-1" onClick={onSwitch}>
        {guided ? t('guided.toNormal', 'Switch to the normal form') : t('guided.try', 'Try the guided way (beta)')}
      </Button>
    </div>
  );
}
