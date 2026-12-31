'use client';

/**
 * Other programs that post to a channel (design section 47 §6, WHIT-1501): an
 * address each, made and deleted by the people who look after the channel. The
 * address is shown once, when it is made.
 */

import { useEffect, useState } from 'react';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { CopyBlock } from '@whity/ui/copy-block';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { Input } from '@whity/ui/input';
import { Skeleton } from '@whity/ui/skeleton';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { channelLabel } from '@/lib/chat-format';
import type { ChatWebhook, ChatWebhookMade } from '@/lib/chat-wire';
import { type ChatApi } from './chat-api';
import { useChatErrorText } from './use-chat-refusal';

const NAME_MAX = 60;

export function ChannelProgramsDialog({ chat, api, onClose }: { chat: { id: number; title: string }; api: ChatApi; onClose: () => void }) {
  const t = useTranslation('chat');
  const chatErrorText = useChatErrorText();
  const { dateTime } = useDateDisplay();
  const [list, setList] = useState<ChatWebhook[] | null>(null);
  const [name, setName] = useState('');
  const [made, setMade] = useState<ChatWebhookMade | null>(null);
  const [deleting, setDeleting] = useState<ChatWebhook | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const said = (e: unknown) => chatErrorText(e, '') || t('error.generic', 'Something went wrong with Chat. Please try again.');

  useEffect(() => {
    let current = true;
    api.webhooks(chat.id).then(
      (found) => current && setList(found),
      (e: unknown) => {
        if (!current) return;
        setList([]);
        setError(chatErrorText(e, '') || t('error.generic', 'Something went wrong with Chat. Please try again.'));
      }
    );
    return () => {
      current = false;
    };
  }, [api, chat.id, t, chatErrorText]);

  const run = async (what: () => Promise<void>) => {
    setBusy(true);
    setError(null);
    try {
      await what();
    } catch (e) {
      setError(said(e));
    } finally {
      setBusy(false);
      setDeleting(null);
    }
  };
  const add = () =>
    run(async () => {
      setMade(await api.addWebhook(chat.id, name.trim()));
      setName('');
      setList(await api.webhooks(chat.id));
    });
  const copy = { copyLabel: t('hooks.copy', 'Copy'), copiedLabel: t('hooks.copied', 'Copied') };

  return (
    <>
      <Dialog open onOpenChange={(o) => !o && onClose()}>
        <DialogContent className="sm:max-w-[36rem]" closeLabel={t('action.close', 'Close')}>
          <DialogHeader>
            <DialogTitle>{made === null ? t('hooks.title', 'Programs that post here') : t('hooks.madeTitle', '{name} can post here', { name: made.name })}</DialogTitle>
            <DialogDescription dir="auto" className="text-start">
              {channelLabel(chat.title)}
            </DialogDescription>
          </DialogHeader>
          {made !== null ? (
            <div className="grid min-w-0 grid-cols-[minmax(0,1fr)] gap-4">
              <CopyBlock caption={t('hooks.address', 'Address to give the program')} value={made.address} {...copy} data-testid="webhook-address" />
              <Alert>
                <AlertDescription>{t('hooks.once', 'Copy the address now. You won’t see it again. Anyone who has it can post here, so keep it private.')}</AlertDescription>
              </Alert>
              <p className="text-sm text-muted-foreground">
                {t('hooks.slack', 'If the program can post to Slack, choose that and paste this address instead of Slack’s.')}
              </p>
              <CopyBlock
                caption={t('hooks.try', 'To try it, run this in a terminal')}
                value={`curl -H "Content-Type: application/json" -d "{\\"text\\": \\"Hello\\"}" ${made.address}`}
                {...copy}
              />
              <DialogFooter>
                <Button
                  type="button"
                  onClick={() => {
                    setMade(null);
                    // It may have posted its first message meanwhile.
                    void run(async () => setList(await api.webhooks(chat.id)));
                  }}
                >
                  {t('hooks.done', 'Done')}
                </Button>
              </DialogFooter>
            </div>
          ) : (
            <div className="grid min-w-0 grid-cols-[minmax(0,1fr)] gap-4">
              <p className="text-sm text-muted-foreground">
                {t('hooks.about', 'An online shop, a form or a monitoring tool can post its news to this channel. It can’t read anything here.')}
              </p>
              {list === null ? (
                <Skeleton className="h-12 w-full" />
              ) : (
                list.length > 0 && (
                  <ul className="divide-y divide-border border-y border-border">
                    {list.map((w) => (
                      <li key={w.id} className="flex items-center gap-3 py-2.5">
                        <span className="min-w-0 flex-1">
                          <span dir="auto" className="block truncate text-start font-medium">
                            {w.name}
                          </span>
                          <span className="block text-sm text-muted-foreground">
                            {w.last_used_at === null
                              ? t('hooks.neverUsed', 'Nothing posted yet')
                              : t('hooks.lastUsed', 'Last posted {when}', { when: dateTime(w.last_used_at) ?? '' })}
                            {w.made_by !== null && ` · ${t('hooks.madeBy', 'Added by {name}', { name: w.made_by.name })}`}
                          </span>
                        </span>
                        <Button
                          type="button"
                          variant="outline"
                          size="sm"
                          aria-label={t('hooks.deleteOne', 'Delete {name}', { name: w.name })}
                          disabled={busy}
                          onClick={() => setDeleting(w)}
                        >
                          {t('hooks.delete', 'Delete')}
                        </Button>
                      </li>
                    ))}
                  </ul>
                )
              )}
              {error !== null && (
                <p role="alert" className="text-sm text-error-text">
                  {error}
                </p>
              )}
              <form
                className="flex flex-wrap items-end gap-2"
                onSubmit={(e) => {
                  e.preventDefault();
                  void add();
                }}
              >
                <div className="min-w-48 flex-1">
                  <Input
                    dir="auto"
                    label={t('hooks.name', 'Name of the program')}
                    placeholder={t('hooks.nameExample', 'Online shop')}
                    value={name}
                    maxLength={NAME_MAX}
                    onChange={(e) => setName(e.target.value)}
                  />
                </div>
                <Button type="submit" loading={busy && deleting === null} disabled={name.trim() === ''}>
                  {t('hooks.add', 'Make an address')}
                </Button>
              </form>
            </div>
          )}
        </DialogContent>
      </Dialog>
      <ConfirmAction
        open={deleting !== null}
        onOpenChange={(o) => !o && setDeleting(null)}
        title={t('hooks.deleteTitle', 'Delete {name}?', { name: deleting?.name ?? '' })}
        description={t('hooks.deleteBody', 'Its address stops working now and can’t be brought back. What it posted stays.')}
        confirmLabel={t('hooks.delete', 'Delete')}
        cancelLabel={t('action.cancel', 'Cancel')}
        loading={busy}
        onConfirm={() =>
          run(async () => {
            if (deleting === null) return;
            await api.deleteWebhook(chat.id, deleting.id);
            setList((now) => (now ?? []).filter((w) => w.id !== deleting.id));
          })
        }
      />
    </>
  );
}
