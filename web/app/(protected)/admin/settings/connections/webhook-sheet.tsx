'use client';

import { useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { Input } from '@/components/ui/input';
import { useEventWords } from '@/components/chat/event-words';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { CopyBlock } from '@whity/ui/copy-block';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@whity/ui/sheet';
import { Skeleton } from '@whity/ui/skeleton';
import { useTranslation } from '@whity/features/i18n';
import { usePhoneWidth } from '../data-feed/feed-shared';
import { webhookRefusal, type Webhook, type WebhookEvent } from './webhooks-shared';

/**
 * Make or change a webhook (WHIT-1505, design section 46 §4): a name, the
 * address, what it is told about, and how much is sent; then, for a new one, its
 * secret, once.
 *
 * A person can choose only events about records they can see; the server checks
 * it again when each one is sent. Mount it to open it, so it always starts from
 * the webhook as it is. A side sheet on a computer, a bottom sheet on a phone.
 */
export function WebhookSheet({
  webhook = null,
  onClose,
  onSaved,
}: {
  webhook?: Webhook | null;
  /** With the new webhook's id when its secret was shown and they are done. */
  onClose: (made?: number) => void;
  onSaved: () => void;
}) {
  const t = useTranslation('admin');
  const { words, groups } = useEventWords();
  const phone = usePhoneWidth();
  const [name, setName] = useState(webhook?.name ?? '');
  const [url, setUrl] = useState(webhook?.url ?? '');
  const [chosen, setChosen] = useState<string[]>(webhook?.events ?? []);
  const [full, setFull] = useState(webhook?.full_record ?? false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [made, setMade] = useState<{ id: number; secret: string } | null>(null);

  const events = useFetch<WebhookEvent[]>(async () => {
    const response = await apiFetch('/api/v1/connections/webhooks/events');
    if (!response.ok) throw new Error('not loaded');
    return ((await response.json()) as { data: WebhookEvent[] }).data;
  }, []);
  const notAll = (events.data ?? []).some((event) => !event.can_choose);

  const save = async () => {
    setSaving(true);
    setError(null);
    const failed = webhook === null ? t('webhooks.new.failed', 'The webhook could not be made. Try again.') : t('webhooks.edit.failed', 'The webhook could not be changed. Try again.');
    try {
      const response = await apiFetch(`/api/v1/connections/webhooks${webhook === null ? '' : `/${webhook.id}`}`, {
        method: webhook === null ? 'POST' : 'PATCH',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ name: name.trim(), url: url.trim(), events: chosen, full_record: full }),
      });
      if (!response.ok) {
        setError(
          response.status === 409
            ? t('webhooks.refused.most', 'This workspace has as many webhooks as it can. Delete one you no longer use first.')
            : await webhookRefusal(response, failed, t)
        );
        return;
      }
      onSaved();
      if (webhook !== null) {
        onClose();
        return;
      }
      const { id, secret } = ((await response.json()) as { data: { id: number; secret: string } }).data;
      setMade({ id, secret });
    } catch {
      setError(failed);
    } finally {
      setSaving(false);
    }
  };

  return (
    <Sheet open onOpenChange={(open) => !open && onClose()}>
      <SheetContent
        side={phone ? 'bottom' : 'right'}
        closeLabel={t('connections.new.close', 'Close')}
        className={
          phone
            ? 'max-h-[90dvh] overflow-y-auto rounded-t-2xl pb-[calc(1.25rem+env(safe-area-inset-bottom))]'
            : 'w-full overflow-y-auto sm:max-w-xl'
        }
        data-testid="webhook-sheet"
      >
        <SheetHeader>
          <SheetTitle>
            {made !== null
              ? t('webhooks.made.title', 'Your webhook is ready')
              : webhook === null
                ? t('webhooks.new.title', 'New webhook')
                : t('webhooks.edit.title', 'Change the webhook')}
          </SheetTitle>
          <SheetDescription>
            {made !== null
              ? t('webhooks.made.description', 'Put this secret in the program, so it can check that what it gets really comes from {product}.')
              : webhook === null
                ? t('webhooks.new.description', '{product} tells the program at this address as soon as something you choose happens.')
                : t('webhooks.edit.description', 'If you change more than the name, the webhook works as you from then on: it sends what you can see.')}
          </SheetDescription>
        </SheetHeader>

        {made === null ? (
          <form
            className="space-y-6 px-4 pb-4"
            onSubmit={(e) => {
              e.preventDefault();
              void save();
            }}
          >
            <label className="block space-y-1.5">
              <span className="text-sm font-medium">{t('connections.new.name', 'Name')}</span>
              <Input
                value={name}
                maxLength={120}
                placeholder={t('webhooks.new.namePlaceholder', 'Online shop')}
                onChange={(e) => setName(e.target.value)}
                data-testid="webhook-name"
              />
            </label>
            <label className="block space-y-1.5">
              <span className="text-sm font-medium">{t('webhooks.address', 'Address')}</span>
              <Input
                value={url}
                dir="ltr"
                inputMode="url"
                autoComplete="off"
                maxLength={2000}
                placeholder="https://shop.example.com/whity"
                onChange={(e) => setUrl(e.target.value)}
                data-testid="webhook-url"
              />
              <span className="block text-sm text-muted-foreground">
                {t('webhooks.new.addressHint', 'The other program gives you this. It starts with https://')}
              </span>
            </label>

            <fieldset>
              <legend className="text-sm font-medium">{t('webhooks.events', 'Told about')}</legend>
              {events.error !== null ? (
                <div className="grid justify-items-start gap-3 pt-2">
                  <p role="alert" className="text-sm">{t('webhooks.events.failed', 'The list didn’t load.')}</p>
                  <Button type="button" variant="outline" onClick={() => void events.refetch()}>
                    {t('webhooks.tryAgain', 'Try again')}
                  </Button>
                </div>
              ) : events.data === null ? (
                <Skeleton className="mt-2 h-40 w-full" />
              ) : (
                <div className="space-y-4 pt-2">
                  {notAll && (
                    <p className="text-sm text-muted-foreground">
                      {t('webhooks.events.notAll', 'You can only choose things you can see yourself.')}
                    </p>
                  )}
                  {groups.map((group) => {
                    const list = (events.data ?? []).filter((event) => event.group === group.key);
                    return list.length === 0 ? null : (
                      <div key={group.key} role="group" aria-labelledby={`webhook-events-${group.key}`}>
                        <p id={`webhook-events-${group.key}`} className="mb-1 text-sm text-muted-foreground">{group.title}</p>
                        <div className="grid sm:grid-cols-2 sm:gap-x-4">
                          {list.map((event) => {
                            const on = chosen.includes(event.name);
                            // One they can't see can be taken off, not put on.
                            const locked = !event.can_choose && !on;
                            return (
                              <label key={event.name} className={`flex min-h-10 items-center gap-2.5 text-sm max-sm:min-h-12 ${locked ? 'text-muted-foreground' : ''}`}>
                                <Checkbox
                                  checked={on}
                                  disabled={locked}
                                  onCheckedChange={(v) => setChosen((now) => (v === true ? [...now, event.name] : now.filter((n) => n !== event.name)))}
                                />
                                {words(event.name)}
                              </label>
                            );
                          })}
                        </div>
                      </div>
                    );
                  })}
                </div>
              )}
            </fieldset>

            <fieldset className="space-y-3">
              <legend className="mb-2 text-sm font-medium">{t('webhooks.sends', 'What is sent')}</legend>
              <label className="flex items-start gap-2 text-sm">
                <input type="radio" name="webhook-full" className="mt-1" checked={!full} onChange={() => setFull(false)} />
                <span>
                  {t('webhooks.sends.thin', 'What happened, and a link to the record')}
                  <span className="block text-sm text-muted-foreground">
                    {t('webhooks.sends.thinHint', 'The program reads the record with an API key of its own. Choose this when it has one.')}
                  </span>
                </span>
              </label>
              <label className="flex items-start gap-2 text-sm">
                <input type="radio" name="webhook-full" className="mt-1" checked={full} onChange={() => setFull(true)} data-testid="webhook-full" />
                <span>
                  {t('webhooks.sends.full', 'The whole record too')}
                  <span className="block text-sm text-muted-foreground">
                    {t('webhooks.sends.fullHint', 'Names, amounts and everything else you can see in it leave {product}. Choose it only for a program you trust.')}
                  </span>
                </span>
              </label>
            </fieldset>

            {error !== null && (
              <Alert variant="destructive">
                <AlertDescription>{error}</AlertDescription>
              </Alert>
            )}

            <SheetFooter className="px-0">
              <Button type="button" variant="outline" onClick={() => onClose()}>
                {t('connections.cancel', 'Cancel')}
              </Button>
              <Button type="submit" loading={saving} disabled={name.trim() === '' || url.trim() === '' || chosen.length === 0} data-testid="webhook-save">
                {webhook === null ? t('webhooks.new.create', 'Make webhook') : t('connections.save', 'Save')}
              </Button>
            </SheetFooter>
          </form>
        ) : (
          <div className="space-y-5 px-4 pb-4">
            <WebhookSecret secret={made.secret} />
            <SheetFooter className="px-0">
              <Button onClick={() => onClose(made.id)} data-testid="webhook-done">
                {t('webhooks.made.next', 'Next: send a test')}
              </Button>
            </SheetFooter>
          </div>
        )}
      </SheetContent>
    </Sheet>
  );
}

/** A webhook's secret, the one time it is shown. */
export function WebhookSecret({ secret }: { secret: string }) {
  const t = useTranslation('admin');
  return (
    <>
      <CopyBlock
        caption={t('webhooks.secret', 'Secret')}
        value={secret}
        copyLabel={t('connections.copy', 'Copy')}
        copiedLabel={t('connections.copied', 'Copied')}
        data-testid="webhook-secret"
      />
      <Alert>
        <AlertDescription>{t('webhooks.secret.once', 'Copy the secret now and keep it somewhere safe. You won’t see it again, but you can replace it.')}</AlertDescription>
      </Alert>
    </>
  );
}
