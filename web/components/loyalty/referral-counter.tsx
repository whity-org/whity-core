'use client';

/**
 * Referrals at the counter (WHIT-1551), on a customer's loyalty page: the code
 * they can share, who invited them and whom they invited, and a box for the
 * code a new customer brought from a friend. A refused code says why in plain
 * words; an unknown and an expired code read the same.
 */

import { useState } from 'react';
import { useReferralReason, useReferralStatus } from '@/components/loyalty/referral-words';
import { useLoyaltyError } from '@/components/loyalty/staff-bits';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { useFetch } from '@/hooks/useFetch';
import { referralsApi } from '@/lib/loyalty/referrals';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { useTranslation } from '@whity/features/i18n';

export function ReferralCounter({ contactId, customer, canWrite }: { contactId: number; customer: string; canWrite: boolean }) {
  const t = useTranslation('admin');
  const reason = useReferralReason();
  const status = useReferralStatus();
  const errorText = useLoyaltyError();
  const { addToast } = useToast();
  const settings = useFetch(() => referralsApi.settings(), []);
  const enabled = settings.data?.enabled === true;
  const mine = useFetch(() => (enabled ? referralsApi.list({ contactId }) : Promise.resolve(null)), [enabled, contactId]);
  const code = useFetch(() => (enabled ? referralsApi.code(contactId) : Promise.resolve(null)), [enabled, contactId]);
  const [typed, setTyped] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  if (!enabled) return null;
  const rows = mine.data?.data ?? [];
  const invitedBy = rows.find((r) => r.friend.contact_id === contactId) ?? null;
  const friends = rows.filter((r) => r.referrer.contact_id === contactId);

  const add = async () => {
    if (typed.trim() === '') {
      setProblem(t('referral.counter.typeCode', 'Type the code their friend gave them.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      const outcome = await referralsApi.attach(contactId, typed.trim());
      if (outcome.result === 'joined') {
        setTyped('');
        addToast(t('referral.counter.added', 'Added. When {customer} buys, both get their perks.', { customer }), 'success');
        mine.refetch();
      } else {
        setProblem(reason(outcome.reason));
      }
    } catch (e) {
      setProblem(errorText(e));
    } finally {
      setBusy(false);
    }
  };

  const copy = async (text: string) => {
    try {
      await navigator.clipboard.writeText(text);
      addToast(t('referral.counter.copied', 'Copied.'), 'success');
    } catch {
      // Nothing to do: the code is on the screen to read out.
    }
  };

  return (
    <section className="space-y-4 rounded-lg border border-border bg-card p-5" aria-labelledby="referral-counter" data-testid="referral-counter">
      <h2 id="referral-counter" className="font-semibold">
        {t('referral.counter.title', 'Invite a friend')}
      </h2>

      {code.data && (
        <div className="flex flex-wrap items-center gap-3">
          <span className="text-sm text-muted-foreground">{t('referral.counter.theirCode', 'Their code to share')}</span>
          <bdi dir="ltr" className="font-mono text-lg tracking-widest" data-testid="referral-code">
            {code.data.code}
          </bdi>
          <Button variant="outline" size="sm" onClick={() => code.data && void copy(window.location.origin + code.data.link)}>
            {t('referral.counter.copyLink', 'Copy link')}
          </Button>
        </div>
      )}

      {invitedBy && (
        <p data-testid="referral-invited-by">
          {t('referral.counter.invitedBy', 'Invited by {referrer}.', { referrer: invitedBy.referrer.name })} <span className="text-muted-foreground">{status(invitedBy.status, invitedBy.awaiting_approval)}</span>
        </p>
      )}
      {friends.length > 0 && (
        <div className="space-y-1">
          <p className="text-sm text-muted-foreground">{t('referral.counter.friends', 'Friends they invited')}</p>
          <ul className="space-y-1">
            {friends.map((f) => (
              <li key={f.id} className="flex flex-wrap justify-between gap-2">
                <UserText>{f.friend.name}</UserText>
                <span className="text-muted-foreground">{status(f.status, f.awaiting_approval)}</span>
              </li>
            ))}
          </ul>
        </div>
      )}

      {canWrite && invitedBy === null && (
        <form
          className="flex flex-wrap items-end gap-3"
          onSubmit={(e) => {
            e.preventDefault();
            void add();
          }}
        >
          <div className="w-56">
            <Input
              id="referral-friend-code"
              dir="ltr"
              autoComplete="off"
              maxLength={20}
              label={t('referral.counter.friendCode', 'A friend’s code')}
              value={typed}
              onChange={(e) => setTyped(e.target.value.toUpperCase())}
            />
          </div>
          <Button type="submit" variant="outline" disabled={busy} data-testid="referral-attach">
            {t('referral.counter.add', 'Add code')}
          </Button>
        </form>
      )}
      {problem && (
        <Alert variant="destructive" role="alert">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
    </section>
  );
}
