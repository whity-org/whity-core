'use client';

/**
 * My settings › Notifications › Keywords (design section 47 §6, WHIT-1499): the
 * words that notify this person like a mention, in the chats they are in.
 */

import { useEffect, useMemo, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { IconButton } from '@whity/ui/icon-button';
import { Input } from '@whity/ui/input';
import { useTranslation } from '@whity/features/i18n';
import { apiFetch } from '@/lib/api/client';
import { chatApi } from './chat-api';
import { useChatErrorText } from './use-chat-refusal';

const KEYWORD_MAX = 40;

export function ChatKeywords() {
  const t = useTranslation('chat');
  const chatErrorText = useChatErrorText();
  const api = useMemo(() => chatApi(apiFetch), []);
  const [words, setWords] = useState<string[] | null>(null);
  const [adding, setAdding] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let live = true;
    api.keywords().then(
      (r) => live && setWords(r.keywords),
      // Someone with no team chat has no keywords either.
      () => undefined
    );
    return () => {
      live = false;
    };
  }, [api]);

  if (words === null) return null;

  const save = async (next: string[]): Promise<boolean> => {
    setBusy(true);
    setError(null);
    try {
      setWords((await api.setKeywords(next)).keywords);
      return true;
    } catch (e) {
      setError(chatErrorText(e, '') || t('keywords.error', 'Your words were not saved. Please try again.'));
      return false;
    } finally {
      setBusy(false);
    }
  };

  return (
    <Card data-testid="chat-keywords">
      <CardHeader>
        <CardTitle>{t('keywords.title', 'Words to tell me about')}</CardTitle>
        <CardDescription>
          {t('keywords.description', 'When someone writes one of these in a chat you’re in, you’re told as if they mentioned you.')}
        </CardDescription>
      </CardHeader>
      <CardContent className="grid gap-4">
        {words.length > 0 && (
          <ul className="flex flex-wrap gap-1.5">
            {words.map((word) => (
              <li key={word} className="inline-flex h-8 max-w-full items-center gap-1 rounded-full bg-muted ps-3 text-sm max-sm:h-12 max-sm:text-base">
                <bdi className="truncate">{word}</bdi>
                <IconButton icon="close" label={t('keywords.remove', 'Remove {word}', { word })} disabled={busy} onClick={() => void save(words.filter((w) => w !== word))} />
              </li>
            ))}
          </ul>
        )}
        <form
          className="flex max-w-md items-end gap-2"
          onSubmit={(e) => {
            e.preventDefault();
            if (adding.trim() !== '') void save([...words, adding.trim()]).then((ok) => ok && setAdding(''));
          }}
        >
          <div className="min-w-0 flex-1">
            <Input dir="auto" label={t('keywords.add', 'A word or phrase')} value={adding} maxLength={KEYWORD_MAX} onChange={(e) => setAdding(e.target.value)} />
          </div>
          <Button type="submit" variant="outline" disabled={busy || adding.trim() === ''}>
            {t('keywords.addAction', 'Add')}
          </Button>
        </form>
        {error !== null && (
          <p role="alert" className="text-sm text-destructive">
            {error}
          </p>
        )}
      </CardContent>
    </Card>
  );
}
