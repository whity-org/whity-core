'use client';

/**
 * Settings › Selling on a platform (design section 45 §4.2, §4.3, MK.4-MK.6): a
 * workspace's own place on somebody else's platform.
 *
 * - Invitations: what each platform offers, to accept exactly as read or decline.
 * - Its place: status, plan, commission, limits, and paying for the plan on the
 *   payment provider's page. Coming back from there asks the provider again.
 * - Leaving, or taking back an application.
 * - A plan that could not be ended when it left is named, with a way to ask again.
 *
 * Running a platform of its own is the other side, under Operations › Platform.
 */

import { useCallback, useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { BasisPoints, Fact, PaymentState, PlanLimits, PlanPrice, Problem, VendorStatusBadge, useLocalName, usePlatformErrorText } from '@/components/platform/bits';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { PLATFORM_MEMBERSHIP, PLATFORM_READ, platformApi, type PlatformMembership, type PlatformPlace } from '@/lib/platform/api';
import { useToast } from '@/lib/toast-context';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon } from '@whity/ui/icon';

const PAGE = '/admin/settings/platform';

export default function PlatformMembershipPage() {
  const t = useTranslation('admin');
  const { has, loading } = useCapabilities();
  const mayJoin = has(PLATFORM_MEMBERSHIP);
  const area = t('marketplace.membershipArea', 'selling on a platform');
  const membership = useFetch(() => (mayJoin ? platformApi.membership() : Promise.resolve(null)), [mayJoin]);

  if (!loading && !mayJoin && !has(PLATFORM_READ)) return <NoAccess area={area} permission={PLATFORM_MEMBERSHIP} />;

  return (
    <div className="max-w-3xl space-y-6 pb-16">
      <AdminHeader
        title={t('marketplace.membership.title', 'Selling on a platform')}
        description={t('marketplace.membership.description', 'Sell on another business’s platform and keep this workspace, its stock, money and customers your own.')}
      />
      {membership.error ? (
        <LoadProblem forbidden={membership.forbidden} message={t('marketplace.error.membership', 'Your place could not be loaded.')} onRetry={() => void membership.refetch()} area={area} />
      ) : loading || (mayJoin && membership.data === null) ? (
        <div className="h-40 animate-pulse rounded-lg bg-muted" aria-busy="true" />
      ) : (
        membership.data && <Places first={membership.data} />
      )}
      {has(PLATFORM_READ) && (
        <Link href="/platform" className="flex min-h-12 items-center gap-3 rounded-lg border border-border bg-card px-4 py-3 hover:bg-muted" data-testid="own-platform">
          <Icon name="store" size={20} className="text-muted-foreground" />
          <span className="min-w-0 flex-1">
            <span className="block font-medium">{t('marketplace.own.title', 'Your own platform')}</span>
            <span className="block text-sm text-muted-foreground">{t('marketplace.start.description', 'Let other workspaces sell under your name, on your terms.')}</span>
          </span>
          <Icon name="chevron-right" size={18} className="text-muted-foreground" />
        </Link>
      )}
    </div>
  );
}

function Places({ first }: { first: PlatformMembership }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const router = useRouter();
  const search = useSearchParams();
  const toast = useToast();
  const errorText = usePlatformErrorText();
  const [now, setNow] = useState(first);
  const [busy, setBusy] = useState<string | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const { current, invitations, last } = now;

  const act = useCallback(
    async (what: string, work: () => Promise<PlatformMembership>, done?: string) => {
      setBusy(what);
      setProblem(null);
      try {
        setNow(await work());
        if (done) toast.addToast(done, 'success');
      } catch (e) {
        setProblem(errorText(e));
        // What was refused has usually changed: show it as it is now.
        platformApi.membership().then(setNow, () => undefined);
      } finally {
        setBusy(null);
      }
    },
    [errorText, toast]
  );

  // Back from the payment page: the notification may not be here yet, so ask.
  const returned = search.has('checkout');
  const asked = useRef(false);
  useEffect(() => {
    if (!returned || asked.current) return;
    asked.current = true;
    void act('refresh', platformApi.refreshPayment);
    router.replace(PAGE);
  }, [returned, act, router]);

  const pay = async () => {
    setBusy('pay');
    setProblem(null);
    try {
      window.location.assign((await platformApi.pay()).url);
    } catch (e) {
      setProblem(errorText(e));
      setBusy(null);
    }
  };
  const refresh = () => act('refresh', platformApi.refreshPayment);

  return (
    <div className="space-y-6">
      <Problem>{problem}</Problem>
      {now.still_charged.length > 0 && (
        <Alert variant="destructive" data-testid="still-charged">
          <AlertDescription className="space-y-3">
            <p>
              {t('marketplace.stillCharged', 'These plans could not be ended yet, so they may still be charged: {plans}. We try again every day.', {
                plans: now.still_charged.map((one) => `${name(one.plan)} (${name(one.platform)})`).join(t('marketplace.comma', ', ')),
              })}
            </p>
            <Button variant="outline" size="sm" loading={busy === 'refresh'} onClick={() => void refresh()}>
              {t('marketplace.stillChargedRetry', 'Try now')}
            </Button>
          </AlertDescription>
        </Alert>
      )}

      {current && (
        <CurrentPlace
          place={current}
          payment={now.payment}
          busy={busy}
          onPay={() => void pay()}
          onRefresh={() => void refresh()}
          onLeave={() => act('leave', platformApi.leave, current.status === 'applied' ? t('marketplace.leave.tookBack', 'Application taken back.') : t('marketplace.leave.left', 'You have left the platform.'))}
        />
      )}

      {invitations.length > 0 && (
        <section className="space-y-3" aria-labelledby="invitations-title">
          <h2 id="invitations-title" className="text-lg font-semibold">
            {t('marketplace.invitations', 'Invitations')}
          </h2>
          {invitations.map((place, index) => (
            <Invitation
              key={place.id}
              place={place}
              // One main button on the page: the first invitation's, when nothing is being sold yet.
              main={index === 0 && current === null}
              taken={current !== null}
              busy={busy === `invitation-${place.id}`}
              onAccept={() => act(`invitation-${place.id}`, () => platformApi.accept(place.id, place.terms), t('marketplace.accept.done', 'You can sell there now.'))}
              onDecline={() => act(`invitation-${place.id}`, () => platformApi.decline(place.id), t('marketplace.decline.done', 'Invitation declined.'))}
            />
          ))}
        </section>
      )}

      {current === null && invitations.length === 0 && (
        <EmptyState
          icon={<Icon name="store" size={24} />}
          title={t('marketplace.membership.empty', 'This workspace isn’t on a platform')}
          description={t('marketplace.membership.emptyHint', 'Open the page a platform shares with you, such as whity.dev/@example-market/sell, and apply there. Invitations show here.')}
          data-testid="membership-empty"
        />
      )}
      {current === null && last && <LastPlace place={last} />}
    </div>
  );
}

/** What a platform offers: plan, commission and limits. */
function Offer({ place }: { place: PlatformPlace }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  return (
    <>
      <Fact label={t('marketplace.column.plan', 'Plan')}>
        {place.plan ? (
          <>
            <span dir="auto" className="block">
              {name(place.plan.name)}
            </span>
            <span className="text-sm font-normal text-muted-foreground">
              <PlanPrice plan={place.plan} />
            </span>
          </>
        ) : (
          t('marketplace.terms.noPlan', 'No plan')
        )}
      </Fact>
      <Fact label={t('marketplace.offer.commission', 'The platform keeps')}>
        <BasisPoints value={place.commission_bp} /> <span className="text-sm font-normal text-muted-foreground">{t('marketplace.offer.ofSales', 'of each sale there')}</span>
      </Fact>
      {place.plan && (
        <Fact label={t('marketplace.plan.limits', 'Limits')}>
          <PlanLimits limits={place.plan.limits} />
        </Fact>
      )}
    </>
  );
}

function PlaceTitle({ place }: { place: PlatformPlace }) {
  const name = useLocalName();
  return (
    <>
      <CardTitle className="flex flex-wrap items-center gap-3">
        <span dir="auto">{name(place.platform.name)}</span>
        <VendorStatusBadge status={place.status} />
      </CardTitle>
      <CardDescription>
        <bdi dir="ltr">@{place.platform.handle}</bdi>
      </CardDescription>
    </>
  );
}

function CurrentPlace({
  place,
  payment,
  busy,
  onPay,
  onRefresh,
  onLeave,
}: {
  place: PlatformPlace;
  payment: PlatformMembership['payment'];
  busy: string | null;
  onPay: () => void;
  onRefresh: () => void;
  onLeave: () => Promise<void>;
}) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const [leaving, setLeaving] = useState(false);
  const platform = name(place.platform.name);
  const applied = place.status === 'applied';
  const status = applied
    ? t('marketplace.place.applied', 'A person there is looking at your application. You hear when it is decided.')
    : place.status === 'suspended'
      ? t('marketplace.place.suspended', 'You can’t sell there until the platform lets you back.')
      : t('marketplace.place.approved', 'You can sell there.');

  return (
    <Card data-testid="membership-current">
      <CardHeader>
        <PlaceTitle place={place} />
      </CardHeader>
      <CardContent className="space-y-5">
        <p>{status}</p>
        {place.reason && place.status === 'suspended' && (
          <Alert>
            <AlertDescription>
              <UserText className="whitespace-pre-line">{place.reason}</UserText>
            </AlertDescription>
          </Alert>
        )}
        {!applied && (
          <dl className="grid gap-4 sm:grid-cols-2">
            <Offer place={place} />
            {payment && (
              <Fact label={t('marketplace.column.payment', 'Payment')}>
                <PaymentState payment={payment} />
              </Fact>
            )}
          </dl>
        )}
        {payment?.can_pay && <p className="text-sm text-muted-foreground">{t('marketplace.pay.hint', 'You pay {platform} on the payment provider’s page, and come back here.', { platform })}</p>}
        <div className="flex flex-wrap gap-2">
          {payment?.can_pay && (
            <Button loading={busy === 'pay'} disabled={busy !== null} onClick={onPay} data-testid="membership-pay">
              {t('marketplace.pay.action', 'Pay for the plan')}
            </Button>
          )}
          {payment && payment.status !== 'paid' && (
            <Button variant="outline" loading={busy === 'refresh'} disabled={busy !== null} onClick={onRefresh} data-testid="membership-refresh">
              {t('marketplace.pay.refresh', 'I have paid, check again')}
            </Button>
          )}
          <Button variant="outline" disabled={busy !== null} onClick={() => setLeaving(true)} data-testid="membership-leave">
            {applied ? t('marketplace.leave.takeBack', 'Take back the application') : t('marketplace.leave.action', 'Leave the platform')}
          </Button>
        </div>
      </CardContent>
      <ConfirmAction
        open={leaving}
        onOpenChange={setLeaving}
        title={applied ? t('marketplace.leave.takeBackTitle', 'Take back your application to {platform}?', { platform }) : t('marketplace.leave.title', 'Leave {platform}?', { platform })}
        description={
          applied
            ? t('marketplace.leave.takeBackBody', 'You can apply again later.')
            : t('marketplace.leave.body', 'You stop selling there now. What you paid for your plan isn’t given back, and it won’t renew. To come back you apply again, and a person there decides.')
        }
        confirmLabel={applied ? t('marketplace.leave.takeBack', 'Take back the application') : t('marketplace.leave.action', 'Leave the platform')}
        cancelLabel={t('action.cancel', 'Cancel')}
        onConfirm={async () => {
          await onLeave();
          setLeaving(false);
        }}
      />
    </Card>
  );
}

function Invitation({
  place,
  main,
  taken,
  busy,
  onAccept,
  onDecline,
}: {
  place: PlatformPlace;
  main: boolean;
  taken: boolean;
  busy: boolean;
  onAccept: () => void;
  onDecline: () => void;
}) {
  const t = useTranslation('admin');
  return (
    <Card data-testid={`invitation-${place.id}`}>
      <CardHeader>
        <PlaceTitle place={place} />
      </CardHeader>
      <CardContent className="space-y-5">
        <dl className="grid gap-4 sm:grid-cols-2">
          <Offer place={place} />
        </dl>
        <p className="text-sm text-muted-foreground">
          {taken
            ? t('marketplace.accept.taken', 'You can be on one platform at a time. Leave the one you are on to accept this.')
            : t('marketplace.accept.hint', 'By accepting, your workspace agrees to this. The platform sees your name, @handle and what you sell there, never your books, staff or customers.')}
        </p>
        <div className="flex flex-wrap gap-2">
          <Button variant={main ? 'default' : 'outline'} disabled={taken || busy} loading={busy} onClick={onAccept} data-testid={`invitation-accept-${place.id}`}>
            {t('marketplace.accept.action', 'Accept')}
          </Button>
          <Button variant="outline" disabled={busy} onClick={onDecline} data-testid={`invitation-decline-${place.id}`}>
            {t('marketplace.decline.action', 'Decline')}
          </Button>
        </div>
      </CardContent>
    </Card>
  );
}

/** The last place that ended: refused, removed or left, with the reason. */
function LastPlace({ place }: { place: PlatformPlace }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const dates = useDateDisplay();
  const platform = name(place.platform.name);
  return (
    <section className="space-y-2 rounded-lg border border-border bg-card p-5" data-testid="membership-last">
      <h2 className="font-semibold">
        {place.status === 'refused' ? t('marketplace.last.refused', '{platform} refused your application', { platform }) : t('marketplace.last.left', 'You were on {platform}', { platform })}
      </h2>
      {place.decided_at && <p className="text-sm text-muted-foreground">{dates.date(place.decided_at)}</p>}
      {place.reason && <UserText className="block whitespace-pre-line">{place.reason}</UserText>}
    </section>
  );
}
