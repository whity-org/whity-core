'use client';

/**
 * Writing a manual entry (WHIT-1318, design section 32 §5.1, `TplLedger` "a
 * journal entry"): the day, a note, and lines of account, note, debit and
 * credit, debit first at the start side in both languages (§9.5). The foot
 * says Balanced, or how far out it is, as you type. Saved as a draft that
 * posts nothing; posting is its own step on the draft, for someone with
 * `accounting:post`, and goes through the manual entry route when the
 * workspace has one.
 */

import { useState } from 'react';
import { DatePicker } from '@/components/ui/date-picker';
import { Input } from '@/components/ui/input';
import { AccountPicker } from '@/components/money/ledger-bits';
import { useFetch } from '@/hooks/useFetch';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { MoneyInput } from '@whity/ui/money/money-input';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { useTranslation } from '@whity/features/i18n';
import { useAccountingErrorText } from '@/components/money/use-accounting-error-text';
import { accountingApi, isoDay, today, type ManualEntry, type ManualEntryRequest } from '@/lib/accounting/api';

interface Line {
  key: number;
  account: string;
  description: string;
  debit: string;
  credit: string;
}

let keys = 0;
const blank = (): Line => ({ key: ++keys, account: '', description: '', debit: '', credit: '' });

function minorOf(text: string, currency: string): number | null {
  if (text.trim() === '') return 0;
  try {
    return parseMoney(text, currency);
  } catch {
    return null;
  }
}

export function ManualEntryForm({
  entry,
  currency,
  saveLabel,
  saveVariant = 'default',
  onSave,
  onCancel,
}: {
  entry?: ManualEntry;
  currency: string;
  saveLabel: string;
  /** Outline where the page's main button is something else (Post on a draft). */
  saveVariant?: 'default' | 'outline';
  onSave: (body: ManualEntryRequest) => Promise<void>;
  onCancel: () => void;
}) {
  const accountingErrorText = useAccountingErrorText();
  const t = useTranslation('admin');
  const accounts = useFetch(() => accountingApi.accounts(), []);
  const [date, setDate] = useState(entry?.date ?? today());
  const [memo, setMemo] = useState(entry?.memo ?? '');
  const [lines, setLines] = useState<Line[]>(() =>
    entry?.lines && entry.lines.length > 0
      ? entry.lines.map((l) => ({
          key: ++keys,
          account: String(l.account_id),
          description: l.description,
          debit: l.debit_minor ? toDecimalString(l.debit_minor, currency) : '',
          credit: l.credit_minor ? toDecimalString(l.credit_minor, currency) : '',
        }))
      : [blank(), blank()]
  );
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const change = (k: number, patch: Partial<Line>) => setLines((all) => all.map((l) => (l.key === k ? { ...l, ...patch } : l)));
  const debit = lines.reduce((sum, l) => sum + (minorOf(l.debit, currency) ?? 0), 0);
  const credit = lines.reduce((sum, l) => sum + (minorOf(l.credit, currency) ?? 0), 0);
  const out = debit - credit;

  const save = async () => {
    const body: ManualEntryRequest['lines'] = [];
    for (const [i, l] of lines.entries()) {
      const n = i + 1;
      const d = minorOf(l.debit, currency);
      const c = minorOf(l.credit, currency);
      if (l.account === '' && !d && !c) continue;
      if (l.account === '') {
        setProblem(t('money.entry.noAccount', 'Line {n}: choose the account.', { n }));
        return;
      }
      if (d === null || c === null || (d > 0 && c > 0) || (d === 0 && c === 0)) {
        setProblem(t('money.entry.oneSide', 'Line {n}: an amount on the debit side or the credit side, not both.', { n }));
        return;
      }
      body.push({
        account_id: Number(l.account),
        ...(d > 0 ? { debit: toDecimalString(d, currency) } : { credit: toDecimalString(c, currency) }),
        ...(l.description.trim() ? { description: l.description.trim() } : {}),
      });
    }
    if (body.length < 2) {
      setProblem(t('money.entry.twoLines', 'An entry has at least two lines.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      await onSave({ date, memo: memo.trim(), lines: body });
    } catch (e) {
      setProblem(accountingErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <form
      className="space-y-6"
      data-testid="entry-form"
      onSubmit={(e) => {
        e.preventDefault();
        void save();
      }}
    >
      <section className="grid gap-4 rounded-lg border border-border p-5 sm:grid-cols-[14rem_minmax(0,1fr)]">
        <DatePicker label={t('money.column.date', 'Date')} value={date} onChange={(d) => setDate(d ? isoDay(d) : today())} />
        <Input id="entry-memo" dir="auto" label={t('money.journal.memo', 'What it is for')} value={memo} onChange={(e) => setMemo(e.target.value)} />
      </section>

      <section className="space-y-3 rounded-lg border border-border p-5">
        <ul className="space-y-3" data-testid="entry-form-lines">
          {lines.map((l, i) => (
            <li key={l.key} className="grid grid-cols-2 items-end gap-3 rounded-md border border-border p-3 lg:grid-cols-[minmax(0,16rem)_minmax(0,1fr)_9rem_9rem_auto]">
              <div className="col-span-full lg:col-span-1">
                <AccountPicker
                  id={`entry-${l.key}-account`}
                  accounts={accounts.data ?? []}
                  value={l.account}
                  onChange={(v) => change(l.key, { account: v })}
                  label={t('money.accounts.account', 'Account')}
                  manualOnly
                />
              </div>
              <div className="col-span-full lg:col-span-1">
                <Input id={`entry-${l.key}-note`} dir="auto" label={t('money.journal.note', 'Note')} value={l.description} onChange={(e) => change(l.key, { description: e.target.value })} />
              </div>
              <div className="space-y-1.5">
                <label className="text-sm font-medium" htmlFor={`entry-${l.key}-debit`}>
                  {t('money.journal.debit', 'Debit')}
                </label>
                <MoneyInput id={`entry-${l.key}-debit`} currency={currency} value={l.debit} onValueChange={(v) => change(l.key, { debit: v })} />
              </div>
              <div className="space-y-1.5">
                <label className="text-sm font-medium" htmlFor={`entry-${l.key}-credit`}>
                  {t('money.journal.credit', 'Credit')}
                </label>
                <MoneyInput id={`entry-${l.key}-credit`} currency={currency} value={l.credit} onValueChange={(v) => change(l.key, { credit: v })} />
              </div>
              <Button
                type="button"
                variant="outline"
                size="sm"
                aria-label={t('money.form.removeLine', 'Remove line {n}', { n: i + 1 })}
                onClick={() => setLines((all) => (all.length > 2 ? all.filter((x) => x.key !== l.key) : all))}
              >
                <Icon name="delete" />
              </Button>
            </li>
          ))}
        </ul>
        <div className="flex flex-wrap items-center justify-between gap-3">
          <Button type="button" variant="outline" onClick={() => setLines((all) => [...all, blank()])}>
            <Icon name="plus" />
            {t('money.form.addLine', 'Add a line')}
          </Button>
          <p className="text-sm" data-testid="entry-balance">
            {out === 0 && debit > 0 ? (
              <span className="font-semibold">{t('money.journal.balanced', 'Balanced')}</span>
            ) : (
              <span className="text-destructive">
                {t('money.entry.outBy', 'Out by')} <Money minor={Math.abs(out)} currency={currency} />
              </span>
            )}
            <span className="ms-3 text-muted-foreground">
              <Money minor={debit} currency={currency} /> / <Money minor={credit} currency={currency} />
            </span>
          </p>
        </div>
      </section>

      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      <div className="flex justify-end gap-2">
        <Button type="button" variant="outline" onClick={onCancel} disabled={busy}>
          {t('action.cancel', 'Cancel')}
        </Button>
        <Button type="submit" variant={saveVariant} loading={busy} data-testid="entry-save">
          {saveLabel}
        </Button>
      </div>
    </form>
  );
}
