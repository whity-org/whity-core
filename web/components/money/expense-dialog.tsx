'use client';

/**
 * Writing down money spent (WHIT-1318, design section 32 §5.3, Q5): an
 * expense claim (what a member of staff paid themselves and wants back) or a
 * petty cash spend (paid from the Petty cash box). Both are lines of what was
 * bought and what was paid for it, tax included, plus the day and a note.
 * A claim waits to be paid back; a spend goes into the books at once, so the
 * dialog says which.
 */

import { useState } from 'react';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { MoneyInput } from '@whity/ui/money/money-input';
import { parseMoney } from '@whity/ui/money/currency';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';
import { accountingErrorText, idempotencyKey, isoDay, today, type ExpenseClaimRequest } from '@/lib/accounting/api';

interface Line {
  key: number;
  description: string;
  amount: string;
}

let keys = 0;
const blank = (): Line => ({ key: ++keys, description: '', amount: '' });

export function ExpenseDialog({
  kind,
  currency,
  onOpenChange,
  onSave,
}: {
  kind: 'claim' | 'petty';
  currency: string;
  onOpenChange: (open: boolean) => void;
  onSave: (body: ExpenseClaimRequest) => Promise<void>;
}) {
  const t = useTranslation('admin');
  const [date, setDate] = useState(today());
  const [lines, setLines] = useState<Line[]>([blank()]);
  const [notes, setNotes] = useState('');
  const [key] = useState(idempotencyKey);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const change = (k: number, patch: Partial<Line>) => setLines((all) => all.map((l) => (l.key === k ? { ...l, ...patch } : l)));

  const save = async () => {
    const body: ExpenseClaimRequest['lines'] = [];
    for (const [i, line] of lines.entries()) {
      const n = i + 1;
      if (line.description.trim() === '') {
        setProblem(t('money.expense.noDescription', 'Line {n}: say what it was for.', { n }));
        return;
      }
      let minor: number;
      try {
        minor = parseMoney(line.amount, currency);
      } catch {
        setProblem(t('money.expense.badAmount', 'Line {n}: the amount doesn’t look right.', { n }));
        return;
      }
      if (minor <= 0) {
        setProblem(t('money.expense.badAmount', 'Line {n}: the amount doesn’t look right.', { n }));
        return;
      }
      body.push({ description: line.description.trim(), amount_minor: minor });
    }
    setBusy(true);
    setProblem(null);
    try {
      await onSave({ date, lines: body, ...(notes.trim() ? { notes: notes.trim() } : {}), idempotency_key: key });
    } catch (e) {
      setProblem(accountingErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid={kind === 'claim' ? 'claim-dialog' : 'petty-dialog'}>
        <DialogHeader>
          <DialogTitle>{kind === 'claim' ? t('money.expense.claimTitle', 'Claim an expense') : t('money.expense.pettyTitle', 'Record a petty cash spend')}</DialogTitle>
          <DialogDescription>
            {kind === 'claim'
              ? t('money.expense.claimHint', 'What you paid yourself, tax included. It waits for an accountant to pay you back.')
              : t('money.expense.pettyHint', 'Paid from the petty cash box, tax included. It goes into the books at once.')}
          </DialogDescription>
        </DialogHeader>
        <DatePicker label={t('money.expense.date', 'Paid on')} value={date} onChange={(d) => setDate(d ? isoDay(d) : today())} />
        <ul className="space-y-3" data-testid="expense-lines">
          {lines.map((line, i) => (
            <li key={line.key} className="grid grid-cols-[minmax(0,1fr)_9rem_auto] items-end gap-3">
              <Input
                id={`expense-${line.key}-description`}
                dir="auto"
                label={t('money.expense.what', 'What for')}
                value={line.description}
                onChange={(e) => change(line.key, { description: e.target.value })}
              />
              <div className="space-y-1.5">
                <label className="text-sm font-medium" htmlFor={`expense-${line.key}-amount`}>
                  {t('money.expense.amount', 'Paid, with tax')}
                </label>
                <MoneyInput id={`expense-${line.key}-amount`} currency={currency} value={line.amount} onValueChange={(v) => change(line.key, { amount: v })} />
              </div>
              <Button
                type="button"
                variant="outline"
                size="sm"
                aria-label={t('money.form.removeLine', 'Remove line {n}', { n: i + 1 })}
                onClick={() => setLines((all) => (all.length > 1 ? all.filter((l) => l.key !== line.key) : [blank()]))}
              >
                <Icon name="delete" />
              </Button>
            </li>
          ))}
        </ul>
        <Button type="button" variant="outline" onClick={() => setLines((all) => [...all, blank()])}>
          <Icon name="plus" />
          {t('money.form.addLine', 'Add a line')}
        </Button>
        <div className="space-y-1.5">
          <label htmlFor="expense-notes" className="text-sm font-medium">
            {t('money.bounce.note', 'Note')}
          </label>
          <Textarea id="expense-notes" dir="auto" rows={2} value={notes} onChange={(e) => setNotes(e.target.value)} />
        </div>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button loading={busy} onClick={() => void save()} data-testid="expense-save">
            {kind === 'claim' ? t('money.expense.sendClaim', 'Send the claim') : t('money.expense.recordSpend', 'Record the spend')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
