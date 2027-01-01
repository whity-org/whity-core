'use client';

/**
 * /sales/settings/rates/[catalogId] (WHIT-1485, design section 44 §7, PQ.11,
 * PQ.12): a catalog's hourly rate worked out from the books' costs and the
 * time people logged, every step shown, and approved by a person. A rate the
 * monthly look suggests waits here too. It shows salary totals, so it needs
 * the books as well as `proposals:rates`.
 *
 * The server does the sums. Ticks, the margin and the step are saved as they
 * change; the months and an estimate belong to this visit until approved.
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { SalesSettingsNav } from '@/components/proposals/bits';
import { EstimateText, PeopleHours, RateMade, RateMadeDialog, RateStepsList, useMonthText, usePeriodText } from '@/components/proposals/rate-made';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { ACCOUNTING_READ } from '@/lib/accounting/api';
import { hoursText, parsePercent, percentText, proposalsApi, westernDigits, type ProposalCatalog } from '@/lib/proposals/api';
import { PROPOSALS_RATES, proposalDocumentsApi, type ProposalRate, type ProposalRateWorking, type TypedEstimate, type WorkingQuery } from '@/lib/proposals/documents';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@whity/ui/collapsible';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { Money } from '@whity/ui/money/money';
import { MoneyInput } from '@whity/ui/money/money-input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from '@/components/proposals/use-proposals-refusal';

/** The server takes at most this many months together. */
const MAX_MONTHS = 24;
const MONTHS_BACK = 36;

/** "2026-06" moved by some months. */
function addMonths(month: string, by: number): string {
  const at = Number(month.slice(0, 4)) * 12 + Number(month.slice(5, 7)) - 1 + by;
  return `${Math.floor(at / 12)}-${String((at % 12) + 1).padStart(2, '0')}`;
}

/** The months ending with `last`, newest first. */
function monthsTo(last: string, count: number): string[] {
  return Array.from({ length: count }, (_, i) => addMonths(last, -i));
}

export default function HourlyRatePage({ params }: { params: Promise<{ catalogId: string }> }) {
  const { catalogId } = use(params);
  const id = Number(catalogId);
  const t = useTranslation('admin');
  const { has, loading: accessLoading } = useCapabilities();
  const area = t('proposals.rate.area', 'how the hourly rate is made');

  if (accessLoading) return <div className="h-48 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  if (!has(PROPOSALS_RATES)) return <NoAccess area={area} permission={PROPOSALS_RATES} />;
  // The working shows salary totals.
  if (!has(ACCOUNTING_READ)) return <NoAccess area={area} permission={ACCOUNTING_READ} />;
  return <HourlyRate key={id} id={id} />;
}

function HourlyRate({ id }: { id: number }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const toast = useToast();
  const loaded = useFetch(async () => ({ catalog: await proposalsApi.catalog(id), rates: await proposalDocumentsApi.rates(id) }), [id]);
  const [query, setQuery] = useState<WorkingQuery>({});
  const working = useFetch(() => proposalDocumentsApi.working(id, query), [id, query]);

  if (loaded.error) {
    return (
      <LoadProblem
        forbidden={loaded.forbidden}
        message={t('proposals.rate.error', 'The hourly rate could not be loaded.')}
        onRetry={loaded.refetch}
        area={t('proposals.rate.area', 'how the hourly rate is made')}
      />
    );
  }
  if (loaded.data === null) return <div className="h-48 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  const { catalog, rates } = loaded.data;
  const catalogName = name(catalog.names as Record<string, string>, catalog.name);
  const approved = () => {
    toast.addToast(t('proposals.rate.saved', 'Approved. New proposals use it.'), 'success');
    void loaded.refetchSilent();
  };

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: t('sales.settings.catalog', 'Proposal catalog'), href: '/sales/settings/catalog' },
              { label: catalogName, href: `/sales/settings/catalog/${id}` },
              { label: t('proposals.rate.title', 'Hourly rate') },
            ]}
          />
        }
        title={t('proposals.rate.title', 'Hourly rate')}
        description={t('proposals.rate.pageHint', 'What an hour must cost the customer, from what the work costs you and the time people logged.')}
      />
      <SalesTabs current="settings" />
      <SalesSettingsNav current="catalog" />

      {rates.proposed && <SuggestedRate rate={rates.proposed} current={rates.current} onApproved={approved} onDismissed={loaded.refetchSilent} />}

      {working.error && working.data === null ? (
        <LoadProblem
          forbidden={working.forbidden}
          message={t('proposals.rate.workingError', 'The rate could not be worked out.')}
          onRetry={working.refetch}
          area={t('proposals.rate.area', 'how the hourly rate is made')}
        />
      ) : working.data === null ? (
        <div className="h-48 animate-pulse rounded-lg bg-muted" aria-busy="true" />
      ) : (
        <Working
          catalog={catalog}
          current={rates.current}
          working={working.data}
          query={query}
          stale={working.loading || working.error !== null}
          problem={working.error}
          setQuery={setQuery}
          reload={working.refetchSilent}
          onApproved={approved}
        />
      )}

      <EarlierRates rates={rates.history} current={rates.current} />
    </div>
  );
}

/** What the monthly look found: dashed until a person decides. */
function SuggestedRate({ rate, current, onApproved, onDismissed }: { rate: ProposalRate; current: ProposalRate | null; onApproved: () => void; onDismissed: () => Promise<unknown> }) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const toast = useToast();
  const period = usePeriodText();
  const [busy, setBusy] = useState<'approve' | 'dismiss' | null>(null);
  const [problem, setProblem] = useState<string | null>(null);

  const decide = async (what: 'approve' | 'dismiss', work: () => Promise<unknown>) => {
    setBusy(what);
    setProblem(null);
    try {
      await work();
    } catch (e) {
      setProblem(proposalsErrorText(e));
    } finally {
      setBusy(null);
    }
  };

  return (
    <section className="space-y-4 rounded-lg border border-dashed border-input p-5" data-testid="suggested-rate">
      <div className="flex flex-wrap items-start justify-between gap-4">
        <div className="min-w-0">
          <h2 className="text-lg font-semibold">{t('proposals.rate.suggested', 'A new rate is suggested')}</h2>
          <p className="mt-1 text-xl font-semibold">
            <Money minor={rate.rate_minor} currency={rate.currency} />
          </p>
          <p className="text-sm text-muted-foreground">
            {rate.period_from !== null && rate.period_to !== null && t('proposals.rate.suggestedFrom', 'From the costs and hours of {period}.', { period: period(rate.period_from, rate.period_to) })}
            {current !== null && (
              <>
                {' '}
                {t('proposals.rate.now', 'In use now:')} <Money minor={current.rate_minor} currency={current.currency} />
              </>
            )}
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Button
            variant="outline"
            loading={busy === 'dismiss'}
            disabled={busy !== null}
            data-testid="suggested-rate-dismiss"
            onClick={() =>
              void decide('dismiss', async () => {
                await proposalDocumentsApi.dismissSuggestedRate(rate.id);
                toast.addToast(t('proposals.rate.dismissed', 'Turned down. The rate stays as it is.'), 'success');
                await onDismissed();
              })
            }
          >
            {t('proposals.rate.turnDown', 'Turn it down')}
          </Button>
          <Button
            variant="outline"
            loading={busy === 'approve'}
            disabled={busy !== null}
            data-testid="suggested-rate-approve"
            onClick={() =>
              void decide('approve', async () => {
                await proposalDocumentsApi.approveSuggestedRate(rate.id);
                onApproved();
              })
            }
          >
            {t('proposals.rate.approve', 'Approve this rate')}
          </Button>
        </div>
      </div>
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      <Collapsible>
        <CollapsibleTrigger asChild>
          <Button variant="ghost" size="sm">
            {t('proposals.rate.made', 'How it was made')}
          </Button>
        </CollapsibleTrigger>
        <CollapsibleContent className="max-w-lg pt-3">
          <RateMade rate={rate} />
        </CollapsibleContent>
      </Collapsible>
    </section>
  );
}

function Working({
  catalog,
  current,
  working,
  query,
  stale,
  problem: loadProblem,
  setQuery,
  reload,
  onApproved,
}: {
  catalog: ProposalCatalog;
  current: ProposalRate | null;
  working: ProposalRateWorking;
  query: WorkingQuery;
  /** The figures are being worked out again, or couldn't be. */
  stale: boolean;
  problem: string | null;
  setQuery: (query: WorkingQuery) => void;
  reload: () => Promise<unknown>;
  onApproved: () => void;
}) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const name = useLocalName();
  const month = useMonthText();
  const { currency } = catalog;
  const from = working.period_from.slice(0, 7);
  const to = working.period_to.slice(0, 7);
  const [lastMonth] = useState(() => addMonths(new Date().toISOString().slice(0, 7), -1));
  const [margin, setMargin] = useState(percentText(working.margin_bp));
  const [step, setStep] = useState(toDecimalString(working.step_minor, currency));
  const [note, setNote] = useState('');
  const [estimating, setEstimating] = useState(false);
  const [busy, setBusy] = useState(false);
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async (change: Parameters<typeof proposalDocumentsApi.saveRateSetup>[1]) => {
    setSaving(true);
    setProblem(null);
    try {
      await proposalDocumentsApi.saveRateSetup(catalog.id, change);
      await reload();
    } catch (e) {
      setProblem(proposalsErrorText(e));
    } finally {
      setSaving(false);
    }
  };

  const typedMargin = parsePercent(margin);
  const marginProblem = typedMargin !== null && (Number.isNaN(typedMargin) || typedMargin > 9500);
  const saveMargin = () => {
    if (typedMargin !== null && !marginProblem && typedMargin !== working.margin_bp) void save({ margin_bp: typedMargin });
  };
  const typedStep = (() => {
    try {
      return parseMoney(step, currency);
    } catch {
      return null;
    }
  })();
  const stepProblem = typedStep === null || typedStep <= 0;
  const saveStep = () => {
    if (!stepProblem && typedStep !== working.step_minor) void save({ step_minor: typedStep });
  };
  // What is typed isn't in the figures until it is saved.
  const unsaved = typedMargin !== working.margin_bp || typedStep !== working.step_minor;

  const approve = async () => {
    if (working.rate_minor === null) return;
    setBusy(true);
    setProblem(null);
    try {
      await proposalDocumentsApi.approveWorking(catalog.id, { rate_minor: working.rate_minor, from, to, ...(query.estimate ? { estimate: query.estimate } : {}), note: note.trim() });
      setNote('');
      onApproved();
    } catch (e) {
      setProblem(proposalsErrorText(e));
      // The costs or hours may have moved: show them as they are now.
      void reload();
    } finally {
      setBusy(false);
    }
  };

  const missing: Record<ProposalRateWorking['problems'][number], string> = {
    other_currency: t('proposals.rate.problem.currency', 'Your books are in {books} and this catalog is in {catalog}, so the costs can’t be used. Type the rate on the catalog’s page.', { books: working.books_currency, catalog: currency }),
    no_costs: t('proposals.rate.problem.costs', 'No costs are counted for these months. Choose other months, or tick the accounts that are part of the work.'),
    no_hours: t('proposals.rate.problem.hours', 'No billable time was logged in these months. Estimate the hours instead.'),
    no_margin: t('proposals.rate.problem.margin', 'Type the margin you want.'),
  };

  return (
    <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]">
      <div className="min-w-0 space-y-6">
        <section className="space-y-3 rounded-lg border border-border p-5">
          <div>
            <h2 className="text-lg font-semibold">{t('proposals.rate.months', 'Months')}</h2>
            <p className="text-sm text-muted-foreground">{t('proposals.rate.monthsHint', 'Only months that have ended, so all their costs and hours are in.')}</p>
          </div>
          <div className="flex flex-wrap gap-4">
            <MonthSelect
              id="rate-from"
              label={t('proposals.rate.from', 'From')}
              value={from}
              months={monthsTo(to, MAX_MONTHS)}
              text={month}
              onChange={(value) => setQuery({ ...query, from: value, to })}
            />
            <MonthSelect
              id="rate-to"
              label={t('proposals.rate.to', 'To')}
              value={to}
              months={monthsTo(lastMonth, MONTHS_BACK)}
              text={month}
              onChange={(value) => {
                const earliest = addMonths(value, 1 - MAX_MONTHS);
                setQuery({ ...query, from: from > value ? value : from < earliest ? earliest : from, to: value });
              }}
            />
          </div>
        </section>

        <section className="space-y-3 rounded-lg border border-border p-5" data-testid="rate-costs">
          <div>
            <h2 className="text-lg font-semibold">{t('proposals.rate.costsTitle', 'Costs')}</h2>
            <p className="text-sm text-muted-foreground">
              {t('proposals.rate.costsHint', 'From your books. Untick what customers pay for on its own, such as hosting you charge on. Your choice is kept.')}
            </p>
          </div>
          {working.accounts.length === 0 ? (
            <p className="text-sm">{t('proposals.rate.noCosts', 'The books have no costs in these months.')}</p>
          ) : (
            <ul className="divide-y divide-border">
              {working.accounts.map((account) => (
                <li key={account.account_id}>
                  <label htmlFor={`rate-account-${account.account_id}`} className="flex min-h-12 cursor-pointer items-center justify-between gap-4 py-2">
                    <span className="flex min-w-0 items-center gap-3">
                      <Checkbox
                        id={`rate-account-${account.account_id}`}
                        checked={account.included}
                        disabled={saving}
                        onCheckedChange={(checked) => void save({ accounts: { [String(account.account_id)]: checked === true } })}
                      />
                      <span className="min-w-0">
                        <UserText>{name(account.names as Record<string, string>, account.name)}</UserText>
                        {account.kind === 'cost_of_sales' && <span className="block text-sm text-muted-foreground">{t('proposals.rate.costOfSales', 'Cost of sales')}</span>}
                      </span>
                    </span>
                    <span className={account.included ? undefined : 'text-muted-foreground'}>
                      <Money minor={account.amount_minor} currency={working.books_currency} />
                    </span>
                  </label>
                </li>
              ))}
            </ul>
          )}
        </section>

        <section className="space-y-3 rounded-lg border border-border p-5" data-testid="rate-hours">
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div>
              <h2 className="text-lg font-semibold">{t('proposals.rate.hours', 'Billable hours')}</h2>
              <p className="text-sm text-muted-foreground">
                {working.estimate === null ? t('proposals.rate.hoursHint', 'What people logged to customers’ work.') : t('proposals.rate.estimatedHint', 'An estimate you typed, used instead of the logged time.')}
              </p>
            </div>
            {!estimating &&
              (working.estimate === null ? (
                <Button variant="outline" size="sm" onClick={() => setEstimating(true)} data-testid="rate-estimate">
                  {t('proposals.rate.estimateInstead', 'Estimate instead')}
                </Button>
              ) : (
                <Button variant="outline" size="sm" onClick={() => setQuery({ ...query, estimate: null })} data-testid="rate-use-logged">
                  {t('proposals.rate.useLogged', 'Use the logged time')}
                </Button>
              ))}
          </div>
          {working.few_hours && (
            <Alert data-testid="rate-few-hours">
              <AlertDescription>
                {t('proposals.rate.fewHours', 'Only {hours} billable hours were logged, under 100. The rate can come out far too high, so an estimate may be fairer.', { hours: hoursText(working.logged_minutes) })}
              </AlertDescription>
            </Alert>
          )}
          {estimating ? (
            <EstimateForm
              months={monthsTo(to, MAX_MONTHS).indexOf(from) + 1}
              onCancel={() => setEstimating(false)}
              onUse={(estimate) => {
                setEstimating(false);
                setQuery({ ...query, from, to, estimate });
              }}
            />
          ) : working.estimate !== null ? (
            <p className="text-sm">
              <EstimateText estimate={working.estimate} />
            </p>
          ) : (
            <PeopleHours people={working.people} />
          )}
        </section>
      </div>

      <aside className="space-y-4 rounded-lg border border-border p-5 lg:sticky lg:top-20" data-testid="rate-result">
        <h2 className="text-lg font-semibold">{t('proposals.rate.result', 'The rate')}</h2>
        <div className="space-y-1.5">
          <Input
            id="rate-margin"
            label={t('proposals.rate.margin', 'Margin, %')}
            dir="ltr"
            inputMode="decimal"
            value={margin}
            onChange={(e) => setMargin(e.target.value)}
            onBlur={saveMargin}
            onKeyDown={(e) => e.key === 'Enter' && saveMargin()}
          />
          <p className="text-sm text-muted-foreground">
            {marginProblem
              ? t('proposals.rate.marginInvalid', 'Type a margin from 0 to 95.')
              : working.margin_bp !== null && working.markup_bp !== null && typedMargin === working.margin_bp
                ? t('proposals.rate.markup', 'The share of the price that is profit. {margin}% of the price is {markup}% on top of the cost.', {
                    margin: percentText(working.margin_bp),
                    markup: (working.markup_bp / 100).toFixed(1).replace(/\.0$/, ''),
                  })
                : t('proposals.rate.marginHint', 'The share of the price that is profit.')}
          </p>
        </div>
        <div className="flex flex-col gap-1">
          <label htmlFor="rate-step" className="text-xs font-semibold text-foreground">
            {t('proposals.rate.step', 'Round up to the next')}
          </label>
          <MoneyInput id="rate-step" currency={currency} value={step} onValueChange={setStep} onBlur={saveStep} onKeyDown={(e) => e.key === 'Enter' && saveStep()} />
          {stepProblem && <p className="text-sm text-destructive-text">{t('proposals.rate.stepInvalid', 'Type an amount above 0.')}</p>}
        </div>

        <div className={stale || saving ? 'opacity-60' : undefined} aria-busy={stale || saving}>
          <RateStepsList steps={working} currency={currency} />
        </div>

        {working.problems.length > 0 && (
          <Alert data-testid="rate-missing">
            <AlertDescription>
              <ul className="space-y-1">
                {working.problems.map((code) => (
                  <li key={code}>{missing[code]}</li>
                ))}
              </ul>
            </AlertDescription>
          </Alert>
        )}
        {(problem ?? loadProblem) !== null && (
          <Alert variant="destructive">
            <AlertDescription>{problem ?? loadProblem}</AlertDescription>
          </Alert>
        )}
        {working.rate_minor !== null && (
          <>
            <Input id="rate-why" dir="auto" maxLength={500} label={t('proposals.rate.why', 'A note, if it helps')} value={note} onChange={(e) => setNote(e.target.value)} />
            <p className="text-sm text-muted-foreground">
              {working.estimate === null
                ? t('proposals.rate.locks', 'Approving it locks the time logged in these months. Proposals already sent keep their rate.')
                : t('proposals.rate.keeps', 'Proposals already sent keep their rate. It is marked as estimated.')}
            </p>
            <Button className="w-full" loading={busy} disabled={stale || saving || unsaved} onClick={() => void approve()} data-testid="rate-approve">
              {t('proposals.rate.approve', 'Approve this rate')}
            </Button>
          </>
        )}
        {current !== null && (
          <p className="text-sm text-muted-foreground" data-testid="rate-now">
            {t('proposals.rate.now', 'In use now:')} <Money minor={current.rate_minor} currency={current.currency} />
          </p>
        )}
      </aside>
    </div>
  );
}

function MonthSelect({ id, label, value, months, text, onChange }: { id: string; label: string; value: string; months: string[]; text: (month: string) => string; onChange: (month: string) => void }) {
  return (
    <div className="w-52 flex flex-col gap-1">
      <label htmlFor={id} className="text-xs font-semibold text-foreground">
        {label}
      </label>
      <Select value={value} onValueChange={onChange}>
        <SelectTrigger id={id} className="w-full">
          <SelectValue />
        </SelectTrigger>
        <SelectContent>
          {(months.includes(value) ? months : [...months, value]).map((m) => (
            <SelectItem key={m} value={m}>
              {text(m)}
            </SelectItem>
          ))}
        </SelectContent>
      </Select>
    </div>
  );
}

/** People × hours a week × weeks × the share customers pay for. Nothing is filled in but the weeks. */
function EstimateForm({ months, onCancel, onUse }: { months: number; onCancel: () => void; onUse: (estimate: TypedEstimate) => void }) {
  const t = useTranslation('admin');
  const [typed, setTyped] = useState({ people: '', hours: '', weeks: String(Math.round((months * 52) / 12)), share: '' });
  const [problem, setProblem] = useState(false);
  const field = (key: keyof typeof typed, label: string) => (
    <Input id={`estimate-${key}`} label={label} dir="ltr" inputMode="numeric" value={typed[key]} onChange={(e) => setTyped({ ...typed, [key]: e.target.value })} />
  );
  const whole = (text: string, max: number) => {
    const v = westernDigits(text).trim();
    return /^\d{1,5}$/.test(v) && Number(v) >= 1 && Number(v) <= max ? Number(v) : null;
  };

  const use = () => {
    const people = whole(typed.people, 10000);
    const hours = whole(typed.hours, 100);
    const weeks = whole(typed.weeks, 110);
    const share = parsePercent(typed.share);
    if (people === null || hours === null || weeks === null || share === null || Number.isNaN(share) || share < 1) {
      setProblem(true);
      return;
    }
    onUse({ people, hours_a_week: hours, weeks, billable_share_bp: share });
  };

  return (
    <div className="space-y-4" data-testid="estimate-form">
      <div className="grid gap-4 sm:grid-cols-2">
        {field('people', t('proposals.rate.estimate.people', 'People who work for customers'))}
        {field('hours', t('proposals.rate.estimate.hours', 'Hours each works in a week'))}
        {field('weeks', t('proposals.rate.estimate.weeks', 'Weeks worked in these months'))}
        {field('share', t('proposals.rate.estimate.share', 'Time customers pay for, %'))}
      </div>
      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{t('proposals.rate.estimate.invalid', 'Fill in all four with whole numbers: up to 100 hours a week, and a share from 1 to 100.')}</AlertDescription>
        </Alert>
      )}
      <div className="flex flex-wrap gap-2">
        <Button variant="outline" size="sm" onClick={use} data-testid="estimate-use">
          {t('proposals.rate.estimate.use', 'Use these hours')}
        </Button>
        <Button variant="ghost" size="sm" onClick={onCancel}>
          {t('action.cancel', 'Cancel')}
        </Button>
      </div>
    </div>
  );
}

function EarlierRates({ rates, current }: { rates: ProposalRate[]; current: ProposalRate | null }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const [made, setMade] = useState<ProposalRate | null>(null);
  if (rates.length === 0) return null;

  return (
    <section className="space-y-3 rounded-lg border border-border p-5" data-testid="rate-history">
      <h2 className="text-lg font-semibold">{t('proposals.rate.history', 'Approved rates')}</h2>
      <ul className="divide-y divide-border text-sm">
        {rates.map((rate) => (
          <li key={rate.id} className="flex min-h-12 flex-wrap items-center justify-between gap-x-4 gap-y-2 py-2">
            <span className="min-w-0">
              <span className="font-medium">
                <Money minor={rate.rate_minor} currency={rate.currency} />
              </span>
              {rate.id === current?.id && <> · {t('proposals.rate.inUse', 'in use now')}</>}
              {rate.estimated && <> · {t('proposals.rate.estimated', 'estimated hours')}</>}
              <span className="block text-muted-foreground">
                {rate.approved_by_name
                  ? t('proposals.rate.approved', 'Approved by {name} on {date}', { name: rate.approved_by_name, date: dates.date(rate.approved_at) ?? '' })
                  : t('proposals.rate.approvedOn', 'Approved on {date}', { date: dates.date(rate.approved_at) ?? '' })}
                {rate.note !== '' && (
                  <>
                    {' · '}
                    <UserText>{rate.note}</UserText>
                  </>
                )}
              </span>
            </span>
            {rate.worked_out ? (
              <Button variant="outline" size="sm" onClick={() => setMade(rate)} data-testid={`rate-made-${rate.id}`}>
                {t('proposals.rate.made', 'How it was made')}
              </Button>
            ) : (
              <span className="text-muted-foreground">{t('proposals.rate.typed', 'Typed by hand')}</span>
            )}
          </li>
        ))}
      </ul>
      {made && <RateMadeDialog rate={made} onClose={() => setMade(null)} />}
    </section>
  );
}
