'use client';

import { useState } from 'react';
import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { useAuth } from '@/lib/auth-context';
import { api } from '@/lib/api/client';
import { NAME_MAX_LENGTH } from '@/lib/my-name';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@whity/features/i18n';

/**
 * One quiet question, where the day starts (`on`), until it is answered or skipped (WHIT-1980):
 * what somebody nobody has named wants to be called, or whether the name their
 * sign-in or their inviter brought is right. Nowhere else: above a chat or a form
 * it would push somebody's work down. Either answer ends it on every device.
 */
export function NameQuestion({ on }: { on: string }) {
  const pathname = usePathname();
  const { nameQuestion } = useAuth();
  // Keyed, so another account's question never opens with this one's words.
  return nameQuestion === null || pathname !== on ? null : <Question key={`${nameQuestion.kind}:${nameQuestion.name}`} {...nameQuestion} />;
}

function Question({ kind, name }: { kind: 'ask' | 'confirm'; name: string }) {
  const t = useTranslation('auth');
  const { refreshAuth } = useAuth();
  const [value, setValue] = useState(name);
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);

  const answer = async (body: { name: string } | { skip: true }) => {
    setBusy(true);
    setFailed(false);
    try {
      const { response } = await api.PUT('/api/v1/me/name', { body });
      if (response.ok) {
        await refreshAuth();
        return;
      }
      setFailed(true);
    } catch {
      setFailed(true);
    } finally {
      setBusy(false);
    }
  };

  return (
    <form
      data-testid="name-question"
      className="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-border bg-muted px-4 py-2 text-sm text-foreground sm:px-6 md:px-8 print:hidden"
      onSubmit={(event) => {
        event.preventDefault();
        if (value.trim() !== '') void answer({ name: value });
      }}
    >
      <Icon name="user" size={18} className="text-muted-foreground max-sm:hidden" />
      <label htmlFor="name-question-field" className="font-semibold">
        {kind === 'confirm'
          ? t('nameQuestion.confirm', 'Is this what you want to be called?')
          : t('nameQuestion.ask', 'What do you want to be called?')}
      </label>
      <Input
        id="name-question-field"
        className="min-w-40 flex-1 bg-background sm:max-w-xs"
        autoComplete="name"
        dir="auto"
        maxLength={NAME_MAX_LENGTH}
        value={value}
        disabled={busy}
        onChange={(event) => setValue(event.target.value)}
      />
      <Button type="submit" size="sm" disabled={busy || value.trim() === ''}>
        {t('nameQuestion.save', 'Use this name')}
      </Button>
      <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => void answer({ skip: true })}>
        {t('nameQuestion.skip', 'Not now')}
      </Button>
      <span className="basis-full text-muted-foreground" role={failed ? 'alert' : undefined}>
        {failed ? (
          t('nameQuestion.failed', 'Your name wasn’t saved. Try again.')
        ) : (
          <>
            {t('nameQuestion.hint', 'The people you work with see it. You can change it any time in')}{' '}
            <Link href="/settings/profile" className="text-link hover:underline">
              {t('nameQuestion.profile', 'your profile')}
            </Link>
          </>
        )}
      </span>
    </form>
  );
}
