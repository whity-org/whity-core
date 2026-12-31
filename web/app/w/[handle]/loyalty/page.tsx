'use client';

/**
 * Rewards (WHIT-1522, design section 41 and 45 §11, MK.29): what the customer
 * collected at this business. Each programme shows the code to say or show at
 * the counter, what they have, which reward is next and which are ready, what
 * expires next, and what happened lately. A live programme they aren't in yet
 * says what it gives, with Join. No staff names and no notes.
 *
 * Above them, the coupons the business gave them (WHIT-1552), such as a
 * referral's thank-you: the code to type when they pay, what it takes off and
 * until when; used and ended ones greyed, for a while.
 *
 * Below them, Invite a friend (WHIT-1551) when the business runs referrals.
 */

import { useState } from 'react';
import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { useCustomerArea } from '@/lib/customer-area';
import { navigateExternal } from '@/lib/external-navigate';
import { walletsHere, type PhoneWallet } from '@/lib/phone-wallet';
import { LoadState, Outcome, PageTitle, useAreaLoad, useLocalized } from '@/components/customer-area/area-parts';
import { useAreaRefusal } from '@/components/customer-area/use-area-refusal';
import { InviteFriend } from '@/components/customer-area/invite-friend';
import { StampRow } from '@/components/loyalty/stamp-row';
import { countText, nextReward, useCount, useEntryWords } from '@/components/loyalty/words';
import { UserText } from '@/components/ui/user-text';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@whity/ui/card';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';

type Loyalty = components['schemas']['CustomerAreaLoyalty'];
type Program = Loyalty['programs'][number];
type Coupon = components['schemas']['CustomerAreaCoupon'];

export default function CustomerLoyalty() {
  const t = useTranslation('customer');
  const { handle, reload } = useCustomerArea();
  const [state, retry] = useAreaLoad<Loyalty>(() => api.GET('/api/v1/customer-area/{handle}/loyalty', { params: { path: { handle } } }), [handle]);
  const [joined, setJoined] = useState<Loyalty | null>(null);
  const [given] = useAreaLoad<{ coupons?: Coupon[] }>(() => api.GET('/api/v1/customer-area/{handle}/coupons', { params: { path: { handle } } }), [handle]);
  const programs = state.kind === 'ready' ? (joined ?? state.data).programs : [];
  const coupons = given.kind === 'ready' ? (given.data.coupons ?? []) : [];
  // One filled Join on the page; the rest are outline.
  const first = programs.find((p) => p.account === null)?.id;

  return (
    <div className="space-y-5">
      <PageTitle>{t('tab.loyalty', 'Rewards')}</PageTitle>
      <LoadState state={state} onRetry={retry} />
      {coupons.length > 0 && <CouponList coupons={coupons} />}
      {state.kind === 'ready' && programs.length === 0 && coupons.length === 0 && (
        <Outcome icon="star" tone="muted" title={t('loyalty.none', 'Nothing to collect yet')} body={t('loyalty.noneBody', 'When the business gives stamps or points, yours will show here.')} />
      )}
      {programs.map((program) => (
        <ProgramCard
          key={program.id}
          handle={handle}
          program={program}
          wallets={(joined ?? (state.kind === 'ready' ? state.data : null))?.wallets ?? []}
          primary={program.id === first}
          onJoined={(data) => {
            setJoined(data);
            reload();
          }}
        />
      ))}
      <InviteFriend />
    </div>
  );
}

interface ProgramCardProps {
  handle: string;
  program: Program;
  wallets: PhoneWallet[];
  primary: boolean;
  onJoined: (data: Loyalty) => void;
}

function ProgramCard({ handle, program, wallets, primary, onJoined }: ProgramCardProps) {
  const t = useTranslation('customer');
  const refused = useAreaRefusal();
  const name = useLocalized();
  const count = useCount();
  const words = useEntryWords();
  const dates = useDateDisplay();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const { account, rewards, earn } = program;
  const balance = account?.balance ?? 0;
  const next = nextReward(rewards, balance);
  const goal = next ?? rewards[rewards.length - 1] ?? null;

  const join = async () => {
    setBusy(true);
    setProblem(null);
    try {
      const { data, error, response } = await api.POST('/api/v1/customer-area/{handle}/loyalty/{id}/join', { params: { path: { handle, id: program.id } }, body: {} as never });
      if (response.ok && data) onJoined((data as { data: Loyalty }).data);
      else setProblem(response.status === 409 ? t('loyalty.closed', 'Nobody can join this now.') : (refused(error, t('loyalty.joinFailed', 'You weren’t added. Try again.'))));
    } catch {
      setProblem(t('loyalty.joinFailed', 'You weren’t added. Try again.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Card className="text-sm" data-testid="customer-loyalty-card">
      <CardHeader>
        <CardTitle className="text-base font-semibold">
          <UserText>{name(program.names)}</UserText>
        </CardTitle>
        {program.descriptions && <UserText className="block text-muted-foreground">{name(program.descriptions)}</UserText>}
      </CardHeader>
      <CardContent className="space-y-5">
        {account ? (
          <>
            <div className="flex flex-wrap items-start justify-between gap-4">
              <div className="min-w-0 space-y-3">
                <p className="text-3xl font-semibold" data-testid="customer-loyalty-balance">
                  {count(program.kind, balance)}
                </p>
                {program.kind === 'stamps' && goal && <StampRow have={Math.min(balance, goal.cost)} of={goal.cost} />}
                {next ? (
                  <p className="text-muted-foreground">{t('loyalty.toNext', '{count} to go for {reward}', { count: count(program.kind, next.cost - balance), reward: name(next.names) })}</p>
                ) : (
                  goal && <p className="text-muted-foreground">{t('loyalty.enough', 'You have enough for every reward')}</p>
                )}
              </div>
              <div className="rounded-lg border border-border px-4 py-3 max-sm:w-full max-sm:text-center">
                <p className="text-sm text-muted-foreground">{t('loyalty.code', 'Show this code at the counter')}</p>
                <p dir="ltr" className="font-mono text-2xl font-medium tracking-widest" data-testid="customer-loyalty-code">
                  {account.code}
                </p>
              </div>
            </div>
            {program.status === 'paused' && (
              <Alert>
                <AlertDescription>{t('loyalty.paused', 'Nothing new is added for now. You can still use what you have.')}</AlertDescription>
              </Alert>
            )}
            {(account.tier || account.next_tier || account.expires_next) && (
              <ul className="space-y-1">
                {account.tier && <li>{t('loyalty.level', 'Your level: {name}', { name: name(account.tier.names) })}</li>}
                {account.next_tier && (
                  <li className="text-muted-foreground">
                    {t('loyalty.nextLevel', '{count} to go for the level {name}', { name: name(account.next_tier.names), count: count(program.kind, account.next_tier.from - account.lifetime) })}
                  </li>
                )}
                {account.expires_next && (
                  <li>{t('loyalty.expires', 'Use {count} by {date}', { count: count(program.kind, account.expires_next.points), date: dates.date(account.expires_next.on) ?? '' })}</li>
                )}
              </ul>
            )}
            <AddToWallet handle={handle} code={account.code} wallets={wallets} />
          </>
        ) : (
          earn && (
            <p>
              {t('loyalty.earn', 'You get {count} for each', { count: count(program.kind, earn.points) })} <Money minor={earn.per_amount_minor} currency={earn.currency} />
            </p>
          )
        )}

        {rewards.length > 0 && (
          <div className="space-y-2">
            <h3 className="font-semibold">{t('loyalty.rewards', 'What you can get')}</h3>
            <ul className="divide-y divide-border rounded-lg border border-border">
              {rewards.map((reward) => (
                <li key={reward.id} className="flex min-h-12 items-center gap-3 px-4 py-2" data-testid="customer-loyalty-reward">
                  <UserText className="min-w-0 flex-1 font-medium">{name(reward.names)}</UserText>
                  {reward.ready ? (
                    <Badge variant="success" icon="check">
                      {t('loyalty.ready', 'Ready')}
                    </Badge>
                  ) : (
                    <span className="text-sm text-muted-foreground">{count(program.kind, reward.cost)}</span>
                  )}
                </li>
              ))}
            </ul>
            {rewards.some((r) => r.ready) && <p className="text-sm text-muted-foreground">{t('loyalty.howReady', 'Ask for it at the counter and show your code.')}</p>}
          </div>
        )}

        {account && account.entries.length > 0 && (
          <div className="space-y-2">
            <h3 className="font-semibold">{t('loyalty.history', 'Lately')}</h3>
            <ul className="divide-y divide-border">
              {account.entries.map((entry) => (
                <li key={entry.id} className="flex min-h-12 items-center gap-4 py-2">
                  <span className="min-w-0 flex-1">
                    <span className="block">
                      {words(entry, name(entry.reward_names))}
                      {entry.reversed && <span className="text-muted-foreground"> · {t('loyalty.wasUndone', 'undone')}</span>}
                    </span>
                    <span className="block text-xs text-muted-foreground">{dates.date(entry.at)}</span>
                  </span>
                  <bdi dir="ltr" className={`font-mono tabular-nums ${entry.reversed ? 'text-muted-foreground line-through' : ''}`}>
                    {entry.points < 0 ? '−' : '+'}
                    {countText(entry.points)}
                  </bdi>
                </li>
              ))}
            </ul>
          </div>
        )}

        {problem && (
          <Alert variant="destructive" role="alert">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        {account === null && (
          <Button size="lg" variant={primary ? 'default' : 'outline'} loading={busy} onClick={() => void join()} className="max-sm:w-full" data-testid="customer-loyalty-join">
            {t('loyalty.join', 'Join')}
          </Button>
        )}
      </CardContent>
    </Card>
  );
}

/** The coupons given to them, the ones they can use first (WHIT-1552). */
function CouponList({ coupons }: { coupons: Coupon[] }) {
  const t = useTranslation('customer');
  const name = useLocalized();
  const dates = useDateDisplay();

  return (
    <Card className="text-sm" data-testid="customer-coupons">
      <CardHeader>
        <CardTitle className="text-base font-semibold">{t('coupons.title', 'Your coupons')}</CardTitle>
        <p className="text-muted-foreground">{t('coupons.how', 'Type the code when you pay. Each one is yours alone.')}</p>
      </CardHeader>
      <CardContent>
        <ul className="divide-y divide-border rounded-lg border border-border">
          {coupons.map((coupon) => {
            const live = coupon.state === 'live';
            return (
              <li key={coupon.code} className={`flex min-h-12 flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 ${live ? '' : 'text-muted-foreground'}`} data-testid="customer-coupon">
                <span className="min-w-0 flex-1">
                  <UserText className="block font-medium">{name(coupon.names)}</UserText>
                  <span className="block">
                    {coupon.percent_bp !== null ? (
                      t('coupons.percent', '{percent}% off', { percent: String(coupon.percent_bp / 100) })
                    ) : (
                      <>
                        <Money minor={coupon.amount_minor ?? 0} currency={coupon.currency} /> {t('coupons.off', 'off')}
                      </>
                    )}
                    {coupon.min_subtotal_minor !== null && (
                      <>
                        {' · '}
                        {t('coupons.minimum', 'on orders from')} <Money minor={coupon.min_subtotal_minor} currency={coupon.currency} />
                      </>
                    )}
                    {coupon.single_use && ` · ${t('coupons.once', 'once')}`}
                  </span>
                  {live && coupon.expires_at && <span className="block text-xs text-muted-foreground">{t('coupons.until', 'Use it by {date}', { date: dates.date(coupon.expires_at) ?? '' })}</span>}
                </span>
                {live ? (
                  <bdi dir="ltr" className="font-mono text-lg font-medium tracking-widest" data-testid="customer-coupon-code">
                    {coupon.code}
                  </bdi>
                ) : (
                  <Badge variant="outline">{coupon.state === 'used' ? t('coupons.used', 'Used') : t('coupons.ended', 'Ended')}</Badge>
                )}
              </li>
            );
          })}
        </ul>
      </CardContent>
    </Card>
  );
}

/** The card in the phone's own wallet, where it shows what they have now (WHIT-1525). */
function AddToWallet({ handle, code, wallets }: { handle: string; code: string; wallets: PhoneWallet[] }) {
  const t = useTranslation('customer');
  const [busy, setBusy] = useState<PhoneWallet | null>(null);
  const [failed, setFailed] = useState(false);
  const { here, onPhone } = walletsHere(wallets);

  const add = async (wallet: PhoneWallet) => {
    setBusy(wallet);
    setFailed(false);
    try {
      const { data, response } = await api.POST('/api/v1/customer-area/{handle}/loyalty/wallet', { params: { path: { handle } }, body: { code, wallet } });
      if (response.ok && data) navigateExternal(data.data.url);
      else setFailed(true);
    } catch {
      setFailed(true);
    } finally {
      setBusy(null);
    }
  };

  if (here.length === 0 && (onPhone || wallets.length === 0)) return null;
  return (
    <div className="space-y-2" data-testid="customer-loyalty-wallet">
      {here.length > 0 ? (
        <div className="flex flex-wrap gap-2">
          {here.map((wallet) => (
            <Button key={wallet} size="lg" variant="outline" loading={busy === wallet} disabled={busy !== null} onClick={() => void add(wallet)} className="max-sm:w-full" data-testid={`customer-loyalty-wallet-${wallet}`}>
              {wallet === 'apple' ? t('loyalty.addApple', 'Add to Apple Wallet') : t('loyalty.addGoogle', 'Add to Google Wallet')}
            </Button>
          ))}
        </div>
      ) : (
        <p className="text-muted-foreground">{t('loyalty.walletOnPhone', 'Open this page on your phone to add the card to its wallet.')}</p>
      )}
      {failed && (
        <Alert variant="destructive" role="alert">
          <AlertDescription>{t('loyalty.walletFailed', 'The card wasn’t made. Try again in a few minutes.')}</AlertDescription>
        </Alert>
      )}
    </div>
  );
}
