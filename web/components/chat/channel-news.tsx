'use client';

/**
 * What Whity itself posts in a channel (design section 47 §6, WHIT-1504): the
 * words of each event in the reader's language, and where the people who look
 * after a channel choose them. The post says only what happened; the card under
 * it is the server's, for the person reading.
 */

import { useCallback, useEffect, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { Skeleton } from '@whity/ui/skeleton';
import { useTranslation, type TranslateFn } from '@whity/features/i18n';
import { channelLabel } from '@/lib/chat-format';
import type { ChatChannelEvent } from '@/lib/chat-wire';
import { chatErrorText, type ChatApi } from './chat-api';

function eventWords(name: string, t: TranslateFn): string | null {
  switch (name) {
    case 'lead.created':
      return t('news.leadCreated', 'New lead');
    case 'deal.created':
      return t('news.dealCreated', 'New deal');
    case 'deal.won':
      return t('news.dealWon', 'Deal won');
    case 'deal.lost':
      return t('news.dealLost', 'Deal lost');
    case 'quote.sent':
      return t('news.quoteSent', 'Quote sent');
    case 'quote.accepted':
      return t('news.quoteAccepted', 'Quote accepted');
    case 'quote.declined':
      return t('news.quoteDeclined', 'Quote declined');
    case 'proposal.sent':
      return t('news.proposalSent', 'Proposal sent');
    case 'proposal.phase_accepted':
      return t('news.phaseAccepted', 'Proposal phase accepted');
    case 'proposal.phase_declined':
      return t('news.phaseDeclined', 'Proposal phase declined');
    case 'invoice.issued':
      return t('news.invoiceIssued', 'Invoice issued');
    case 'invoice.paid':
      return t('news.invoicePaid', 'Invoice paid');
    case 'bill.recorded':
      return t('news.billRecorded', 'Supplier bill recorded');
    case 'bill.paid':
      return t('news.billPaid', 'Supplier bill paid');
    case 'item.low':
      return t('news.itemLow', 'Item running low');
    case 'purchase_order.approved':
      return t('news.orderApproved', 'Purchase order approved');
    case 'purchase_order.received':
      return t('news.orderReceived', 'Purchase order received');
    default:
      return null;
  }
}

/** What a message says: a Whity event in the reader's language, anything else as it was written. */
export function messageWords(m: { body: string; posted?: string | null }, t: TranslateFn): string {
  return (m.posted ? eventWords(m.posted, t) : null) ?? m.body;
}

export function ChannelNewsDialog({ chat, api, onClose }: { chat: { id: number; title: string }; api: ChatApi; onClose: () => void }) {
  const t = useTranslation('chat');
  const [list, setList] = useState<ChatChannelEvent[] | null>(null);
  const [on, setOn] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(
    () =>
      api.channelEvents(chat.id).then(
        (found) => {
          setList(found);
          setOn(found.filter((e) => e.on).map((e) => e.name));
        },
        () => setFailed(true)
      ),
    [api, chat.id]
  );
  useEffect(() => {
    void load();
  }, [load]);

  const save = async () => {
    setBusy(true);
    setError(null);
    try {
      await api.setChannelEvents(chat.id, on);
      onClose();
    } catch (e) {
      setError(chatErrorText(e, '') || t('error.generic', 'Something went wrong with Chat. Please try again.'));
      setBusy(false);
    }
  };
  const groups = [
    { key: 'sales', title: t('news.sales', 'Sales') },
    { key: 'money', title: t('news.money', 'Money') },
    { key: 'stock', title: t('news.stock', 'Stock and buying') },
  ].map((g) => ({ ...g, events: (list ?? []).filter((e) => e.group === g.key) }));

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="sm:max-w-[36rem]" closeLabel={t('action.close', 'Close')}>
        <DialogHeader>
          <DialogTitle>{t('news.title', 'What Whity posts here')}</DialogTitle>
          <DialogDescription dir="auto" className="text-start">
            {channelLabel(chat.title)}
          </DialogDescription>
        </DialogHeader>
        {failed ? (
          <div className="grid justify-items-start gap-3">
            <p role="alert">{t('news.failed', 'The list didn’t load.')}</p>
            <Button
              type="button"
              variant="outline"
              onClick={() => {
                setFailed(false);
                void load();
              }}
            >
              {t('news.again', 'Try again')}
            </Button>
          </div>
        ) : list === null ? (
          <Skeleton className="h-40 w-full" />
        ) : list.length === 0 ? (
          <p className="text-muted-foreground">{t('news.none', 'There is nothing you can choose. You can pick news only about things you can see yourself, such as deals or invoices.')}</p>
        ) : (
          <form
            className="grid min-w-0 grid-cols-[minmax(0,1fr)] gap-4"
            onSubmit={(e) => {
              e.preventDefault();
              void save();
            }}
          >
            <p className="text-sm text-muted-foreground">
              {t('news.about', 'Everyone in the channel sees that it happened. Only people who can open the record see what is in it.')}
            </p>
            {groups.map(
              (g) =>
                g.events.length > 0 && (
                  <fieldset key={g.key} className="min-w-0">
                    <legend className="mb-1 text-sm font-semibold">{g.title}</legend>
                    <div className="grid sm:grid-cols-2 sm:gap-x-4">
                      {g.events.map((e) => (
                        <label key={e.name} className="flex min-h-10 items-center gap-2.5 max-sm:min-h-12">
                          <Checkbox
                            checked={on.includes(e.name)}
                            onCheckedChange={(v) => setOn((now) => (v === true ? [...now, e.name] : now.filter((n) => n !== e.name)))}
                          />
                          {eventWords(e.name, t) ?? e.name}
                        </label>
                      ))}
                    </div>
                  </fieldset>
                )
            )}
            <p className="text-sm text-muted-foreground">{t('news.limit', 'When a lot happens at once, such as an import, 60 posts a minute go through.')}</p>
            {error !== null && (
              <p role="alert" className="text-sm text-error-text">
                {error}
              </p>
            )}
            <DialogFooter>
              <Button type="submit" loading={busy}>
                {t('news.save', 'Save')}
              </Button>
            </DialogFooter>
          </form>
        )}
      </DialogContent>
    </Dialog>
  );
}
