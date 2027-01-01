'use client';

/**
 * /money/settings (WHIT-1318, design section 32 §7.1, §6, §11 "accounting
 * settings"): how the books work for this workspace.
 *
 * - Sales tax codes: name, rate, whether for sales or purchases. A rate never
 *   changes; a new rate is a new code. Codes can be archived, which asks what
 *   becomes of the items under them (WHIT-2334), and restored.
 * - Invoices: the usual payment terms and whether prices include tax.
 * - Stock in the books: whether stock moves post, the stock value, and the
 *   items waiting for a cost, each given one here.
 *
 * - Ways to pay (WHIT-1518), in their own component.
 *
 * Everyone who reads the books sees these; only `accounting:settings`
 * changes them, and `payments:settings` the ways to pay.
 */

import { useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { MoneyInput } from '@whity/ui/money/money-input';
import { parseMoney } from '@whity/ui/money/currency';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Switch } from '@whity/ui/switch';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { percentToBp } from '@/lib/sales/api';
import { taxCodeText } from '@/components/money/invoice-form';
import { ArchiveTaxCode } from '@/components/money/archive-tax-code';
import { WaysToPay } from '@/components/money/ways-to-pay';
import { PAYMENTS_SETTINGS } from '@/lib/payments/api';
import { useAccountingErrorText } from '@/components/money/use-accounting-error-text';
import { ACCOUNTING_READ, ACCOUNTING_SETTINGS, INVOICES_READ, PAYMENTS_READ, accountingApi, type InvoiceSettings, type TaxCode } from '@/lib/accounting/api';

export default function MoneySettingsPage() {
  const t = useTranslation('admin');
  const { has, loading: accessLoading } = useCapabilities();
  const readsTax = !accessLoading && has(INVOICES_READ);
  const readsBooks = !accessLoading && has(ACCOUNTING_READ);
  const readsPayments = !accessLoading && has(PAYMENTS_READ);

  if (!accessLoading && !readsTax && !readsBooks && !readsPayments) {
    return <NoAccess area={t('money.settings.area', 'the money settings')} permission={ACCOUNTING_READ} />;
  }
  const canChange = has(ACCOUNTING_SETTINGS);

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[{ label: t('money.title', 'Money'), href: '/money' }, { label: t('money.settings.title', 'Money settings') }]}
          />
        }
        title={t('money.settings.title', 'Money settings')}
        description={
          canChange
            ? t('money.settings.description', 'Ways to pay, sales tax codes, invoice terms and stock in the books.')
            : t('money.settings.readOnly', 'Ways to pay, sales tax codes, invoice terms and stock in the books. Only an owner of the workspace can change them.')
        }
      />
      {readsPayments && <WaysToPay canChange={has(PAYMENTS_SETTINGS)} />}
      {readsTax && <TaxCodes canChange={canChange} />}
      {readsTax && <InvoiceTerms canChange={canChange} />}
      {readsBooks && <StockInBooks canChange={canChange} />}
    </div>
  );
}

function Section({ title, hint, action, children, testId }: { title: string; hint?: string; action?: React.ReactNode; children: React.ReactNode; testId: string }) {
  return (
    <section className="space-y-4 rounded-lg border border-border p-5" data-testid={testId}>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="font-semibold">{title}</h2>
          {hint && <p className="text-sm text-muted-foreground">{hint}</p>}
        </div>
        {action}
      </div>
      {children}
    </section>
  );
}

function TaxCodes({ canChange }: { canChange: boolean }) {
  const accountingErrorText = useAccountingErrorText();
  const t = useTranslation('admin');
  const toast = useToast();
  const language = useLanguageCode();
  const codes = useFetch(() => accountingApi.allTaxCodes(), []);
  const [adding, setAdding] = useState(false);
  const [archiving, setArchiving] = useState<TaxCode | null>(null);
  const [problem, setProblem] = useState<string | null>(null);

  const toggle = async (code: TaxCode) => {
    setProblem(null);
    if (!code.archived && code.direction === 'output') {
      setArchiving(code);
      return;
    }
    try {
      await (code.archived ? accountingApi.restoreTaxCode(code.id) : accountingApi.archiveTaxCode(code.id));
      toast.addToast(code.archived ? t('money.accounts.restored', 'Restored.') : t('money.settings.taxArchived', 'Archived. Invoices that used it keep it.'), 'success');
      codes.refetch();
    } catch (e) {
      setProblem(accountingErrorText(e));
    }
  };

  return (
    <Section
      testId="tax-codes"
      title={t('money.settings.taxCodes', 'Sales tax codes')}
      hint={t('money.settings.taxHint', 'A rate never changes. For a new rate, add a new code, then archive the old one: you can move its items to the new rate as you archive it.')}
      action={
        canChange ? (
          <Button variant="outline" onClick={() => setAdding(true)} data-testid="tax-new">
            <Icon name="plus" />
            {t('money.settings.taxAdd', 'Add a tax code')}
          </Button>
        ) : undefined
      }
    >
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      <ul className="divide-y divide-border">
        {(codes.data ?? []).map((c) => (
          <li key={c.id} className="flex min-h-12 flex-wrap items-center justify-between gap-3">
            <span>
              <span className="me-2 font-mono text-sm text-muted-foreground">
                <bdi dir="ltr">{c.code}</bdi>
              </span>
              {taxCodeText(c, language)}
              <span className="ms-2 text-sm text-muted-foreground">
                {c.direction === 'output' ? t('money.settings.onSales', 'on sales') : t('money.settings.onPurchases', 'on purchases')}
              </span>
              {c.archived && (
                <Badge variant="outline" className="ms-2">
                  {t('money.accounts.archived', 'Archived')}
                </Badge>
              )}
            </span>
            {canChange && (
              <Button variant="outline" size="sm" onClick={() => void toggle(c)} data-testid={`tax-toggle-${c.code}`}>
                {c.archived ? t('money.accounts.restore', 'Restore') : t('money.accounts.archive', 'Archive')}
              </Button>
            )}
          </li>
        ))}
      </ul>
      {archiving && (
        <ArchiveTaxCode
          code={archiving}
          codes={codes.data ?? []}
          onOpenChange={() => setArchiving(null)}
          onDone={(moved) => {
            setArchiving(null);
            toast.addToast(
              moved > 0
                ? t('money.settings.taxArchivedMoved', 'Archived. Items moved to the new rate: {n}', { n: moved })
                : t('money.settings.taxArchived', 'Archived. Invoices that used it keep it.'),
              'success'
            );
            codes.refetch();
          }}
        />
      )}
      {adding && (
        <AddTaxCode
          onOpenChange={setAdding}
          onDone={() => {
            setAdding(false);
            toast.addToast(t('money.settings.taxAdded', 'Tax code added.'), 'success');
            codes.refetch();
          }}
        />
      )}
    </Section>
  );
}

function AddTaxCode({ onOpenChange, onDone }: { onOpenChange: (open: boolean) => void; onDone: () => void }) {
  const accountingErrorText = useAccountingErrorText();
  const t = useTranslation('admin');
  const [code, setCode] = useState('');
  const [nameEn, setNameEn] = useState('');
  const [nameAr, setNameAr] = useState('');
  const [rate, setRate] = useState('');
  const [direction, setDirection] = useState<'output' | 'input'>('output');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    const bp = percentToBp(rate);
    if (code.trim() === '' || (nameEn.trim() === '' && nameAr.trim() === '') || bp === null) {
      setProblem(t('money.settings.taxMissing', 'Give it a code, a name and a rate from 0 to 100.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      await accountingApi.createTaxCode({
        code: code.trim(),
        name: { ...(nameEn.trim() ? { en: nameEn.trim() } : {}), ...(nameAr.trim() ? { ar: nameAr.trim() } : {}) },
        direction,
        rate_bp: bp,
      });
      onDone();
    } catch (e) {
      setProblem(accountingErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="tax-dialog">
        <DialogHeader>
          <DialogTitle>{t('money.settings.taxAdd', 'Add a tax code')}</DialogTitle>
          <DialogDescription>{t('money.settings.taxHint', 'A rate never changes. For a new rate, add a new code, then archive the old one: you can move its items to the new rate as you archive it.')}</DialogDescription>
        </DialogHeader>
        <div className="grid gap-4 sm:grid-cols-2">
          <Input id="tax-code" dir="ltr" label={t('money.accounts.code', 'Code')} value={code} onChange={(e) => setCode(e.target.value)} />
          <Input id="tax-rate" dir="ltr" inputMode="decimal" label={t('money.settings.rate', 'Rate %')} value={rate} onChange={(e) => setRate(e.target.value)} />
          <Input id="tax-name-en" dir="ltr" lang="en" label={t('money.accounts.nameEn', 'Name in English')} value={nameEn} onChange={(e) => setNameEn(e.target.value)} />
          <Input id="tax-name-ar" dir="rtl" lang="ar" label={t('money.accounts.nameAr', 'Name in Arabic')} value={nameAr} onChange={(e) => setNameAr(e.target.value)} />
        </div>
        <div className="space-y-1.5">
          <label className="text-sm font-medium" htmlFor="tax-direction">
            {t('money.settings.usedOn', 'Used on')}
          </label>
          <Select value={direction} onValueChange={(v) => setDirection(v as 'output' | 'input')}>
            <SelectTrigger id="tax-direction" className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="output">{t('money.settings.sales', 'Sales')}</SelectItem>
              <SelectItem value="input">{t('money.settings.purchases', 'Purchases')}</SelectItem>
            </SelectContent>
          </Select>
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
          <Button loading={busy} onClick={() => void save()} data-testid="tax-save">
            {t('money.settings.taxAdd', 'Add a tax code')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function InvoiceTerms({ canChange }: { canChange: boolean }) {
  const settings = useFetch(() => accountingApi.invoiceSettings(), []);
  if (!settings.data) return null;
  return (
    <>
      <InvoiceTermsForm key={JSON.stringify(settings.data)} initial={settings.data} canChange={canChange} onSaved={settings.refetch} />
      <CustomerPricesForm key={`prices-${settings.data.customer_prices ?? ''}`} initial={settings.data} canChange={canChange} onSaved={settings.refetch} />
    </>
  );
}

type CustomerPrices = NonNullable<InvoiceSettings['customer_prices']>;

/**
 * WHIT-1535 (owner, 6 Dec 2026): how prices show to customers on the booking
 * page and in the customer area. Display only: stored prices and how an
 * invoice works out its tax stay as they are.
 */
function CustomerPricesForm({ initial, canChange, onSaved }: { initial: InvoiceSettings; canChange: boolean; onSaved: () => void }) {
  const accountingErrorText = useAccountingErrorText();
  const t = useTranslation('admin');
  const toast = useToast();
  const [mode, setMode] = useState<CustomerPrices>(initial.customer_prices ?? 'plus_tax');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const changed = mode !== (initial.customer_prices ?? 'plus_tax');

  const save = async () => {
    setBusy(true);
    setProblem(null);
    try {
      await accountingApi.updateInvoiceSettings({ customer_prices: mode });
      toast.addToast(t('money.settings.saved', 'Saved.'), 'success');
      onSaved();
    } catch (e) {
      setProblem(accountingErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  const choices: { value: CustomerPrices; label: string; example: string }[] = [
    {
      value: 'plus_tax',
      label: t('money.settings.customerPrices.plusTax', 'Prices plus tax'),
      example: t('money.settings.customerPrices.plusTaxExample', 'Customers see $28.00 plus tax, and the invoice adds the tax.'),
    },
    {
      value: 'include_tax',
      label: t('money.settings.customerPrices.includeTax', 'Prices include tax'),
      example: t('money.settings.customerPrices.includeTaxExample', 'Customers see $32.48, with the tax in it.'),
    },
  ];

  return (
    <Section
      testId="customer-prices"
      title={t('money.settings.customerPrices.title', 'How customers see prices')}
      hint={t(
        'money.settings.customerPrices.hint',
        'On the booking page and in the customer area. This changes only how prices are shown, not what is charged.'
      )}
    >
      <RadioGroup
        value={mode}
        onValueChange={(v) => setMode(v as CustomerPrices)}
        disabled={!canChange}
        aria-label={t('money.settings.customerPrices.title', 'How customers see prices')}
        className="gap-2"
      >
        {choices.map((c) => (
          <label
            key={c.value}
            htmlFor={`customer-prices-${c.value}`}
            className="flex cursor-pointer items-start gap-3 rounded-card border border-border px-4 py-3"
            data-testid={`customer-prices-${c.value}`}
          >
            <RadioGroupItem id={`customer-prices-${c.value}`} value={c.value} className="mt-1" />
            <span className="min-w-0 flex-1">
              <span className="block font-medium">{c.label}</span>
              <span className="block text-sm text-muted-foreground">{c.example}</span>
            </span>
          </label>
        ))}
      </RadioGroup>
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      {canChange && changed && (
        <div className="flex justify-end">
          <Button loading={busy} onClick={() => void save()} data-testid="customer-prices-save">
            {t('money.form.save', 'Save changes')}
          </Button>
        </div>
      )}
    </Section>
  );
}

function InvoiceTermsForm({ initial, canChange, onSaved }: { initial: InvoiceSettings; canChange: boolean; onSaved: () => void }) {
  const accountingErrorText = useAccountingErrorText();
  const t = useTranslation('admin');
  const toast = useToast();
  const [days, setDays] = useState(String(initial.invoice_payment_terms_days ?? 30));
  const [includeTax, setIncludeTax] = useState(initial.prices_include_tax ?? false);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    const n = Number(days);
    if (!Number.isInteger(n) || n < 0 || n > 365) {
      setProblem(t('money.settings.badDays', 'Payment terms are a number of days from 0 to 365.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      await accountingApi.updateInvoiceSettings({ invoice_payment_terms_days: n, prices_include_tax: includeTax });
      toast.addToast(t('money.settings.saved', 'Saved.'), 'success');
      onSaved();
    } catch (e) {
      setProblem(accountingErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Section testId="invoice-terms" title={t('money.settings.invoices', 'Invoices')}>
      <div className="grid gap-4 sm:grid-cols-[12rem_minmax(0,1fr)]">
        <Input
          id="terms-days"
          dir="ltr"
          inputMode="numeric"
          disabled={!canChange}
          label={t('money.settings.termsDays', 'Usual days to pay')}
          value={days}
          onChange={(e) => setDays(e.target.value)}
        />
        <label className="flex items-center gap-2 self-end pb-2 text-sm">
          <Checkbox disabled={!canChange} checked={includeTax} onCheckedChange={(v) => setIncludeTax(v === true)} />
          {t('money.settings.includeTax', 'New invoices’ prices include tax')}
        </label>
      </div>
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      {canChange && (
        <div className="flex justify-end">
          <Button loading={busy} onClick={() => void save()} data-testid="terms-save">
            {t('money.form.save', 'Save changes')}
          </Button>
        </div>
      )}
    </Section>
  );
}

function StockInBooks({ canChange }: { canChange: boolean }) {
  const accountingErrorText = useAccountingErrorText();
  const t = useTranslation('admin');
  const toast = useToast();
  const status = useFetch(() => accountingApi.stock(), []);
  const waiting = useFetch(() => accountingApi.stockWaiting(), []);
  const [costs, setCosts] = useState<Record<number, string>>({});
  const [busy, setBusy] = useState<string | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const s = status.data;

  const run = async (name: string, work: () => Promise<unknown>, done: string) => {
    setBusy(name);
    setProblem(null);
    try {
      await work();
      toast.addToast(done, 'success');
      status.refetch();
      waiting.refetch();
    } catch (e) {
      setProblem(accountingErrorText(e));
    } finally {
      setBusy(null);
    }
  };

  return (
    <Section
      testId="stock-in-books"
      title={t('money.settings.stock', 'Stock in the books')}
      hint={t('money.settings.stockHint', 'When it is on, buying, selling and counting stock post its value at the average cost.')}
      action={
        s ? (
          <label className="flex items-center gap-2 text-sm">
            <Switch
              checked={s.stock_in_books}
              disabled={!canChange || busy !== null}
              onCheckedChange={(on) => void run('switch', () => accountingApi.setStock(on), on ? t('money.settings.stockOn', 'Stock now posts to the books.') : t('money.settings.stockOff', 'Stock no longer posts to the books.'))}
              data-testid="stock-switch"
            />
            {s.stock_in_books ? t('money.settings.on', 'On') : t('money.settings.off', 'Off')}
          </label>
        ) : undefined
      }
    >
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      {s && s.stock_in_books && (
        <p className="text-sm">
          {t('money.settings.stockValue', 'Stock is worth')} <Money minor={s.stock_value_minor} currency={s.currency} className="font-semibold" />
        </p>
      )}
      {(waiting.data?.items ?? []).length > 0 && (
        <div className="space-y-2">
          <h3 className="text-sm font-semibold">{t('money.settings.waitingCost', 'Waiting for a cost')}</h3>
          <p className="text-sm text-muted-foreground">{t('money.settings.waitingHint', 'These items are on hand but have no cost, so their value is not in the books yet.')}</p>
          <ul className="divide-y divide-border">
            {(waiting.data?.items ?? []).map((item) => (
              <li key={item.variant_id} className="flex flex-wrap items-end justify-between gap-3 py-2">
                <span className="text-sm">{item.item_name}</span>
                {canChange && s && (
                  <span className="flex items-end gap-2">
                    <span className="w-36 space-y-1.5">
                      <label className="text-sm font-medium" htmlFor={`cost-${item.variant_id}`}>
                        {t('money.settings.costOfOne', 'Cost of one')}
                      </label>
                      <MoneyInput
                        id={`cost-${item.variant_id}`}
                        currency={s.currency}
                        value={costs[item.variant_id] ?? ''}
                        onValueChange={(v) => setCosts((c) => ({ ...c, [item.variant_id]: v }))}
                      />
                    </span>
                    <Button
                      variant="outline"
                      loading={busy === `cost-${item.variant_id}`}
                      disabled={(costs[item.variant_id] ?? '').trim() === ''}
                      onClick={() => {
                        let minor: number;
                        try {
                          minor = parseMoney(costs[item.variant_id] ?? '', s.currency);
                        } catch {
                          setProblem(t('money.pay.badAmount', 'The amount doesn’t look right.'));
                          return;
                        }
                        void run(`cost-${item.variant_id}`, () => accountingApi.stockCost({ variant_id: item.variant_id, unit_cost_minor: minor }), t('money.settings.costSaved', 'Cost saved and posted.'));
                      }}
                    >
                      {t('money.settings.giveCost', 'Give it this cost')}
                    </Button>
                  </span>
                )}
              </li>
            ))}
          </ul>
        </div>
      )}
    </Section>
  );
}
