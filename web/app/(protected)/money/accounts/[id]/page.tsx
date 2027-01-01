'use client';

/**
 * /money/accounts/[id] (WHIT-1318, design section 32 §8, the general ledger
 * and account statement): one account's lines for a date range with a
 * running balance, what it held before the range and at its end. Each line
 * opens its entry. A long account loads more lines as asked (keyset pages).
 * People who manage the books' settings archive or restore it; an account
 * with lines is never deleted.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { UserText } from '@/components/ui/user-text';
import { CoversNote } from '@/components/money/covers-note';
import { Amount, Code, DateRange, accountName, thisMonth } from '@/components/money/ledger-bits';
import { FigureCell, phoneBody, phoneHead, phoneName, phoneRow, phoneTable } from '@/components/money/phone-figures';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useAccountingErrorText, useAccountingLoadProblem } from '@/components/money/use-accounting-error-text';
import { ACCOUNTING_READ, ACCOUNTING_SETTINGS, accountingApi, type Statement } from '@/lib/accounting/api';

type Line = Statement['lines'][number];

export default function AccountPage({ params }: { params: Promise<{ id: string }> }) {
  const accountingErrorText = useAccountingErrorText();
  const loadProblem = useAccountingLoadProblem();
  const { id } = use(params);
  const accountId = Number(id);
  const t = useTranslation('admin');
  const toast = useToast();
  const dates = useDateDisplay();
  const language = useLanguageCode();
  const { has, loading: accessLoading } = useCapabilities();
  const [range, setRange] = useState(thisMonth);
  const [more, setMore] = useState<Line[]>([]);
  const [next, setNext] = useState<Statement['next']>(null);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const allowed = !accessLoading && has(ACCOUNTING_READ);
  const account = useFetch(() => (allowed ? accountingApi.account(accountId) : Promise.resolve(null)), [allowed, accountId]);
  const statement = useFetch(async () => {
    if (!allowed) return null;
    const s = await accountingApi.accountStatement(accountId, range);
    setMore([]);
    setNext(s.next);
    return s;
  }, [allowed, accountId, range.from, range.to]);

  if (!accessLoading && !has(ACCOUNTING_READ)) {
    return <NoAccess area={t('money.accounts.area', 'the accounts')} permission={ACCOUNTING_READ} />;
  }
  const a = account.data;
  const crumbs = (
    <Breadcrumb
      linkComponent={Link}
      items={[
        { label: t('money.title', 'Money'), href: '/money' },
        { label: t('money.tab.accounts', 'Accounts'), href: '/money/accounts' },
        { label: a ? a.code : t('money.accounts.account', 'Account') },
      ]}
    />
  );
  if (account.error || statement.error) {
    return (
      <div className="space-y-6">
        <AdminHeader breadcrumb={crumbs} title={t('money.accounts.account', 'Account')} />
        <LoadProblem
          forbidden={account.forbidden || statement.forbidden}
          message={loadProblem(account.failure ?? statement.failure, t('money.error.statement', 'The account could not be loaded.'))}
          onRetry={() => {
            account.refetch();
            statement.refetch();
          }}
          area={t('money.accounts.area', 'the accounts')}
        />
      </div>
    );
  }
  if (!a) return null;

  const s = statement.data;
  const lines = s ? [...s.lines, ...more] : [];
  const closing = lines.length > 0 ? (lines[lines.length - 1]?.balance_minor ?? 0) : (s?.opening_minor ?? 0);

  const toggleArchive = async () => {
    setBusy(true);
    setProblem(null);
    try {
      if (a.archived_at === null) {
        await accountingApi.archiveAccount(a.id);
        toast.addToast(t('money.accounts.archivedToast', 'Archived. No new lines can go to it.'), 'success');
      } else {
        await accountingApi.restoreAccount(a.id);
        toast.addToast(t('money.accounts.restored', 'Restored.'), 'success');
      }
      account.refetch();
    } catch (e) {
      setProblem(accountingErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  const loadMore = async () => {
    if (!next) return;
    setBusy(true);
    try {
      const page = await accountingApi.accountStatement(accountId, { ...range, afterDate: next.after_date, afterLine: next.after_line });
      setMore((m) => [...m, ...page.lines]);
      setNext(page.next);
    } catch (e) {
      setProblem(accountingErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={crumbs}
        title={accountName(a, language)}
        description={a.code}
        action={
          has(ACCOUNTING_SETTINGS) && !a.is_seeded ? (
            <Button variant="outline" loading={busy} onClick={() => void toggleArchive()} data-testid="account-archive">
              {a.archived_at === null ? t('money.accounts.archive', 'Archive') : t('money.accounts.restore', 'Restore')}
            </Button>
          ) : undefined
        }
      />
      <CoversNote covers={s?.covers} />
      <p className="text-sm" data-testid="account-balance">
        {t('money.accounts.balanceToday', 'Balance today')}{' '}
        <Money minor={a.balance_minor} currency={s?.currency ?? 'USD'} className="text-lg font-semibold" />
      </p>

      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      <DateRange from={range.from} to={range.to} onChange={setRange} />

      {s && (
        <div className="overflow-x-auto rounded-lg border border-border">
          <table className={`w-full text-sm ${phoneTable}`} data-testid="account-statement">
            <thead className={`bg-muted/50 ${phoneHead}`}>
              <tr>
                <th className="px-4 py-3 text-start font-medium">{t('money.column.date', 'Date')}</th>
                <th className="px-4 py-3 text-start font-medium">{t('money.journal.entry', 'Entry')}</th>
                <th className="px-4 py-3 text-start font-medium">{t('money.statement.what', 'What')}</th>
                <th className="px-4 py-3 text-end font-medium">{t('money.journal.debit', 'Debit')}</th>
                <th className="px-4 py-3 text-end font-medium">{t('money.journal.credit', 'Credit')}</th>
                <th className="px-4 py-3 text-end font-medium">{t('money.statement.balance', 'Balance')}</th>
              </tr>
            </thead>
            <tbody className={`divide-y divide-border ${phoneBody}`}>
              <tr className={`h-12 text-muted-foreground ${phoneRow}`}>
                <td className={`px-4 ${phoneName}`} colSpan={5}>
                  {t('money.statement.before', 'Before {date}', { date: dates.date(s.from) ?? '' })}
                </td>
                <FigureCell label={t('money.statement.balance', 'Balance')}>
                  <Money minor={s.opening_minor} currency={s.currency} />
                </FigureCell>
              </tr>
              {lines.map((l) => (
                <tr key={l.line_id} className={`h-12 ${phoneRow}`}>
                  <td className="px-4 max-sm:px-0">{dates.date(l.date) ?? ''}</td>
                  <td className="px-4 max-sm:px-0">
                    <Link href={`/money/journal/${l.entry_id}`} className="text-link hover:underline">
                      <Code>{l.number}</Code>
                    </Link>
                  </td>
                  <td className={`px-4 ${phoneName}`}>
                    <UserText>{l.description || l.memo || ''}</UserText>
                  </td>
                  <FigureCell label={t('money.journal.debit', 'Debit')} empty={l.debit_minor === 0}>
                    <Amount minor={l.debit_minor} currency={s.currency} />
                  </FigureCell>
                  <FigureCell label={t('money.journal.credit', 'Credit')} empty={l.credit_minor === 0}>
                    <Amount minor={l.credit_minor} currency={s.currency} />
                  </FigureCell>
                  <FigureCell label={t('money.statement.balance', 'Balance')}>
                    <Money minor={l.balance_minor} currency={s.currency} />
                  </FigureCell>
                </tr>
              ))}
              {lines.length === 0 && (
                <tr className={`h-12 ${phoneRow}`}>
                  <td className="px-4 text-muted-foreground max-sm:px-0" colSpan={6}>
                    {t('money.statement.none', 'Nothing in these dates.')}
                  </td>
                </tr>
              )}
              <tr className={`h-12 font-semibold ${phoneRow}`}>
                <td className={`px-4 ${phoneName}`} colSpan={5}>
                  {next ? t('money.statement.soFar', 'So far') : t('money.statement.at', 'At {date}', { date: dates.date(s.to) ?? '' })}
                </td>
                <FigureCell label={t('money.statement.balance', 'Balance')}>
                  <Money minor={next ? closing : s.closing_minor} currency={s.currency} />
                </FigureCell>
              </tr>
            </tbody>
          </table>
        </div>
      )}
      {next && (
        <Button variant="outline" loading={busy} onClick={() => void loadMore()} data-testid="statement-more">
          {t('money.statement.more', 'Show more lines')}
        </Button>
      )}
    </div>
  );
}
