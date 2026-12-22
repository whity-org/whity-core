'use client';

/** An owner renames a workspace and changes its @handle, without entering it (WHIT-1365, MW.3). */

import { useState } from 'react';
import { api } from '@/lib/api/client';
import { useAuth } from '@/lib/auth-context';
import { useToast } from '@/lib/toast-context';
import { refusalCode, type MyWorkspace } from '@/lib/workspaces/my-workspaces';
import { HANDLE_PATTERN, normalizeHandle, useHandleProblem } from '@/lib/workspaces/handle';
import { LocalizedNameField } from '@/components/localized-name-field';
import { Input } from '@/components/ui/input';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { SaveBar } from '@whity/ui/save-bar';
import {
  type BilingualLanguage,
  cleanLocalizedText,
  type LocalizedText,
  sameLocalizedText,
} from '@whity/ui/localized-text';
import { useTranslation } from '@whity/features/i18n';
import { useDateDisplay } from '@whity/features/datetime';

interface Draft {
  names: LocalizedText;
  language: BilingualLanguage;
  handle: string;
}

function draftOf(workspace: MyWorkspace): Draft {
  const language: BilingualLanguage = workspace.name_language === 'ar' ? 'ar' : 'en';
  return {
    names: { ...workspace.names, [language]: workspace.names[language] ?? workspace.name },
    language,
    // A made-up handle isn't a choice to edit: the box starts empty.
    handle: workspace.handle_generated ? '' : (workspace.handle ?? ''),
  };
}

export function WorkspaceNameCard({
  workspace,
  onSaved,
}: {
  workspace: MyWorkspace;
  onSaved: (workspace: MyWorkspace) => void;
}) {
  const t = useTranslation('common');
  const dates = useDateDisplay();
  const handleProblem = useHandleProblem();
  const { sessionChanged } = useAuth();
  const { addToast } = useToast();
  const saved = draftOf(workspace);
  const [draft, setDraft] = useState<Draft>(saved);
  const [saving, setSaving] = useState(false);
  const [nameError, setNameError] = useState<string | null>(null);
  const [handleError, setHandleError] = useState<string | null>(null);

  const handle = normalizeHandle(draft.handle);
  const nameChanged = draft.language !== saved.language || !sameLocalizedText(draft.names, saved.names);
  const handleChanged = handle !== saved.handle;
  const waitUntil = workspace.handle_change_allowed_at ?? null;
  const failed = t('myWorkspaces.error.generic', 'That didn’t work. Nothing changed. Try again in a minute.');

  const reset = (next: Draft) => {
    setDraft(next);
    setNameError(null);
    setHandleError(null);
  };

  const save = async () => {
    const names = cleanLocalizedText(draft.names);
    setNameError(null);
    setHandleError(null);
    if (nameChanged && (names[draft.language] ?? '') === '') {
      setNameError(t('myWorkspaces.name.required', 'Fill in the name in the original language.'));
      return;
    }
    if (handleChanged && !HANDLE_PATTERN.test(handle)) {
      setHandleError(
        t(
          'myWorkspaces.handle.invalid',
          'Use 3 to 30 Latin letters (a to z), numbers and single dashes, starting with a letter.',
        ),
      );
      return;
    }
    setSaving(true);
    try {
      const { data, error, response } = await api.PATCH('/api/v1/me/workspaces/{workspaceId}', {
        params: { path: { workspaceId: workspace.id } },
        body: {
          ...(nameChanged ? { names, nameLanguage: draft.language } : {}),
          ...(handleChanged ? { handle } : {}),
        },
      });
      if (!response.ok || !data) {
        const problem = handleProblem(refusalCode(error) ?? '');
        if (problem !== null) setHandleError(problem);
        else if (response.status === 409) setNameError(t('myWorkspaces.name.taken', 'Another workspace already uses that name.'));
        else if (response.status === 402) addToast(t('myWorkspaces.paused', 'This workspace is read-only until it’s paid.'), 'error');
        else addToast(failed, 'error');
        return;
      }
      reset(draftOf(data.data));
      onSaved(data.data);
      addToast(t('myWorkspaces.saved', 'Saved.'), 'success');
      // The switcher shows the new name here and in the other tabs.
      await sessionChanged({ here: false });
    } catch {
      addToast(failed, 'error');
    } finally {
      setSaving(false);
    }
  };

  return (
    <Card data-testid="my-workspace-name">
      <CardHeader>
        <CardTitle>{t('myWorkspaces.name.title', 'Name and handle')}</CardTitle>
        <CardDescription>
          {workspace.handle_generated
            ? t('myWorkspaces.handle.choose', 'Choose a handle so customers can find you.')
            : t('myWorkspaces.name.description', 'What the workspace is called, and how customers find it.')}
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-5">
        <LocalizedNameField
          id="my-workspace-name"
          label={t('myWorkspaces.name.label', 'Name')}
          names={draft.names}
          originalLanguage={draft.language}
          onNamesChange={(names) => setDraft({ ...draft, names })}
          onOriginalLanguageChange={(language) => setDraft({ ...draft, language })}
          disabled={saving}
          error={nameError}
        />
        <div className="space-y-1.5">
          <label htmlFor="my-workspace-handle" className="block text-sm font-medium text-foreground">
            {t('myWorkspaces.handle.label', 'Handle')}
          </label>
          <Input
            id="my-workspace-handle"
            dir="ltr"
            value={draft.handle}
            placeholder="example-bakery"
            autoComplete="off"
            autoCapitalize="none"
            spellCheck={false}
            disabled={saving || waitUntil !== null}
            aria-invalid={handleError !== null}
            aria-describedby="my-workspace-handle-hint"
            onChange={(event) => setDraft({ ...draft, handle: event.target.value })}
          />
          <p id="my-workspace-handle-hint" className={handleError ? 'text-sm text-destructive' : 'text-sm text-muted-foreground'}>
            {handleError ??
              (waitUntil !== null
                ? dates.date(waitUntil)
                  ? t('myWorkspaces.handle.wait', 'You can change it again on {date}.', { date: dates.date(waitUntil) ?? '' })
                  : t('myWorkspaces.handle.waitUndated', 'You can change it once every 30 days.')
                : t(
                    'myWorkspaces.handle.hint',
                    'It’s in the workspace’s booking, sign-up and chat links. You can change it once every 30 days; the old one keeps working for 90 days.',
                  ))}
          </p>
        </div>
        <SaveBar
          dirty={nameChanged || handleChanged}
          summary={
            nameChanged && handleChanged
              ? t('myWorkspaces.changed.both', 'Name and handle changed')
              : nameChanged
                ? t('myWorkspaces.changed.name', 'Name changed')
                : t('myWorkspaces.changed.handle', 'Handle changed')
          }
          discardLabel={t('myWorkspaces.discard', 'Discard')}
          saveLabel={t('myWorkspaces.save', 'Save')}
          saving={saving}
          onDiscard={() => reset(saved)}
          onSave={() => void save()}
        />
      </CardContent>
    </Card>
  );
}
