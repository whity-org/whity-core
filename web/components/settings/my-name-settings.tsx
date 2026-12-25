'use client';

/**
 * My settings › Profile › Name (WHIT-1980): what the person wants to be called.
 * It is theirs in every workspace, and needs no password: it is not a way in.
 */

import { useState } from 'react';
import { useAuth } from '@/lib/auth-context';
import { api } from '@/lib/api/client';
import { NAME_MAX_LENGTH } from '@/lib/my-name';
import { useToast } from '@/lib/toast-context';
import { Button } from '@whity/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@whity/features/i18n';

export function MyNameSettings() {
  const { user } = useAuth();
  const saved = user?.display_name ?? '';
  // A new saved name (the question above answered, another tab) starts the field again.
  return <NameForm key={saved} saved={saved} />;
}

function NameForm({ saved }: { saved: string }) {
  const t = useTranslation('auth');
  const { refreshAuth } = useAuth();
  const { addToast } = useToast();
  const [value, setValue] = useState(saved);
  const [saving, setSaving] = useState(false);

  const save = async () => {
    setSaving(true);
    try {
      const { response } = await api.PUT('/api/v1/me/name', { body: { name: value } });
      if (!response.ok) throw new Error('refused');
      addToast(t('settings.name.saved', 'Name saved.'), 'success');
      await refreshAuth();
    } catch {
      addToast(t('settings.name.saveFailed', 'Your name wasn’t saved. Try again.'), 'error');
    } finally {
      setSaving(false);
    }
  };

  return (
    <form
      className="max-w-md space-y-4"
      onSubmit={(event) => {
        event.preventDefault();
        void save();
      }}
    >
      <div className="space-y-2">
        <label htmlFor="profile-name" className="text-sm font-medium leading-none">
          {t('settings.name.label', 'What you want to be called')}
        </label>
        <Input
          id="profile-name"
          autoComplete="name"
          dir="auto"
          maxLength={NAME_MAX_LENGTH}
          value={value}
          disabled={saving}
          onChange={(event) => setValue(event.target.value)}
        />
      </div>
      <Button type="submit" variant="outline" disabled={saving || value.trim() === '' || value.trim() === saved}>
        {saving ? t('settings.name.saving', 'Saving…') : t('settings.name.save', 'Save name')}
      </Button>
    </form>
  );
}
