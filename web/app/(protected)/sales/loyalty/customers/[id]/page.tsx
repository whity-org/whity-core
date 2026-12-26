'use client';

/**
 * /sales/loyalty/customers/[id] (WHIT-1522, design section 45 §11, MK.29): the
 * counter. One customer (a contact) with a card for each programme:
 *
 * - What they have, which reward is next, their level and what expires next.
 * - Add stamps or points: so many, or what they spent where the programme
 *   counts it. The first card's Add is the page's one filled button.
 * - Hand over a reward that is ready, with no order. Staff ask the customer their
 *   name first, unless the workspace turned that off (WHIT-1988). It can be
 *   undone, so the toast and the list below offer Undo.
 * - What happened, the newest first. Undo is offered for your own entries for
 *   24 hours, and for anyone's to people who manage loyalty, who can also
 *   correct a balance with a reason.
 * - Referrals (WHIT-1551): their code to share, who invited them, and a box
 *   for a friend's code before their first purchase.
 */

import Link from 'next/link';
import { use, useRef, useState } from 'react';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { CorrectBalanceDialog } from '@/components/loyalty/correct-balance-dialog';
import { FindCustomerDialog } from '@/components/loyalty/find-customer-dialog';
import { NameCheckDialog } from '@/components/loyalty/name-check-dialog';
import { ReferralCounter } from '@/components/loyalty/referral-counter';
import { ProgramStatus, useLoyaltyError } from '@/components/loyalty/staff-bits';
import { StampRow } from '@/components/loyalty/stamp-row';
import { countText, nextReward, useCount, useEntryWords } from '@/components/loyalty/words';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useAuth } from '@/lib/auth-context';
import { REFERRALS_VIEW } from '@/lib/loyalty/referrals';
import { LOYALTY_MANAGE, LOYALTY_READ, LOYALTY_WRITE, loyaltyApi, newRef, type LoyaltyContact, type LoyaltyEntry, type LoyaltyWritten } from '@/lib/loyalty/api';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { parseMoney } from '@whity/ui/money/currency';
import { Money } from '@whity/ui/money/money';
import { MoneyInput } from '@whity/ui/money/money-input';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

type Card = LoyaltyContact['programs'][number];
/** Long enough to read and press Undo at a busy counter (register 7.5c). */
const UNDO_TOAST_MS = 10_000;
const DAY_MS = 86_400_000;

export default function LoyaltyCustomerPage({ params }: { params: Promise<{ id: string }> }) {
  const { id: raw } = use(params);
  const id = Number(raw);
  const t = useTranslation('admin');
  const router = useRouter();
  const { has, loading: accessLoading } = useCapabilities();
  const [finding, setFinding] = useState(false);
  const customer = useFetch(() => loyaltyApi.contact(id), [id]);

  if (!accessLoading && !has(LOYALTY_READ)) {
    return <NoAccess area={t('loyalty.area', 'loyalty')} permission={LOYALTY_READ} />;
  }
  if (customer.error) {
    return (
      <LoadProblem
        forbidden={customer.forbidden}
        message={t('loyalty.error.one', 'This customer could not be loaded. They may have been removed.')}
        onRetry={customer.refetch}
        area={t('loyalty.area', 'loyalty')}
      />
    );
  }
  if (customer.data === null || customer.data.contact.id !== id) {
    return <div className="h-64 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  }
  const { contact, programs, redeem_check } = customer.data;
  const main = programs.find((p) => p.program.status === 'live')?.program.id;

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[{ label: t('sales.title', 'Sales'), href: '/sales' }, { label: t('loyalty.title', 'Loyalty'), href: '/sales/loyalty' }, { label: contact.name }]}
          />
        }
        title={contact.name}
        description={contact.mobile !== '' ? `⁦${contact.mobile}⁩` : undefined}
        action={
          <Button variant="outline" onClick={() => setFinding(true)} data-testid="loyalty-next-customer">
            <Icon name="search" />
            {t('loyalty.another', 'Another customer')}
          </Button>
        }
      />

      {programs.length === 0 && (
        <div className="rounded-lg border border-border px-6 py-12 text-center">
          <h2 className="text-lg font-semibold">{t('loyalty.noLive', 'No programme is live')}</h2>
          <p className="mt-2 text-muted-foreground">{t('loyalty.noLiveHint', 'Make a programme live, then customers can collect in it.')}</p>
          <Button asChild variant="outline" className="mt-5">
            <Link href="/sales/loyalty/programs">{t('loyalty.openPrograms', 'Open programmes')}</Link>
          </Button>
        </div>
      )}

      {programs.map((card) => (
        <ProgramCard key={`${id}-${card.program.id}`} contactId={id} customer={contact.name} mobile={contact.mobile} asksName={redeem_check !== 'off'} card={card} primary={card.program.id === main} onChanged={customer.refetchSilent} />
      ))}

      {has(REFERRALS_VIEW) && <ReferralCounter contactId={id} customer={contact.name} canWrite={has(LOYALTY_WRITE)} />}

      {finding && (
        <FindCustomerDialog
          onOpenChange={setFinding}
          onFound={(found) => {
            setFinding(false);
            router.push(`/sales/loyalty/customers/${found}`);
          }}
        />
      )}
    </div>
  );
}

interface ProgramCardProps {
  contactId: number;
  customer: string;
  mobile: string;
  asksName: boolean;
  card: Card;
  primary: boolean;
  onChanged: () => Promise<void>;
}

function ProgramCard({ contactId, customer, mobile, asksName, card, primary, onChanged }: ProgramCardProps) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const count = useCount();
  const dates = useDateDisplay();
  const errorText = useLoyaltyError();
  const { addToast } = useToast();
  const { has } = useCapabilities();
  const { program, account, rewards } = card;
  const [busy, setBusy] = useState<string | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const [correcting, setCorrecting] = useState(false);
  const [checking, setChecking] = useState<Card['rewards'][number] | null>(null);
  const [entries, setEntries] = useState(0);
  // Toasts name the customer and no total: they stay while the next one is served.
  // A request that got no answer is sent again with the same reference, so it counts once.
  const pending = useRef<{ what: string; ref: string } | null>(null);
  const balance = account?.balance ?? 0;
  const archived = account?.contact.archived ?? false;
  const canWrite = has(LOYALTY_WRITE) && !archived;
  const next = nextReward(rewards, balance);
  const goal = next ?? rewards[rewards.length - 1] ?? null;

  const run = async (what: string, work: (ref: string) => Promise<LoyaltyWritten>, done: (written: LoyaltyWritten) => string, undoable = true): Promise<boolean> => {
    if (busy !== null) return false;
    const ref = pending.current?.what === what ? pending.current.ref : newRef();
    pending.current = { what, ref };
    setBusy(what);
    setProblem(null);
    try {
      const written = await work(ref);
      pending.current = null;
      addToast(
        done(written),
        'success',
        undoable ? UNDO_TOAST_MS : undefined,
        undoable ? { label: t('loyalty.undo', 'Undo'), onClick: () => void undo(written.entry.id) } : undefined
      );
      await onChanged();
      setEntries((n) => n + 1);
      return true;
    } catch (e) {
      setProblem(errorText(e));
      // Someone else may have changed what they have.
      await onChanged();
      setEntries((n) => n + 1);
      return false;
    } finally {
      setBusy(null);
    }
  };
  const handOver = (reward: Card['rewards'][number], checked: boolean) =>
    run(
      `reward-${reward.id}`,
      (external_ref) => loyaltyApi.redeem({ reward_id: reward.id, contact_id: contactId, external_ref, ...(checked ? { checked: 'name' as const } : {}) }),
      () => t('loyalty.givenToast', '{name}: {reward} handed over', { name: customer, reward: name(reward.names, reward.name) })
    );
  const undo = (entryId: number) =>
    run(
      `undo-${entryId}`,
      (external_ref) => loyaltyApi.undo(entryId, { external_ref }),
      () => t('loyalty.undoneToast', '{name}: undone', { name: customer }),
      false
    );

  return (
    <section className="space-y-5 rounded-lg border border-border bg-card p-5" data-testid="loyalty-card">
      <div className="flex flex-wrap items-center gap-3">
        <h2 className="text-lg font-semibold">
          <UserText>{name(program.names, program.name)}</UserText>
        </h2>
        {program.status !== 'live' && <ProgramStatus status={program.status} />}
        {account && (
          <span className="ms-auto text-sm text-muted-foreground">
            {t('loyalty.column.code', 'Code')}{' '}
            <bdi dir="ltr" className="font-mono text-foreground">
              {account.code}
            </bdi>
          </span>
        )}
      </div>

      <div className="space-y-3">
        <p className="text-3xl font-semibold" data-testid="loyalty-balance">
          {count(program.kind, balance)}
        </p>
        {program.kind === 'stamps' && goal && <StampRow have={Math.min(balance, goal.cost)} of={goal.cost} />}
        <p className="text-muted-foreground">
          {account === null
            ? t('loyalty.notJoined', 'They haven’t collected here yet. The first one joins them.')
            : next
              ? t('loyalty.toNext', '{count} to go for {reward}', { count: count(program.kind, next.cost - balance), reward: name(next.names, next.name) })
              : goal
                ? t('loyalty.enough', 'Enough for every reward')
                : t('loyalty.noRewards', 'This programme has no rewards yet.')}
        </p>
        {account && (account.tier || account.next_tier || account.expires_next) && (
          <ul className="space-y-1 text-sm">
            {account.tier && <li>{t('loyalty.level', 'Level: {name}', { name: name(account.tier.names) })}</li>}
            {account.next_tier && (
              <li className="text-muted-foreground">
                {t('loyalty.nextLevel', '{count} to go for the level {name}', {
                  name: name(account.next_tier.names),
                  count: count(program.kind, account.next_tier.from - account.lifetime),
                })}
              </li>
            )}
            {account.expires_next && (
              <li className="text-muted-foreground">
                {t('loyalty.expires', '{count} can be used until {date}', {
                  count: count(program.kind, account.expires_next.points),
                  date: dates.date(account.expires_next.on) ?? '',
                })}
              </li>
            )}
          </ul>
        )}
      </div>

      {archived && (
        <Alert>
          <AlertDescription>{t('loyalty.error.archived', 'This contact is archived. Bring them back first.')}</AlertDescription>
        </Alert>
      )}
      {problem && (
        <Alert variant="destructive" role="alert">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      {canWrite && program.status === 'live' && (
        <AddForm
          card={card}
          primary={primary}
          busy={busy === 'earn'}
          onAdd={(body) =>
            run(
              'earn',
              (external_ref) => loyaltyApi.earn({ program_id: program.id, contact_id: contactId, external_ref, ...body }),
              (w) => t('loyalty.addedToast', '{name}: added {count}', { name: customer, count: count(program.kind, w.entry.points) })
            )
          }
          onChanged={() => (pending.current = null)}
        />
      )}

      {rewards.length > 0 && (
        <div className="space-y-2">
          <h3 className="font-semibold">{t('loyalty.rewards', 'Rewards')}</h3>
          <ul className="divide-y divide-border rounded-lg border border-border">
            {rewards.map((reward) => (
              <li key={reward.id} className="flex min-h-14 flex-wrap items-center gap-3 px-4 py-2" data-testid="loyalty-reward">
                <span className="min-w-0 flex-1">
                  <UserText className="block font-medium">{name(reward.names, reward.name)}</UserText>
                  <span className="text-sm text-muted-foreground">{count(program.kind, reward.cost)}</span>
                </span>
                {reward.ready && canWrite ? (
                  <Button
                    variant="outline"
                    disabled={busy !== null && busy !== `reward-${reward.id}`}
                    loading={busy === `reward-${reward.id}`}
                    onClick={() => (asksName ? setChecking(reward) : void handOver(reward, false))}
                    data-testid="loyalty-hand-over"
                  >
                    <Icon name="check" />
                    {t('loyalty.handOver', 'Hand over')}
                  </Button>
                ) : reward.ready ? (
                  <Badge variant="success">{t('loyalty.ready', 'Ready')}</Badge>
                ) : (
                  <span className="text-sm text-muted-foreground">{t('loyalty.missing', '{count} missing', { count: count(program.kind, reward.cost - balance) })}</span>
                )}
              </li>
            ))}
          </ul>
        </div>
      )}

      {account && (
        <History
          key={account.id}
          memberId={account.id}
          version={entries}
          busy={busy}
          canWrite={canWrite}
          onUndo={(entry) => void undo(entry.id)}
          onCorrect={has(LOYALTY_MANAGE) && !archived ? () => setCorrecting(true) : undefined}
        />
      )}

      {checking && (
        <NameCheckDialog
          name={customer}
          mobile={mobile}
          onClose={() => setChecking(null)}
          onMatch={() => {
            setChecking(null);
            void handOver(checking, true);
          }}
        />
      )}

      {correcting && account && (
        <CorrectBalanceDialog
          member={account}
          onOpenChange={setCorrecting}
          onDone={() => {
            setCorrecting(false);
            addToast(t('loyalty.correctedToast', '{name}: balance corrected', { name: customer }), 'success');
            void onChanged().then(() => setEntries((n) => n + 1));
          }}
        />
      )}
    </section>
  );
}

/** So many stamps or points, or what they spent where the programme counts it. */
function AddForm({
  card: { program },
  primary,
  busy,
  onAdd,
  onChanged,
}: {
  card: Card;
  primary: boolean;
  busy: boolean;
  onAdd: (body: { points: number } | { amount_minor: number }) => Promise<boolean>;
  onChanged: () => void;
}) {
  const t = useTranslation('admin');
  const count = useCount();
  const earn = program.earn;
  const [byAmount, setByAmount] = useState(earn !== null);
  const [number, setNumber] = useState(program.kind === 'stamps' ? '1' : '');
  const [amount, setAmount] = useState('');
  const [problem, setProblem] = useState<string | null>(null);
  const stamps = program.kind === 'stamps';
  const wanted = /^\d+$/.test(number.trim()) ? Number(number) : 0;
  const id = `loyalty-add-${program.id}`;

  const submit = async () => {
    setProblem(null);
    if (byAmount && earn) {
      let minor = 0;
      try {
        minor = parseMoney(amount, earn.currency);
      } catch {
        minor = 0;
      }
      if (minor < 1) {
        setProblem(t('loyalty.add.needAmount', 'Type what they spent, such as 12.50.'));
        return;
      }
      if (await onAdd({ amount_minor: minor })) setAmount('');
      return;
    }
    if (wanted < 1 || wanted > program.most_at_once) {
      setProblem(t('loyalty.add.needNumber', 'Type a number from 1 to {most}.', { most: countText(program.most_at_once) }));
      return;
    }
    if (await onAdd({ points: wanted })) setNumber(stamps ? '1' : '');
  };

  return (
    <form
      className="space-y-2"
      onSubmit={(e) => {
        e.preventDefault();
        void submit();
      }}
    >
      <div className="flex flex-wrap items-end gap-3">
        {byAmount && earn ? (
          <div className="flex w-full flex-col gap-1 sm:w-56">
            <label htmlFor={id} className="text-xs font-semibold text-foreground">
              {t('loyalty.add.spent', 'What they spent')}
            </label>
            <MoneyInput
              id={id}
              currency={earn.currency}
              value={amount}
              onValueChange={(v) => {
                setAmount(v);
                onChanged();
              }}
            />
          </div>
        ) : (
          <div className="w-full sm:w-32">
            <Input
              id={id}
              inputMode="numeric"
              dir="ltr"
              label={stamps ? t('loyalty.add.stamps', 'Stamps') : t('loyalty.add.points', 'Points')}
              value={number}
              onChange={(e) => {
                setNumber(e.target.value);
                onChanged();
              }}
            />
          </div>
        )}
        <Button type="submit" size="lg" variant={primary ? 'default' : 'outline'} loading={busy} className="max-sm:w-full" data-testid="loyalty-add">
          <Icon name="plus" />
          {byAmount || wanted < 1 ? t('loyalty.add.button', 'Add points') : t('loyalty.add.count', 'Add {count}', { count: count(program.kind, wanted) })}
        </Button>
        {earn && (
          <Button
            type="button"
            variant="ghost"
            onClick={() => {
              setByAmount((v) => !v);
              setProblem(null);
              onChanged();
            }}
          >
            {byAmount ? t('loyalty.add.byNumber', 'Type the points instead') : t('loyalty.add.byAmount', 'Type what they spent instead')}
          </Button>
        )}
      </div>
      {problem && (
        <p role="alert" className="text-sm text-destructive">
          {problem}
        </p>
      )}
      {earn && byAmount && (
        <p className="text-sm text-muted-foreground">
          {t('loyalty.add.rule', '{count} for each', { count: count(program.kind, earn.points) })} <Money minor={earn.per_amount_minor} currency={earn.currency} />
        </p>
      )}
    </form>
  );
}

/** What happened, the newest first. */
function History({
  memberId,
  version,
  busy,
  canWrite,
  onUndo,
  onCorrect,
}: {
  memberId: number;
  version: number;
  busy: string | null;
  canWrite: boolean;
  onUndo: (entry: LoyaltyEntry) => void;
  onCorrect?: () => void;
}) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const words = useEntryWords();
  const dates = useDateDisplay();
  const { user } = useAuth();
  const [openedAt] = useState(() => Date.now());
  const { addToast } = useToast();
  const { has } = useCapabilities();
  const manages = has(LOYALTY_MANAGE);
  const first = useFetch(() => loyaltyApi.entries(memberId), [memberId, version]);
  // Older pages belong to the list as it was: a new entry starts again from the top.
  const [older, setOlder] = useState<{ version: number; entries: LoyaltyEntry[]; more: boolean } | null>(null);
  const [loading, setLoading] = useState(false);
  const extra = older?.version === version ? older : null;
  const rows = [...(first.data?.entries ?? []), ...(extra?.entries ?? [])];
  const hasMore = extra?.more ?? first.data?.more ?? false;
  const mayUndo = (entry: LoyaltyEntry) =>
    canWrite &&
    !entry.reversed &&
    (entry.kind === 'earn' || entry.kind === 'redeem') &&
    (manages || (entry.by?.profile_id === user?.id && openedAt - Date.parse(entry.at) < DAY_MS));

  const loadMore = async () => {
    setLoading(true);
    try {
      const page = await loyaltyApi.entries(memberId, rows[rows.length - 1]?.id);
      setOlder({ version, entries: [...(extra?.entries ?? []), ...page.entries], more: page.more });
    } catch {
      addToast(t('loyalty.historyFailed', 'What happened could not be loaded.'), 'error');
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="space-y-2">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h3 className="font-semibold">{t('loyalty.history', 'What happened')}</h3>
        {onCorrect && (
          <Button variant="outline" size="sm" onClick={onCorrect} data-testid="loyalty-correct">
            {t('loyalty.correct.action', 'Correct the balance')}
          </Button>
        )}
      </div>
      {first.error && (
        <p className="text-sm text-muted-foreground">
          {t('loyalty.historyFailed', 'What happened could not be loaded.')}{' '}
          <button type="button" className="text-link underline underline-offset-4" onClick={() => void first.refetch()}>
            {t('loyalty.tryAgain', 'Try again')}
          </button>
        </p>
      )}
      {first.data && rows.length === 0 && <p className="text-sm text-muted-foreground">{t('loyalty.historyEmpty', 'Nothing yet.')}</p>}
      <ul className="divide-y divide-border">
        {rows.map((entry) => (
          <li key={entry.id} className="flex min-h-12 flex-wrap items-center gap-x-4 gap-y-1 py-2" data-testid="loyalty-entry">
            <bdi dir="ltr" className={`w-16 shrink-0 font-mono tabular-nums ${entry.reversed ? 'text-muted-foreground line-through' : ''}`}>
              {entry.points < 0 ? '−' : '+'}
              {countText(entry.points)}
            </bdi>
            <span className="min-w-0 flex-1">
              <span className="block">
                {words(entry, name(entry.reward_names))}
                {entry.reversed && <span className="text-muted-foreground"> · {t('loyalty.wasUndone', 'undone')}</span>}
              </span>
              <span className="block text-sm text-muted-foreground">
                {dates.dateTime(entry.at)}
                {entry.by && (
                  <>
                    {' · '}
                    <UserText>{entry.by.name}</UserText>
                  </>
                )}
                {entry.note !== '' && (
                  <>
                    {' · '}
                    <UserText>{entry.note}</UserText>
                  </>
                )}
              </span>
            </span>
            {mayUndo(entry) && (
              <Button variant="outline" size="sm" disabled={busy !== null} loading={busy === `undo-${entry.id}`} onClick={() => onUndo(entry)} data-testid="loyalty-undo">
                <Icon name="undo" />
                {t('loyalty.undo', 'Undo')}
              </Button>
            )}
          </li>
        ))}
      </ul>
      {hasMore && (
        <Button variant="outline" size="sm" loading={loading} onClick={() => void loadMore()}>
          {t('loyalty.older', 'Show older')}
        </Button>
      )}
    </div>
  );
}
