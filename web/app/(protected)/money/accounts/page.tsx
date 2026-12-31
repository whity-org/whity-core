'use client';

/**
 * /money/accounts (WHIT-1318, design section 32 §4, `TplLedger` Accounts):
 * the chart of accounts as a tree, in plain words with the codes beside them
 * and each account's balance to date (debits less credits). Headings carry
 * their children's balances. A row opens the account's statement. People who
 * manage the books' settings add accounts; the Trial balance and the Months
 * are a click away.
 */

import { useState, type CSSProperties } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { CoversNote } from '@/components/money/covers-note';
import { MoneyTabs } from '@/components/money/money-tabs';
import { Code, accountName, useAccountTypeLabel } from '@/components/money/ledger-bits';
import { phoneBody, phonePair, phonePairName, phoneTable } from '@/components/money/phone-figures';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useAccountingErrorText } from '@/components/money/use-accounting-error-text';
import { ACCOUNTING_READ, ACCOUNTING_SETTINGS, accountingApi, type Account } from '@/lib/accounting/api';

export default function AccountsPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const toast = useToast();
  const language = useLanguageCode();
  const typeLabel = useAccountTypeLabel();
  const { has, loading: accessLoading } = useCapabilities();
  const [archived, setArchived] = useState(false);
  const [adding, setAdding] = useState(false);
  const allowed = !accessLoading && has(ACCOUNTING_READ);
  const accounts = useFetch(() => (allowed ? accountingApi.accounts({ archived }) : Promise.resolve(null)), [allowed, archived]);
  const branches = useFetch(() => (allowed ? accountingApi.branches() : Promise.resolve(null)), [allowed]);
  const books = useFetch(() => (allowed ? accountingApi.books() : Promise.resolve(null)), [allowed]);

  if (!accessLoading && !has(ACCOUNTING_READ)) {
    return <NoAccess area={t('money.accounts.area', 'the accounts')} permission={ACCOUNTING_READ} />;
  }
  const currency = books.data?.base_currency ?? 'USD';

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('money.title', 'Money')}
        description={t('money.accounts.description', 'Your chart of accounts: where every amount in the books is kept, with what is in each today.')}
        action={
          <div className="flex flex-wrap gap-2">
            <Button variant="outline" asChild>
              <Link href="/money/trial-balance">{t('money.trialBalance.title', 'Trial balance')}</Link>
            </Button>
            <Button variant="outline" asChild>
              <Link href="/money/months">{t('money.months.title', 'Months')}</Link>
            </Button>
            <Button variant="outline" asChild>
              <Link href="/money/settings">{t('money.settings.title', 'Money settings')}</Link>
            </Button>
            {has(ACCOUNTING_SETTINGS) && (
              <Button onClick={() => setAdding(true)} data-testid="account-new">
                <Icon name="plus" />
                {t('money.accounts.add', 'Add an account')}
              </Button>
            )}
          </div>
        }
      />

      <MoneyTabs current="accounts" />
      {branches.data?.limited && <CoversNote covers={branches.data.list} />}

      <label className="flex items-center gap-2 text-sm">
        <Checkbox checked={archived} onCheckedChange={(v) => setArchived(v === true)} />
        {t('money.accounts.showArchived', 'Show archived accounts')}
      </label>

      {accounts.error ? (
        <LoadProblem forbidden={accounts.forbidden} message={t('money.error.accounts', 'The accounts could not be loaded.')} onRetry={accounts.refetch} area={t('money.accounts.area', 'the accounts')} />
      ) : (
        <div className="overflow-x-auto rounded-lg border border-border">
          <table className={`${phoneTable} w-full text-sm`} data-testid="chart">
            <thead className="bg-muted/50 max-sm:block">
              <tr className="max-sm:flex max-sm:justify-between">
                <th className="px-4 py-3 text-start font-medium">{t('money.accounts.account', 'Account')}</th>
                <th className="hidden px-4 py-3 text-start font-medium sm:table-cell">{t('money.accounts.type', 'Kind')}</th>
                <th className="px-4 py-3 text-end font-medium">{t('money.accounts.balance', 'Balance')}</th>
              </tr>
            </thead>
            <tbody className={`${phoneBody} divide-y divide-border`}>
              {(accounts.data ?? []).map((a) => (
                <tr
                  key={a.id}
                  className={`${phonePair} h-12 cursor-pointer hover:bg-muted/40`}
                  onClick={() => router.push(`/money/accounts/${a.id}`)}
                  data-testid={`account-${a.code}`}
                >
                  <td
                    className={`${phonePairName} max-sm:py-2 ps-[calc(1rem+var(--depth)*1.5rem)] pe-4 max-sm:ps-[calc(1rem+var(--depth)*0.75rem)]`}
                    style={{ '--depth': a.depth ?? 0 } as CSSProperties}
                  >
                    <span className="me-3">
                      <Code>{a.code}</Code>
                    </span>
                    <span className={a.is_group ? 'font-semibold' : undefined}>{accountName(a, language)}</span>
                    {a.archived_at !== null && (
                      <Badge variant="outline" className="ms-2">
                        {t('money.accounts.archived', 'Archived')}
                      </Badge>
                    )}
                  </td>
                  <td className="hidden px-4 text-muted-foreground sm:table-cell">{a.depth === 0 ? typeLabel(a.type) : ''}</td>
                  <td className="px-4 text-end max-sm:ms-auto max-sm:py-2">
                    <Money minor={a.balance_minor} currency={currency} className={a.is_group ? 'font-semibold' : undefined} />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {adding && accounts.data && (
        <AddAccountDialog
          accounts={accounts.data}
          onOpenChange={setAdding}
          onDone={(a) => {
            setAdding(false);
            toast.addToast(t('money.accounts.added', 'Account {code} added.', { code: a.code }), 'success');
            accounts.refetch();
          }}
        />
      )}
    </div>
  );
}

function AddAccountDialog({ accounts, onOpenChange, onDone }: { accounts: Account[]; onOpenChange: (open: boolean) => void; onDone: (a: Account) => void }) {
  const accountingErrorText = useAccountingErrorText();
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const [parent, setParent] = useState('');
  const [code, setCode] = useState('');
  const [nameEn, setNameEn] = useState('');
  const [nameAr, setNameAr] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const headings = accounts.filter((a) => a.is_group && a.archived_at === null);

  const save = async () => {
    if (parent === '' || code.trim() === '' || (nameEn.trim() === '' && nameAr.trim() === '')) {
      setProblem(t('money.accounts.addMissing', 'Choose where it goes, and give it a code and a name.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      onDone(
        await accountingApi.createAccount({
          parent_id: Number(parent),
          code: code.trim(),
          name: { ...(nameEn.trim() ? { en: nameEn.trim() } : {}), ...(nameAr.trim() ? { ar: nameAr.trim() } : {}) },
        })
      );
    } catch (e) {
      setProblem(accountingErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="account-dialog">
        <DialogHeader>
          <DialogTitle>{t('money.accounts.add', 'Add an account')}</DialogTitle>
          <DialogDescription>{t('money.accounts.addHint', 'It takes its kind from the heading it goes under. Codes are for your accountant; the name is what everyone reads.')}</DialogDescription>
        </DialogHeader>
        <div className="space-y-1.5">
          <label className="text-sm font-medium" htmlFor="account-parent">
            {t('money.accounts.under', 'Under')}
          </label>
          <Select value={parent} onValueChange={setParent}>
            <SelectTrigger id="account-parent" className="w-full">
              <SelectValue placeholder={t('money.accounts.chooseHeading', 'Choose a heading')} />
            </SelectTrigger>
            <SelectContent>
              {headings.map((a) => (
                <SelectItem key={a.id} value={String(a.id)}>
                  {a.code} · {accountName(a, language)}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
        <Input id="account-code" dir="ltr" label={t('money.accounts.code', 'Code')} value={code} onChange={(e) => setCode(e.target.value)} />
        <div className="grid gap-4 sm:grid-cols-2">
          <Input id="account-name-en" dir="ltr" lang="en" label={t('money.accounts.nameEn', 'Name in English')} value={nameEn} onChange={(e) => setNameEn(e.target.value)} />
          <Input id="account-name-ar" dir="rtl" lang="ar" label={t('money.accounts.nameAr', 'Name in Arabic')} value={nameAr} onChange={(e) => setNameAr(e.target.value)} />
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
          <Button loading={busy} onClick={() => void save()} data-testid="account-save">
            {t('money.accounts.add', 'Add an account')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
