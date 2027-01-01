'use client';

/**
 * Archiving a sales tax code (WHIT-2334): how many items are sold under it, and
 * what becomes of them. They keep it, or move to another rate; neither is chosen
 * beforehand. Moving them takes the permission their prices do.
 */

import { useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useFetch } from '@/hooks/useFetch';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { taxCodeText } from '@/components/money/invoice-form';
import { useAccountingErrorText } from '@/components/money/use-accounting-error-text';
import { accountingApi, type TaxCode } from '@/lib/accounting/api';

export function ArchiveTaxCode({ code, codes, onOpenChange, onDone }: { code: TaxCode; codes: TaxCode[]; onOpenChange: (open: boolean) => void; onDone: (moved: number) => void }) {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const accountingErrorText = useAccountingErrorText();
  const use = useFetch(() => accountingApi.taxCodeItems(code.id), [code.id]);
  const [choice, setChoice] = useState<'leave' | 'move' | ''>('');
  const [target, setTarget] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const items = use.data?.items ?? 0;
  const mayMove = use.data?.may_move === true;
  const others = codes.filter((c) => c.direction === 'output' && !c.archived && c.category !== code.category);
  const twice = (c: TaxCode) => others.some((o) => o.id !== c.id && taxCodeText(o, language) === taxCodeText(c, language));
  const ready = use.data !== null && (items === 0 || !mayMove || choice === 'leave' || (choice === 'move' && target !== ''));

  const archive = async () => {
    setBusy(true);
    setProblem(null);
    try {
      const done = await accountingApi.archiveTaxCode(code.id, items > 0 && mayMove && choice === 'move' ? Number(target) : null);
      onDone(done.items_moved);
    } catch (e) {
      setProblem(accountingErrorText(e));
      setBusy(false);
    }
  };

  const left = use.data?.next
    ? t('money.settings.taxLeftNext', 'They then use {name}.', { name: taxCodeText(use.data.next, language) })
    : t('money.settings.taxLeft', 'They keep showing this rate, and each new quote, order or invoice asks you to choose a tax for them.');

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="tax-archive-dialog">
        <DialogHeader>
          <DialogTitle>{t('money.settings.taxArchiveTitle', 'Archive {name}?', { name: taxCodeText(code, language) })}</DialogTitle>
          <DialogDescription>{t('money.settings.taxArchiveHint', 'Nothing already saved changes. You can restore it later.')}</DialogDescription>
        </DialogHeader>
        {use.data !== null && (
          <p className="text-sm font-medium" data-testid="tax-archive-count">
            {items === 0 ? t('money.settings.taxNoItems', 'No items use this rate.') : t('money.settings.taxItems', 'Items that use this rate: {n}', { n: items })}
          </p>
        )}
        {items > 0 && mayMove && (
          <RadioGroup value={choice} onValueChange={(v) => setChoice(v as 'leave' | 'move')} aria-label={t('money.settings.taxItemsWhat', 'What happens to these items')} className="gap-2">
            <label htmlFor="tax-items-move" className="flex cursor-pointer items-start gap-3 rounded-card border border-border px-4 py-3">
              <RadioGroupItem id="tax-items-move" value="move" className="mt-1" />
              <span className="font-medium">{t('money.settings.taxMove', 'Move them to another rate')}</span>
            </label>
            <label htmlFor="tax-items-leave" className="flex cursor-pointer items-start gap-3 rounded-card border border-border px-4 py-3">
              <RadioGroupItem id="tax-items-leave" value="leave" className="mt-1" />
              <span className="min-w-0 flex-1">
                <span className="block font-medium">{t('money.settings.taxLeave', 'Leave them as they are')}</span>
                <span className="block text-sm text-muted-foreground">{left}</span>
              </span>
            </label>
          </RadioGroup>
        )}
        {items > 0 && mayMove && choice === 'move' && (
          <div className="space-y-1.5">
            <label className="text-sm font-medium" htmlFor="tax-move-to">
              {t('money.settings.taxMoveTo', 'Their new rate')}
            </label>
            <Select value={target} onValueChange={setTarget}>
              <SelectTrigger id="tax-move-to" className="w-full">
                <SelectValue placeholder={t('money.settings.taxMoveChoose', 'Choose a rate')} />
              </SelectTrigger>
              <SelectContent>
                {others.map((c) => (
                  <SelectItem key={c.id} value={String(c.id)}>
                    {taxCodeText(c, language)}
                    {twice(c) && (
                      <>
                        {' · '}
                        <bdi dir="ltr">{c.code}</bdi>
                      </>
                    )}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        )}
        {items > 0 && !mayMove && (
          <p className="text-sm text-muted-foreground" data-testid="tax-archive-who">
            {left} {t('money.settings.taxMoveWho', 'Only people who may change items and their prices can move them to another rate.')}
          </p>
        )}
        {(problem !== null || use.error !== null) && (
          <Alert variant="destructive">
            <AlertDescription>{problem ?? t('money.settings.taxCountFailed', 'The items could not be counted. Close this and try again.')}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button loading={busy} disabled={!ready} onClick={() => void archive()} data-testid="tax-archive-save">
            {t('money.accounts.archive', 'Archive')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
