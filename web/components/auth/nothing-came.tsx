'use client';

import { Button } from '@whity/ui/button';
import { useTranslation } from '@whity/features/i18n';

/**
 * What to do when an email we said is on its way doesn't come. The page can't
 * say whether one was sent at all: that would tell who has an account.
 */
export function NothingCame({ onAgain }: { onAgain?: () => void }) {
  const t = useTranslation('auth');
  return (
    <div className="space-y-3 text-center">
      <p className="text-sm text-muted-foreground">
        {t('nothingCame.hint', 'Nothing after a minute? Check your spam folder, then send it again.')}
      </p>
      {onAgain && (
        <Button type="button" variant="outline" className="w-full" onClick={onAgain}>
          {t('nothingCame.again', 'Send it again')}
        </Button>
      )}
    </div>
  );
}
