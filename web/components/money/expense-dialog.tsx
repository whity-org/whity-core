'use client';

/**
 * Writing down money spent (WHIT-1318, design section 32 §5.3, Q5): an
 * expense claim (what a member of staff paid themselves and wants back) or a
 * petty cash spend (paid from the Petty cash box). Both are lines of what was
 * bought and what was paid for it, tax included, plus the day and a note.
 * A claim waits to be paid back; a spend goes into the books at once, so the
 * dialog says which.
 *
 * Each line says what tax its receipt shows (WHIT-1537): a taxi or a
 * market stall gives no tax receipt, so a line starts at no tax and the
 * person picks a rate only when the receipt has one. Before, every line
 * split out 16% reclaimable tax whatever the receipt said.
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
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useFetch } from '@/hooks/useFetch';
import { taxCodeText } from '@/components/money/invoice-form';
import { useAccountingErrorText } from '@/components/money/use-accounting-error-text';
import { accountingApi, idempotencyKey, isoDay, today, type ExpenseClaimRequest, type TaxCode } from '@/lib/accounting/api';

interface Line {
  key: number;
  description: string;
  amount: string;
  /** A tax code's id, or '' for the receipt's default (no tax). */
  taxCode: string;
}

let keys = 0;
const blank = (taxCode = ''): Line => ({ key: ++keys, description: '', amount: '', taxCode });

/**
 * The purchase code that means "no tax on this receipt": out of scope first,
 * then exempt, then zero-rated; null when the workspace has none of them.
 */
export function noTaxCode(codes: TaxCode[]): TaxCode | null {
  const free = codes.filter((c) => c.rate_bp === 0);
  for (const treatment of ['out_of_scope', 'exempt', 'zero']) {
    const found = free.find((c) => c.treatment === treatment);
    if (found) return found;
  }
  return free[0] ?? null;
}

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
  const accountingErrorText = useAccountingErrorText();
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const taxCodes = useFetch(() => accountingApi.taxCodes('input'), []);
  const codes = (taxCodes.data ?? []).filter((c) => !c.archived);
  const noTax = noTaxCode(codes);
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
      // A line left at "no tax" sends the workspace's no-tax code; with none
      // (a workspace that deleted them) the server's default applies.
      const taxCode = line.taxCode !== '' ? Number(line.taxCode) : noTax?.id;
      body.push({ description: line.description.trim(), amount_minor: minor, ...(taxCode !== undefined ? { tax_code: taxCode } : {}) });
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
        <ul className="space-y-5" data-testid="expense-lines">
          {lines.map((line, i) => (
            <li key={line.key} className="grid grid-cols-[minmax(0,1fr)_9rem] items-end gap-3">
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
              <div className="space-y-1.5">
                <label className="text-sm font-medium" htmlFor={`expense-${line.key}-tax`}>
                  {t('money.expense.tax', 'Tax on the receipt')}
                </label>
                <Select value={line.taxCode === '' ? 'none' : line.taxCode} onValueChange={(v) => change(line.key, { taxCode: v === 'none' ? '' : v })}>
                  <SelectTrigger id={`expense-${line.key}-tax`} className="w-full" data-testid="expense-tax">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="none">{t('money.expense.noTax', 'No tax')}</SelectItem>
                    {codes
                      .filter((c) => c.rate_bp > 0)
                      .map((c) => (
                        <SelectItem key={c.id} value={String(c.id)}>
                          {taxCodeText(c, language)}
                        </SelectItem>
                      ))}
                  </SelectContent>
                </Select>
              </div>
              <Button
                type="button"
                variant="outline"
                size="sm"
                className="justify-self-end"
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
