'use client';

/**
 * Small pieces the ledger screens share (WHIT-1318, design section 32 §4,
 * §9.5): an account's name in the reader's language with its code beside it,
 * the plain word for an account type, a debit/credit amount cell that stays
 * empty for zero, a from-to date range, and the account picker.
 */

import { DatePicker } from '@/components/ui/date-picker';
import { Money } from '@whity/ui/money/money';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { isoDay, type Account } from '@/lib/accounting/api';

/** An account's name in the reader's language, else the stored one. */
export function accountName(a: { name: string; names?: Record<string, string> }, language: string | null): string {
  return (language && a.names?.[language]) || a.name;
}

export function useAccountTypeLabel(): (type: string) => string {
  const t = useTranslation('admin');
  return (type) => {
    switch (type) {
      case 'asset':
        return t('money.accountType.asset', 'What we own');
      case 'liability':
        return t('money.accountType.liability', 'What we owe');
      case 'equity':
        return t('money.accountType.equity', 'Owners’ money');
      case 'income':
        return t('money.accountType.income', 'Income');
      default:
        return t('money.accountType.expense', 'Costs');
    }
  };
}

/** A code in mono, isolated left to right. */
export function Code({ children }: { children: string }) {
  return (
    <bdi dir="ltr" className="font-mono text-sm text-muted-foreground">
      {children}
    </bdi>
  );
}

/** A debit or credit cell: the amount, or nothing for zero. */
export function Amount({ minor, currency, strong = false }: { minor: number; currency: string; strong?: boolean }) {
  if (minor === 0) return null;
  return <Money minor={minor} currency={currency} className={strong ? 'font-semibold' : undefined} />;
}

/** The first day of this month and today, as YYYY-MM-DD. */
export function thisMonth(): { from: string; to: string } {
  const now = new Date();
  return { from: isoDay(new Date(now.getFullYear(), now.getMonth(), 1)), to: isoDay(now) };
}

export function DateRange({
  from,
  to,
  onChange,
}: {
  from: string;
  to: string;
  onChange: (range: { from: string; to: string }) => void;
}) {
  const t = useTranslation('admin');
  return (
    <div className="flex flex-wrap items-end gap-3">
      <div className="w-full sm:w-52">
        <DatePicker label={t('money.range.from', 'From')} value={from} onChange={(d) => d && onChange({ from: isoDay(d), to })} />
      </div>
      <div className="w-full sm:w-52">
        <DatePicker label={t('money.range.to', 'To')} value={to} onChange={(d) => d && onChange({ from, to: isoDay(d) })} />
      </div>
    </div>
  );
}

/** Choose an account that takes entries (not a heading, not archived). */
export function AccountPicker({
  id,
  accounts,
  value,
  onChange,
  label,
  manualOnly = false,
}: {
  id: string;
  accounts: Account[];
  value: string;
  onChange: (value: string) => void;
  label: string;
  /** Only accounts a person may post to by hand. */
  manualOnly?: boolean;
}) {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const usable = accounts.filter((a) => !a.is_group && a.archived_at === null && (!manualOnly || a.allows_manual));
  return (
    <div className="space-y-1.5">
      <label className="text-sm font-medium" htmlFor={id}>
        {label}
      </label>
      <Select value={value} onValueChange={onChange}>
        <SelectTrigger id={id} className="w-full">
          <SelectValue placeholder={t('money.transfer.choose', 'Choose an account')} />
        </SelectTrigger>
        <SelectContent>
          {usable.map((a) => (
            <SelectItem key={a.id} value={String(a.id)}>
              {a.code} · {accountName(a, language)}
            </SelectItem>
          ))}
        </SelectContent>
      </Select>
    </div>
  );
}
