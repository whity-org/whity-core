'use client';

/**
 * Before a reward (WHIT-1988): a code shows whose card it is, not who holds it.
 * Staff ask an open question and compare the answer with the name here. "Are
 * you Emad?" would give the answer away, so the title asks for the name and
 * the name is marked as the cashier's to see.
 */

import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { UserText } from '@/components/ui/user-text';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';

export function NameCheckDialog({ name, mobile, onClose, onMatch }: { name: string; mobile: string; onClose: () => void; onMatch: () => void }) {
  const t = useTranslation('admin');
  const digits = mobile.replace(/\D+/g, '');
  const end = digits.length < 6 ? '' : digits.slice(-3);

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent data-testid="loyalty-name-check">
        <DialogHeader>
          <DialogTitle>{t('loyalty.check.title', 'Ask for their name')}</DialogTitle>
          <DialogDescription>{t('loyalty.check.hint', 'Let them say it first. Don’t read it out or show them this screen.')}</DialogDescription>
        </DialogHeader>
        <div className="space-y-1 rounded-lg border border-border bg-muted px-4 py-3">
          <p className="text-sm text-muted-foreground">{t('loyalty.check.should', 'They should say')}</p>
          <p className="text-2xl font-semibold">
            <UserText>{name}</UserText>
          </p>
          {end !== '' && (
            <p className="text-muted-foreground">
              {t('loyalty.check.mobile', 'Their mobile ends in')}{' '}
              <bdi dir="ltr" className="font-mono text-foreground">
                {end}
              </bdi>
            </p>
          )}
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose} data-testid="loyalty-name-differs">
            {t('loyalty.check.no', 'It doesn’t match')}
          </Button>
          <Button onClick={onMatch} data-testid="loyalty-name-matches">
            <Icon name="check" />
            {t('loyalty.check.yes', 'It matches')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
