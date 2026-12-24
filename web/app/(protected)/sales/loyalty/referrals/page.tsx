'use client';

/**
 * /sales/loyalty/referrals (WHIT-1551, design section 45 §11): customers invite
 * friends and both earn a perk.
 *
 * The figures for the chosen dates come first, then the friends whose perks
 * wait for a person (Give perks, Refuse), then everyone who was invited, and
 * last the rules: what each side gets, what the friend must spend and how
 * soon, the most one customer earns in a month, and whether perks are given at
 * once, after a person says yes, or not at all. The rules save through the save
 * bar, the page's one main button.
 *
 * Friends appear by name. Refusals say why in plain words; the codes are never
 * listed, so nobody can copy one from this page.
 */

import { useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { FieldSelect } from '@/components/field-select';
import { LoadProblem } from '@/components/load-problem';
import { useReferralReason, useReferralStatus } from '@/components/loyalty/referral-words';
import { LoyaltyNav, useLoyaltyError } from '@/components/loyalty/staff-bits';
import { countText } from '@/components/loyalty/words';
import { DateRange, thisMonth } from '@/components/money/ledger-bits';
import { NoAccess } from '@/components/no-access';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useWorkspaceCurrency } from '@/lib/branding-context';
import { loyaltyApi, type LoyaltyProgram } from '@/lib/loyalty/api';
import {
  REFERRALS_MANAGE,
  REFERRALS_VIEW,
  referralsApi,
  type Referral,
  type ReferralApproval,
  type ReferralPerk,
  type ReferralSettings,
  type ReferralSettingsRequest,
} from '@/lib/loyalty/referrals';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Money } from '@whity/ui/money/money';
import { MoneyInput } from '@whity/ui/money/money-input';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { SaveBar } from '@whity/ui/save-bar';
import { Switch } from '@whity/ui/switch';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

type Filter = 'all' | Referral['status'];

export default function LoyaltyReferralsPage() {
  const t = useTranslation('admin');
  const { has, loading } = useCapabilities();
  const canView = has(REFERRALS_VIEW);
  const canManage = has(REFERRALS_MANAGE);
  const [range, setRange] = useState(thisMonth);
  const [filter, setFilter] = useState<Filter>('all');
  const settings = useFetch(() => (canView ? referralsApi.settings() : Promise.resolve(null)), [canView]);
  const summary = useFetch(() => (canView ? referralsApi.summary(range) : Promise.resolve(null)), [canView, range.from, range.to]);
  const waiting = useFetch(() => (canView ? referralsApi.list({ status: 'waiting' }) : Promise.resolve(null)), [canView]);
  const all = useFetch(() => (canView ? referralsApi.list({ status: filter === 'all' ? null : filter }) : Promise.resolve(null)), [canView, filter]);
  const programs = useFetch(() => (canManage ? loyaltyApi.programs() : Promise.resolve([] as LoyaltyProgram[])), [canManage]);

  if (!loading && !canView) {
    return <NoAccess area={t('referral.area', 'referrals')} permission={REFERRALS_VIEW} />;
  }

  const refresh = () => {
    waiting.refetch();
    all.refetch();
    summary.refetch();
  };

  return (
    <div className="space-y-6">
      <AdminHeader title={t('sales.title', 'Sales')} description={t('referral.description', 'Your customers invite friends. When a friend buys, both get a perk.')} />
      <SalesTabs current="loyalty" />
      <LoyaltyNav current="referrals" />

      {settings.error ? (
        <LoadProblem forbidden={settings.forbidden} message={t('referral.error.settings', 'The referral settings could not be loaded.')} onRetry={settings.refetch} area={t('referral.area', 'referrals')} />
      ) : (
        settings.data &&
        !settings.data.enabled && (
          <Alert role="status" data-testid="referrals-off">
            <AlertDescription>
              {canManage
                ? t('referral.offManage', 'Referrals are off. Choose what each side gets below, then switch them on.')
                : t('referral.off', 'Referrals are off. Someone who manages loyalty can switch them on.')}
            </AlertDescription>
          </Alert>
        )
      )}

      <Figures range={range} onRange={setRange} summary={summary.data} loading={summary.loading} failed={summary.error !== null} onRetry={summary.refetch} />

      <Waiting rows={waiting.data?.data ?? []} loading={waiting.loading && waiting.data === null} canManage={canManage} onDecided={refresh} />

      <section className="space-y-4" aria-labelledby="referrals-all">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <h2 id="referrals-all" className="font-semibold">
            {t('referral.all', 'Everyone who was invited')}
          </h2>
          <div className="w-56">
            <FieldSelect
              id="referrals-filter"
              value={filter}
              onChange={(v) => setFilter(v as Filter)}
              options={[
                { value: 'all', label: t('referral.filter.all', 'All') },
                { value: 'joined', label: t('referral.filter.joined', 'Joined, not bought yet') },
                { value: 'qualified', label: t('referral.filter.qualified', 'Bought') },
                { value: 'rewarded', label: t('referral.filter.rewarded', 'Perks given') },
                { value: 'rejected', label: t('referral.filter.rejected', 'Refused') },
                { value: 'reversed', label: t('referral.filter.reversed', 'Taken back') },
              ]}
            />
          </div>
        </div>
        {all.error ? (
          <LoadProblem forbidden={all.forbidden} message={t('referral.error.list', 'The referrals could not be loaded.')} onRetry={all.refetch} area={t('referral.area', 'referrals')} />
        ) : (
          <ReferralTable rows={all.data?.data ?? []} loading={all.loading && all.data === null} />
        )}
      </section>

      {canManage && settings.data && (
        <Rules settings={settings.data} programs={programs.data ?? []} onSaved={settings.refetch} />
      )}
    </div>
  );
}

// ── figures ──────────────────────────────────────────────────────────────

function Figures({
  range,
  onRange,
  summary,
  loading,
  failed,
  onRetry,
}: {
  range: { from: string; to: string };
  onRange: (range: { from: string; to: string }) => void;
  summary: Awaited<ReturnType<typeof referralsApi.summary>> | null;
  loading: boolean;
  failed: boolean;
  onRetry: () => void;
}) {
  const t = useTranslation('admin');
  const reason = useReferralReason();
  const dates = useDateDisplay();
  const tiles: { id: string; label: string; value: number }[] = summary
    ? [
        { id: 'invites', label: t('referral.figure.invites', 'Invites'), value: summary.invites },
        { id: 'joins', label: t('referral.figure.joins', 'Joined'), value: summary.joins },
        { id: 'qualified', label: t('referral.figure.qualified', 'Bought'), value: summary.qualified },
        { id: 'perks', label: t('referral.figure.perks', 'Perks given'), value: summary.perks },
        { id: 'rejected', label: t('referral.figure.rejected', 'Refused'), value: summary.rejected },
        { id: 'reversed', label: t('referral.figure.reversed', 'Taken back'), value: summary.reversed },
      ]
    : [];

  return (
    <section className="space-y-4 rounded-lg border border-border bg-card p-5" aria-labelledby="referrals-figures">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <h2 id="referrals-figures" className="font-semibold">
          {t('referral.figures', 'How referrals are doing')}
        </h2>
        <DateRange from={range.from} to={range.to} onChange={onRange} />
      </div>
      {failed ? (
        <div className="flex flex-wrap items-center gap-3">
          <p className="text-sm text-muted-foreground">{t('referral.error.figures', 'The figures could not be loaded.')}</p>
          <Button variant="outline" size="sm" onClick={onRetry}>
            {t('action.retry', 'Try again')}
          </Button>
        </div>
      ) : loading && summary === null ? (
        <p className="text-sm text-muted-foreground">{t('referral.loading', 'Loading…')}</p>
      ) : (
        summary && (
          <>
            <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-7" data-testid="referral-figures">
              {tiles.map((tile) => (
                <div key={tile.id} className="rounded-md border border-border p-3">
                  <dt className="text-sm text-muted-foreground">{tile.label}</dt>
                  <dd className="text-xl font-semibold tabular-nums">
                    <bdi dir="ltr">{countText(tile.value)}</bdi>
                  </dd>
                </div>
              ))}
              <div className="rounded-md border border-border p-3">
                <dt className="text-sm text-muted-foreground">{t('referral.figure.cost', 'What the perks cost')}</dt>
                <dd className="text-xl font-semibold">
                  <Money minor={summary.cost_minor} currency={summary.currency} />
                </dd>
              </div>
            </dl>
            <p className="text-sm text-muted-foreground">{t('referral.figuresHint', 'Invites are links opened and codes typed at the counter. Print or save them by month in Reports.')}</p>
            {summary.refusals.length > 0 && (
              <details className="text-sm">
                <summary className="min-h-10 cursor-pointer py-2 font-medium">{t('referral.refusals', 'Lately refused, and why')}</summary>
                <ul className="divide-y divide-border">
                  {summary.refusals.slice(0, 20).map((r, i) => (
                    <li key={`${r.at}-${i}`} className="flex flex-wrap justify-between gap-2 py-2">
                      <span>{reason(r.reason)}</span>
                      <span className="text-muted-foreground">{dates.dateTime(r.at)}</span>
                    </li>
                  ))}
                </ul>
              </details>
            )}
          </>
        )
      )}
    </section>
  );
}

// ── waiting for a person ─────────────────────────────────────────────────

function Waiting({ rows, loading, canManage, onDecided }: { rows: Referral[]; loading: boolean; canManage: boolean; onDecided: () => void }) {
  const t = useTranslation('admin');
  const errorText = useLoyaltyError();
  const { addToast } = useToast();
  const [busy, setBusy] = useState<string | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  if (loading || rows.length === 0) return null;

  const decide = async (row: Referral, give: boolean) => {
    setBusy(`${give ? 'give' : 'refuse'}-${row.id}`);
    setProblem(null);
    try {
      const done = give ? await referralsApi.approve(row.id) : await referralsApi.reject(row.id);
      addToast(
        done.status === 'rewarded'
          ? t('referral.given', 'Perks given to {referrer} and {friend}.', { referrer: row.referrer.name, friend: row.friend.name })
          : done.reject_reason === 'monthly_cap'
            ? t('referral.capped', '{referrer} already reached this month’s most, so nothing was given.', { referrer: row.referrer.name })
            : t('referral.refused', 'Refused. Nobody gets the perks.'),
        done.status === 'rewarded' ? 'success' : 'info'
      );
      onDecided();
    } catch (e) {
      setProblem(errorText(e));
    } finally {
      setBusy(null);
    }
  };

  return (
    <section className="space-y-3 rounded-lg border border-border bg-card p-5" aria-labelledby="referrals-waiting" data-testid="referrals-waiting">
      <h2 id="referrals-waiting" className="font-semibold">
        {t('referral.waiting', 'Waiting for you')}
      </h2>
      <p className="text-sm text-muted-foreground">{t('referral.waitingHint', 'These friends bought. Give both their perks, or refuse if something looks wrong.')}</p>
      {problem && (
        <Alert variant="destructive" role="alert">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      <ul className="divide-y divide-border">
        {rows.map((row) => (
          <li key={row.id} className="flex flex-wrap items-center justify-between gap-3 py-3" data-testid="referral-waiting-row">
            <span>
              {t('referral.invited', '{referrer} invited {friend}', { referrer: row.referrer.name, friend: row.friend.name })}
              {row.amount_minor !== null && row.currency !== null && (
                <span className="text-muted-foreground">
                  {' · '}
                  {t('referral.spent', 'spent')} <Money minor={row.amount_minor} currency={row.currency} />
                </span>
              )}
            </span>
            {canManage && (
              <span className="flex gap-2">
                <Button variant="outline" size="sm" disabled={busy !== null} onClick={() => void decide(row, false)} data-testid="referral-refuse">
                  {t('referral.refuse', 'Refuse')}
                </Button>
                <Button variant="outline" size="sm" disabled={busy !== null} onClick={() => void decide(row, true)} data-testid="referral-give">
                  {t('referral.give', 'Give perks')}
                </Button>
              </span>
            )}
          </li>
        ))}
      </ul>
    </section>
  );
}

// ── everyone ─────────────────────────────────────────────────────────────

function ReferralTable({ rows, loading }: { rows: Referral[]; loading: boolean }) {
  const t = useTranslation('admin');
  const status = useReferralStatus();
  const reason = useReferralReason();
  const dates = useDateDisplay();
  const source = (s: Referral['source']) =>
    s === 'counter' ? t('referral.source.counter', 'At the counter') : s === 'signup' ? t('referral.source.signup', 'Signed up by email') : t('referral.source.link', 'Opened the link');
  const columns: DataTableColumn<Referral>[] = [
    {
      id: 'referrer',
      header: t('referral.column.referrer', 'Invited by'),
      cell: (row) => (
        <Link className="hover:underline" href={`/sales/loyalty/customers/${row.referrer.contact_id}`}>
          <UserText>{row.referrer.name}</UserText>
        </Link>
      ),
    },
    {
      id: 'friend',
      header: t('referral.column.friend', 'Friend'),
      cell: (row) => (
        <Link className="hover:underline" href={`/sales/loyalty/customers/${row.friend.contact_id}`}>
          <UserText>{row.friend.name}</UserText>
        </Link>
      ),
    },
    { id: 'source', header: t('referral.column.source', 'How'), cell: (row) => source(row.source) },
    { id: 'joined', header: t('referral.column.joined', 'Joined'), cell: (row) => <span className="whitespace-nowrap">{dates.date(row.joined_at)}</span> },
    {
      id: 'status', phone: 'top-end',
      header: t('referral.column.status', 'Where it is'),
      cell: (row) => (
        <span className="flex flex-col gap-1">
          <Badge variant={row.status === 'rewarded' ? 'success' : row.awaiting_approval ? 'warning' : row.status === 'rejected' || row.status === 'reversed' ? 'outline' : 'secondary'}>
            {status(row.status, row.awaiting_approval)}
          </Badge>
          {row.status === 'rejected' && <span className="text-sm text-muted-foreground">{reason(row.reject_reason)}</span>}
        </span>
      ),
    },
    {
      id: 'cost', phoneHide: (row) => row.status !== 'rewarded' || !row.currency,
      header: t('referral.column.cost', 'Cost'),
      cell: (row) => (row.status === 'rewarded' && row.currency ? <Money minor={row.cost_minor} currency={row.currency} /> : <span className="text-muted-foreground">–</span>),
    },
  ];
  return (
    <DataTable
      columns={columns}
      data={rows}
      isLoading={loading}
      getRowId={(row) => String(row.id)}
      emptyState={{
        title: t('referral.none', 'Nobody was invited yet'),
        description: t('referral.noneHint', 'Customers find their code under Rewards in their area. At the counter, add a friend’s code on the customer’s loyalty page.'),
      }}
    />
  );
}

// ── the rules ────────────────────────────────────────────────────────────

interface PerkDraft {
  kind: ReferralPerk['kind'];
  value: string;
  rewardId: string;
  off: 'percent' | 'amount';
  percent: string;
  amount: string;
  days: string;
}
interface RulesDraft {
  enabled: boolean;
  programId: string;
  referrer: PerkDraft;
  friend: PerkDraft;
  min: string;
  qualifyDays: string;
  cap: string;
  codeDays: string;
  pointValue: string;
  approval: ReferralApproval;
}

function perkDraft(perk: ReferralPerk, currency: string): PerkDraft {
  return {
    kind: perk.kind,
    value: perk.value ? String(perk.value) : '',
    rewardId: perk.reward_id ? String(perk.reward_id) : '',
    off: perk.amount_minor ? 'amount' : 'percent',
    percent: perk.percent_bp ? String(perk.percent_bp / 100) : '',
    amount: perk.amount_minor ? toDecimalString(perk.amount_minor, currency) : '',
    days: perk.valid_days ? String(perk.valid_days) : '',
  };
}

function rulesDraft(s: ReferralSettings): RulesDraft {
  return {
    enabled: s.enabled,
    programId: s.program_id ? String(s.program_id) : '',
    referrer: perkDraft(s.referrer_perk, s.currency),
    friend: perkDraft(s.friend_perk, s.currency),
    min: s.min_amount_minor ? toDecimalString(s.min_amount_minor, s.currency) : '',
    qualifyDays: String(s.qualify_days),
    cap: s.monthly_cap === null ? '' : String(s.monthly_cap),
    codeDays: s.code_valid_days === null ? '' : String(s.code_valid_days),
    pointValue: s.point_value_minor ? toDecimalString(s.point_value_minor, s.currency) : '',
    approval: s.approval,
  };
}

const whole = (text: string, least: number, most: number): number | null => {
  const n = /^\d{1,9}$/.test(text.trim()) ? Number(text) : NaN;
  return n >= least && n <= most ? n : null;
};
const money = (text: string, currency: string): number | null => {
  if (text.trim() === '') return 0;
  try {
    return parseMoney(text, currency);
  } catch {
    return null;
  }
};

function useRulesRequest(): (draft: RulesDraft, currency: string) => { body: ReferralSettingsRequest } | { problem: string } {
  const t = useTranslation('admin');
  return (draft, currency) => {
    const perk = (p: PerkDraft): ReferralPerk | string => {
      switch (p.kind) {
        case 'none':
          return { kind: 'none' };
        case 'points':
        case 'stamps': {
          const value = whole(p.value, 1, 1_000_000);
          return value === null ? t('referral.form.badValue', 'Say how many stamps or points, from 1.') : { kind: p.kind, value };
        }
        case 'loyalty_reward':
          return p.rewardId === '' ? t('referral.form.badReward', 'Choose the reward.') : { kind: 'loyalty_reward', reward_id: Number(p.rewardId) };
        case 'discount': {
          const days = p.days.trim() === '' ? null : whole(p.days, 1, 365);
          if (p.days.trim() !== '' && days === null) return t('referral.form.badCouponDays', 'Say for how many days the coupon lasts, from 1 to 365, or leave it empty.');
          if (p.off === 'percent') {
            const percent = Number(p.percent);
            return Number.isFinite(percent) && percent > 0 && percent <= 100 && /^\d{1,3}(\.\d{1,2})?$/.test(p.percent.trim())
              ? { kind: 'discount', percent_bp: Math.round(percent * 100), valid_days: days }
              : t('referral.form.badPercent', 'Say how much off, from 1 to 100 percent.');
          }
          const amount = money(p.amount, currency);
          return amount !== null && amount > 0 ? { kind: 'discount', amount_minor: amount, valid_days: days } : t('referral.form.badAmount', 'Say how much off, such as 5.00.');
        }
        default:
          return { kind: 'none' };
      }
    };
    const referrer = perk(draft.referrer);
    if (typeof referrer === 'string') return { problem: referrer };
    const friend = perk(draft.friend);
    if (typeof friend === 'string') return { problem: friend };
    const min = money(draft.min, currency);
    if (min === null) return { problem: t('referral.form.badMin', 'Say the least the friend must spend, such as 10.00, or leave it empty.') };
    const qualifyDays = whole(draft.qualifyDays, 1, 366);
    if (qualifyDays === null) return { problem: t('referral.form.badQualify', 'Say within how many days the friend must buy, from 1 to 366.') };
    const cap = draft.cap.trim() === '' ? null : whole(draft.cap, 1, 10_000);
    if (draft.cap.trim() !== '' && cap === null) return { problem: t('referral.form.badCap', 'Say the most friends one customer is rewarded for in a month, or leave it empty.') };
    const codeDays = draft.codeDays.trim() === '' ? null : whole(draft.codeDays, 1, 366);
    if (draft.codeDays.trim() !== '' && codeDays === null) return { problem: t('referral.form.badCodeDays', 'Say how many days a code lasts, from 1 to 366, or leave it empty.') };
    const pointValue = money(draft.pointValue, currency);
    if (pointValue === null) return { problem: t('referral.form.badPointValue', 'Say what one stamp or point is worth, such as 0.50, or leave it empty.') };
    return {
      body: {
        enabled: draft.enabled,
        program_id: draft.programId === '' ? null : Number(draft.programId),
        referrer_perk: referrer,
        friend_perk: friend,
        min_amount_minor: min,
        currency,
        qualify_days: qualifyDays,
        monthly_cap: cap,
        code_valid_days: codeDays,
        point_value_minor: pointValue,
        approval: draft.approval,
      },
    };
  };
}

function Rules({
  settings,
  programs,
  onSaved,
}: {
  settings: ReferralSettings;
  programs: LoyaltyProgram[];
  onSaved: () => void;
}) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const workspaceCurrency = useWorkspaceCurrency();
  const currency = settings.currency || workspaceCurrency;
  const request = useRulesRequest();
  const errorText = useLoyaltyError();
  const { addToast } = useToast();
  const [draft, setDraft] = useState<RulesDraft | null>(null);
  const [saving, setSaving] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const shown = draft ?? rulesDraft(settings);
  const set = (patch: Partial<RulesDraft>) => setDraft({ ...shown, ...patch });
  const live = programs.filter((p) => p.status !== 'ended');
  const program = live.find((p) => String(p.id) === shown.programId) ?? null;

  const save = async () => {
    const wanted = request(shown, currency);
    if ('problem' in wanted) {
      setProblem(wanted.problem);
      return;
    }
    setSaving(true);
    setProblem(null);
    try {
      await referralsApi.updateSettings(wanted.body);
      onSaved();
      setDraft(null);
      addToast(t('deals.saved', 'Saved.'), 'success');
    } catch (e) {
      setProblem(errorText(e));
    } finally {
      setSaving(false);
    }
  };

  const perkFields = (side: 'referrer' | 'friend', label: string) => {
    const perk = shown[side];
    const setPerk = (patch: Partial<PerkDraft>) => set({ [side]: { ...perk, ...patch } } as Partial<RulesDraft>);
    const kinds = [
      { value: 'none', label: t('referral.perk.none', 'Nothing') },
      ...(program === null || program.kind === 'stamps' ? [{ value: 'stamps', label: t('loyalty.add.stamps', 'Stamps') }] : []),
      ...(program === null || program.kind === 'points' ? [{ value: 'points', label: t('loyalty.add.points', 'Points') }] : []),
      { value: 'loyalty_reward', label: t('referral.perk.aReward', 'A loyalty reward') },
      { value: 'discount', label: t('referral.perk.discount', 'A discount coupon') },
    ];
    return (
      <fieldset className="min-w-0 space-y-3 rounded-lg border border-border p-4" data-testid={`referral-perk-${side}`}>
        <legend className="px-1 font-medium">{label}</legend>
        <div className="sm:w-64">
          <label htmlFor={`referral-${side}-kind`} className="text-xs font-semibold text-foreground">
            {t('referral.form.gets', 'Gets')}
          </label>
          <FieldSelect id={`referral-${side}-kind`} value={perk.kind} options={kinds} onChange={(v) => setPerk({ kind: v as PerkDraft['kind'] })} />
        </div>
        {(perk.kind === 'stamps' || perk.kind === 'points') && (
          <div className="sm:w-40">
            <Input id={`referral-${side}-value`} inputMode="numeric" dir="ltr" label={t('referral.form.howMany', 'How many')} value={perk.value} onChange={(e) => setPerk({ value: e.target.value })} />
          </div>
        )}
        {perk.kind === 'loyalty_reward' && (
          <div className="sm:w-64">
            <label htmlFor={`referral-${side}-reward`} className="text-xs font-semibold text-foreground">
              {t('referral.form.reward', 'Reward')}
            </label>
            <FieldSelect
              id={`referral-${side}-reward`}
              value={perk.rewardId}
              placeholder={program ? t('referral.form.chooseReward', 'Choose a reward') : t('referral.form.chooseProgramFirst', 'Choose the programme first')}
              options={(program?.rewards ?? []).filter((r) => !r.archived).map((r) => ({ value: String(r.id), label: name(r.names, r.name) }))}
              onChange={(v) => setPerk({ rewardId: v })}
            />
          </div>
        )}
        {perk.kind === 'discount' && (
          <div className="flex flex-wrap items-end gap-3">
            <div className="w-40">
              <label htmlFor={`referral-${side}-off`} className="text-xs font-semibold text-foreground">
                {t('referral.form.off', 'Takes off')}
              </label>
              <FieldSelect
                id={`referral-${side}-off`}
                value={perk.off}
                options={[
                  { value: 'percent', label: t('referral.form.percent', 'A percentage') },
                  { value: 'amount', label: t('referral.form.amount', 'An amount') },
                ]}
                onChange={(v) => setPerk({ off: v as PerkDraft['off'] })}
              />
            </div>
            {perk.off === 'percent' ? (
              <div className="w-28">
                <Input id={`referral-${side}-percent`} inputMode="decimal" dir="ltr" label={t('referral.form.percentOff', 'Percent')} value={perk.percent} onChange={(e) => setPerk({ percent: e.target.value })} />
              </div>
            ) : (
              <div className="flex w-44 flex-col gap-1">
                <label htmlFor={`referral-${side}-amount`} className="text-xs font-semibold text-foreground">
                  {t('referral.form.amountOff', 'Amount')}
                </label>
                <MoneyInput id={`referral-${side}-amount`} currency={currency} value={perk.amount} onValueChange={(amount) => setPerk({ amount })} />
              </div>
            )}
            <div className="w-44">
              <Input id={`referral-${side}-days`} inputMode="numeric" dir="ltr" label={t('referral.form.couponDays', 'Lasts days (optional)')} value={perk.days} onChange={(e) => setPerk({ days: e.target.value })} />
            </div>
          </div>
        )}
        {perk.kind === 'discount' && <p className="text-sm text-muted-foreground">{t('referral.form.couponHint', 'A coupon needs a sign-in. Someone known only at the counter gets nothing for this side.')}</p>}
      </fieldset>
    );
  };

  return (
    <section className="space-y-6 rounded-lg border border-border bg-card p-5" aria-labelledby="referrals-rules" data-testid="referral-rules">
      <h2 id="referrals-rules" className="font-semibold">
        {t('referral.rules', 'Rules')}
      </h2>
      {problem && (
        <Alert variant="destructive" role="alert">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      <label className="flex min-h-10 items-center gap-3">
        <Switch checked={shown.enabled} onCheckedChange={(enabled) => set({ enabled })} data-testid="referral-enabled" />
        <span>{t('referral.form.enabled', 'Customers can invite friends')}</span>
      </label>

      <div className="sm:w-72">
        <label htmlFor="referral-program" className="text-xs font-semibold text-foreground">
          {t('referral.form.program', 'Stamps, points and rewards go to')}
        </label>
        <FieldSelect
          id="referral-program"
          value={shown.programId}
          placeholder={t('referral.form.noProgram', 'No programme')}
          options={live.map((p) => ({ value: String(p.id), label: name(p.names, p.name) }))}
          onChange={(programId) => set({ programId })}
        />
      </div>

      <div className="grid gap-4 lg:grid-cols-2">
        {perkFields('referrer', t('referral.form.referrer', 'The customer who invites'))}
        {perkFields('friend', t('referral.form.friend', 'The friend'))}
      </div>

      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        <div className="flex flex-col gap-1">
          <label htmlFor="referral-min" className="text-xs font-semibold text-foreground">
            {t('referral.form.min', 'The least the friend spends (optional)')}
          </label>
          <MoneyInput id="referral-min" currency={currency} value={shown.min} onValueChange={(min) => set({ min })} />
        </div>
        <Input id="referral-qualify" inputMode="numeric" dir="ltr" label={t('referral.form.qualify', 'Days after joining to buy')} value={shown.qualifyDays} onChange={(e) => set({ qualifyDays: e.target.value })} />
        <Input id="referral-cap" inputMode="numeric" dir="ltr" label={t('referral.form.cap', 'Most friends rewarded a month, per customer (optional)')} value={shown.cap} onChange={(e) => set({ cap: e.target.value })} />
        <Input id="referral-code-days" inputMode="numeric" dir="ltr" label={t('referral.form.codeDays', 'Days a code lasts (optional)')} value={shown.codeDays} onChange={(e) => set({ codeDays: e.target.value })} />
        <div className="flex flex-col gap-1">
          <label htmlFor="referral-point-value" className="text-xs font-semibold text-foreground">
            {t('referral.form.pointValue', 'What one stamp or point is worth (for the cost)')}
          </label>
          <MoneyInput id="referral-point-value" currency={currency} value={shown.pointValue} onValueChange={(pointValue) => set({ pointValue })} />
        </div>
      </div>

      <fieldset className="space-y-2">
        <legend className="font-medium">{t('referral.form.approval', 'When a friend buys')}</legend>
        {(
          [
            ['allowed', t('referral.approval.allowed', 'Give both perks at once')],
            ['ask_first', t('referral.approval.askFirst', 'Ask someone here first')],
            ['off', t('referral.approval.off', 'Only record it')],
          ] as const
        ).map(([value, label]) => (
          <label key={value} className="flex min-h-10 items-center gap-3">
            <input type="radio" name="referral-approval" className="size-4" checked={shown.approval === value} onChange={() => set({ approval: value })} />
            <span>{label}</span>
          </label>
        ))}
      </fieldset>
      <p className="text-sm text-muted-foreground">
        {t(
          'referral.form.guards',
          'A friend counts once, only before their first purchase, and never with their own code, a mobile another customer has, or a code from someone who works here. A refund or a bounced cheque takes the perks back.'
        )}
      </p>

      <SaveBar
        dirty={draft !== null}
        summary={t('referral.unsaved', 'You changed the referral rules')}
        discardLabel={t('loyalty.discard', 'Discard')}
        saveLabel={t('deals.form.save', 'Save changes')}
        saving={saving}
        onDiscard={() => {
          setDraft(null);
          setProblem(null);
        }}
        onSave={() => void save()}
      />
    </section>
  );
}
