'use client';

/** The message box of a private chat: words and files, nothing else. */

import { useEffect, useRef, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Textarea } from '@whity/ui/textarea';
import { PendingFiles, type PendingFile } from '@/components/chat/attachments';
import { useTranslation } from '@whity/features/i18n';
import { useAuth } from '@/lib/auth-context';
import { nameInSentence } from '@/lib/chat-format';
import { usePhone } from '@/lib/use-phone';
import { keepPrivateDraft, privateDraftKey, readPrivateDraft } from '@/lib/private-chat-drafts';
import { ComposerBanner } from '@/components/chat/message-parts';
import type { PrivateChatApi, PrivateMessage, PrivateRow, UploadedFile } from './private-chat-api';
import { privateErrorText, usePrivateName } from './words';

const newKey = () => (typeof crypto !== 'undefined' && 'randomUUID' in crypto ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2, 12)}`);

/** `ask`: a plugin's question about this file, until it is answered (WHIT-1794). */
type Uploaded = PendingFile & { id?: number; ask?: UploadedFile['ask'] };

export function PrivateComposer({
  api,
  chat,
  title,
  files,
  quote,
  editing,
  onDone,
  onStop,
}: {
  api: PrivateChatApi;
  chat: Pick<PrivateRow, 'type' | 'id'>;
  title: string;
  /** Whether they may send files here. */
  files: boolean;
  /** Reply privately: the announcement this message answers. */
  quote: { id: number; body: string } | null;
  editing: PrivateMessage | null;
  onDone: (message: PrivateMessage) => void;
  /** Stops the edit or the quoting. */
  onStop: () => void;
}) {
  const t = useTranslation('chat');
  const nameOf = usePrivateName();
  const phone = usePhone();
  const { user } = useAuth();
  const key = privateDraftKey(user?.id, api.base, chat.id);
  const [text, setText] = useState(() => editing?.body ?? readPrivateDraft(key));
  const [pending, setPending] = useState<Uploaded[]>([]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const picker = useRef<HTMLInputElement>(null);
  const box = useRef<HTMLTextAreaElement>(null);
  // The same id for the same words, so trying again never sends them twice.
  const sending = useRef<{ words: string; id: string } | null>(null);

  useEffect(() => {
    if (editing || quote) box.current?.focus();
  }, [editing, quote]);

  const write = (next: string) => {
    setText(next);
    setError(null);
    if (!editing) keepPrivateDraft(key, next);
  };

  const put = (k: string, change: Partial<Uploaded>) => setPending((all) => all.map((f) => (f.key === k ? { ...f, ...change } : f)));
  const upload = async (item: Uploaded) => {
    put(item.key, { status: 'uploading', progress: 0.5, error: undefined });
    try {
      const file = await api.upload(chat.type, chat.id, item.file as File);
      put(item.key, { status: 'ready', progress: 1, id: file.id, ask: file.ask });
    } catch (e) {
      put(item.key, { status: 'failed', error: privateErrorText(t, e, '') || undefined });
    }
  };
  const add = (list: FileList | null) => {
    for (const file of Array.from(list ?? [])) {
      const item: Uploaded = { key: newKey(), file, name: file.name, kind: file.type.startsWith('image/') ? 'image' : 'file', progress: 0, status: 'uploading' };
      setPending((all) => [...all, item]);
      void upload(item);
    }
  };

  const ready = pending.filter((f) => f.status === 'ready' && f.id !== undefined);
  const waiting = pending.some((f) => f.status === 'uploading');
  const asked = pending.filter((f) => f.status === 'ready' && f.ask);
  const can = !busy && !waiting && asked.length === 0 && (text.trim() !== '' || (!editing && ready.length > 0));

  const send = async () => {
    if (!can) return;
    setBusy(true);
    setError(null);
    const body = text.trim();
    try {
      if (editing) {
        onDone(await api.edit(chat.type, chat.id, editing.id, body));
        return;
      }
      const ids = ready.map((f) => f.id!);
      const words = JSON.stringify([body, ids, quote?.id]);
      if (sending.current?.words !== words) sending.current = { words, id: newKey() };
      const message = await api.send(chat.type, chat.id, { body, client_id: sending.current.id, files: ids, ...(quote ? { quote_message_id: quote.id } : {}) });
      sending.current = null;
      keepPrivateDraft(key, '');
      setText('');
      setPending((all) => all.filter((f) => f.status !== 'ready'));
      onDone(message);
    } catch (e) {
      // The words stay in the box.
      setError(privateErrorText(t, e, t('private.notSent', 'Not sent. Check your connection and try again.')));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="grid grid-cols-[minmax(0,1fr)] gap-2 px-4 pb-4 max-sm:pb-3">
      {editing ? (
        <ComposerBanner tone="edit" title={t('compose.editing', 'Editing')} text={editing.body} closeLabel={t('compose.cancelEdit', 'Stop editing')} onClose={onStop} />
      ) : (
        quote && <ComposerBanner tone="reply" title={t('private.answering', 'Answering privately')} text={quote.body} closeLabel={t('compose.cancelReply', 'Stop replying')} onClose={onStop} />
      )}
      {editing && <p className="text-sm text-muted-foreground">{t('private.edit.kept', 'The earlier words disappear for everyone here. If somebody reports the message, those who handle reports can still see them for 30 days.')}</p>}
      {!editing && (
        <PendingFiles
          t={t}
          files={pending}
          onRemove={(k) => setPending((all) => all.filter((f) => f.key !== k))}
          onRetry={(k) => {
            const item = pending.find((f) => f.key === k);
            if (item) void upload(item);
          }}
        />
      )}
      {!editing &&
        asked.map((f) => (
          <div key={f.key} role="alert" className="grid gap-2 rounded-control border border-warning bg-warning-tint p-3 text-sm" data-testid="private-file-question">
            <p className="flex items-start gap-1.5">
              <Icon name="alert" size={16} className="mt-0.5 shrink-0" />
              <span className="min-w-0">
                <bdi className="block break-words font-medium">{f.name}</bdi>
                {nameOf(f.ask!)}
              </span>
            </p>
            <span className="flex flex-wrap gap-2">
              <Button type="button" variant="outline" className="max-sm:min-h-12" aria-label={t('file.remove', 'Remove {name}', { name: nameInSentence(f.name) })} onClick={() => setPending((all) => all.filter((one) => one.key !== f.key))}>
                {t('private.file.leave', 'Remove')}
              </Button>
              <Button type="button" variant="ghost" className="max-sm:min-h-12" onClick={() => put(f.key, { ask: null })}>
                {t('private.file.anyway', 'Attach anyway')}
              </Button>
            </span>
          </div>
        ))}
      {error !== null && (
        <p role="alert" className="flex items-start gap-1.5 text-sm text-error-text">
          <Icon name="error" size={16} className="mt-0.5 shrink-0" />
          {error}
        </p>
      )}
      <div className="flex items-end gap-1 rounded-card border border-input bg-card px-2 py-1.5 focus-within:outline-2 focus-within:outline-ring">
        {files && !editing && (
          <>
            <input
              ref={picker}
              type="file"
              multiple
              hidden
              data-testid="private-file"
              onChange={(e) => {
                add(e.target.files);
                e.target.value = '';
              }}
            />
            <Button type="button" variant="ghost" size="icon" className="max-sm:size-12" aria-label={t('private.addFile', 'Add a photo or file')} onClick={() => picker.current?.click()}>
              <Icon name="plus" size={18} />
            </Button>
          </>
        )}
        <Textarea
          ref={box}
          value={text}
          rows={1}
          maxLength={4000}
          // Empty, "auto" means left to right, and an Arabic hint would be laid out backwards.
          dir={text === '' ? undefined : 'auto'}
          onChange={(e) => write(e.target.value)}
          onKeyDown={(e) => {
            if (e.nativeEvent.isComposing) return;
            // On a phone the keyboard's Enter makes a new line; Send is under the thumb.
            if (e.key === 'Enter' && !e.shiftKey && window.matchMedia?.('(min-width: 640px)').matches !== false) {
              e.preventDefault();
              void send();
            }
            if (e.key === 'Escape' && (editing || quote)) onStop();
          }}
          aria-label={t('compose.label', 'Message')}
          placeholder={phone ? t('compose.placeholderPhone', 'Message…') : t('compose.placeholderShort', 'Message {name}', { name: nameInSentence(title) })}
          className="max-h-36 min-h-10 min-w-0 flex-1 resize-none overflow-y-auto border-0 bg-transparent p-0 px-1 py-2 text-base shadow-none [field-sizing:content] focus-visible:border-0 focus-visible:ring-0 focus-visible:outline-none max-sm:min-h-12 max-sm:py-3 max-sm:text-lg md:text-base"
        />
        <Button type="button" size="icon" className="max-sm:size-12 rtl:[&_svg]:-scale-x-100" disabled={!can} loading={busy} onClick={() => void send()} aria-label={editing ? t('compose.save', 'Save') : t('compose.send', 'Send')}>
          <Icon name={editing ? 'check' : 'send'} size={18} />
        </Button>
      </div>
    </div>
  );
}
