'use client';

/**
 * Invite a friend (WHIT-1551), on the Rewards tab of a customer's area: what
 * each side gets and what the friend has to do, the customer's own link and
 * code, and ways to pass it on: share (the phone's own sheet, or WhatsApp),
 * copy, and a QR code to show across the counter. How many friends joined and
 * how many earned them a perk, with no friend's name.
 *
 * Hidden when the business doesn't run referrals, and for people who work
 * there, who never earn.
 */

import { useState } from 'react';
import QRCode from 'react-qr-code';
import type { components } from '@whity/api-client';
import { api } from '@/lib/api/client';
import { useCustomerArea } from '@/lib/customer-area';
import { usePerkText } from '@/components/loyalty/referral-words';
import { countText } from '@/components/loyalty/words';
import { useAreaLoad } from './area-parts';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@whity/ui/card';
import { moneyText } from '@whity/ui/money/currency';
import { useTranslation } from '@whity/features/i18n';

type Referral = components['schemas']['CustomerAreaReferral'];

export function InviteFriend() {
  const t = useTranslation('customer');
  const perk = usePerkText();
  const { handle, phase } = useCustomerArea();
  const [state] = useAreaLoad<Referral>(() => api.GET('/api/v1/customer-area/{handle}/referral', { params: { path: { handle } } }), [handle]);
  const [qr, setQr] = useState(false);
  const [copied, setCopied] = useState(false);
  if (state.kind !== 'ready' || !state.data.enabled || state.data.staff || !state.data.code || !state.data.link) return null;

  const r = state.data;
  const business = phase.kind === 'ready' ? phase.area.workspace.name : '';
  const link = typeof window === 'undefined' ? (r.link ?? '') : window.location.origin + r.link;
  const yours = perk(r.referrer_perk, r.currency);
  const theirs = perk(r.friend_perk, r.currency);
  const message = t('invite.message', 'Join me at {business}: {link}', { business, link });

  const share = async () => {
    if (typeof navigator !== 'undefined' && typeof navigator.share === 'function') {
      try {
        await navigator.share({ text: message });
        return;
      } catch {
        // They closed the sheet: nothing to do.
        return;
      }
    }
    window.open(`https://wa.me/?text=${encodeURIComponent(message)}`, '_blank', 'noopener,noreferrer');
  };
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(link);
      setCopied(true);
    } catch {
      setCopied(false);
    }
  };

  return (
    <Card className="text-sm" data-testid="customer-invite-friend">
      <CardHeader>
        <CardTitle className="text-base font-semibold">{t('invite.title', 'Invite a friend')}</CardTitle>
      </CardHeader>
      <CardContent className="space-y-4">
        <ul className="space-y-1">
          {yours && <li>{t('invite.yours', 'You get {perk}', { perk: yours })}</li>}
          {theirs && <li>{t('invite.theirs', 'Your friend gets {perk}', { perk: theirs })}</li>}
        </ul>
        <p className="text-muted-foreground">
          {r.min_amount_minor > 0
            ? t('invite.howMin', 'When they join with your link and spend {amount} or more within {days} days.', {
                amount: moneyText(r.min_amount_minor, r.currency),
                days: countText(r.qualify_days),
              })
            : t('invite.how', 'When they join with your link and buy something within {days} days.', { days: countText(r.qualify_days) })}
        </p>

        <div className="rounded-lg border border-border px-4 py-3">
          <p className="text-sm text-muted-foreground">{t('invite.code', 'Or they say this code at the counter')}</p>
          <p dir="ltr" className="font-mono text-2xl font-medium tracking-widest" data-testid="customer-invite-code">
            {r.code}
          </p>
        </div>

        <div className="flex flex-wrap gap-2">
          <Button variant="outline" onClick={() => void share()} data-testid="customer-invite-share">
            {t('invite.share', 'Share')}
          </Button>
          <Button variant="outline" onClick={() => void copy()} data-testid="customer-invite-copy">
            {copied ? t('invite.copied', 'Link copied') : t('invite.copy', 'Copy link')}
          </Button>
          <Button variant="outline" onClick={() => setQr((on) => !on)} aria-expanded={qr}>
            {qr ? t('invite.hideQr', 'Hide QR code') : t('invite.showQr', 'Show QR code')}
          </Button>
        </div>
        {qr && (
          <QRCode
            value={link}
            size={168}
            bgColor="#FFFFFF"
            fgColor="#000000"
            className="rounded p-3"
            style={{ background: '#FFFFFF', boxSizing: 'content-box' }}
            aria-label={t('invite.qrLabel', 'QR code of your invite link')}
          />
        )}

        {(r.joined > 0 || r.rewarded > 0) && (
          <p data-testid="customer-invite-counts">
            {t('invite.counts', 'Friends who joined: {joined}. Friends who bought: {rewarded}.', { joined: countText(r.joined), rewarded: countText(r.rewarded) })}
          </p>
        )}
      </CardContent>
    </Card>
  );
}
