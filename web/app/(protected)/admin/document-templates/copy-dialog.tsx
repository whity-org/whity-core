'use client';

import { useAdminRefusal } from '@/components/admin/use-admin-refusal';
import { useState } from 'react';
import { useTranslation } from '@whity/features/i18n';
import { Button } from '@whity/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { copyTemplate } from './api';
import type { TemplateRow } from './types';

/**
 * "Use a copy": asks for the copy's title, makes it, and hands the new id back
 * so the page can open it in the editor.
 *
 * The copy is a personal, unpublished draft of the caller's own, whatever the
 * original's audience was — copying somebody's shared template is not the same
 * act as sharing your version of it — so the dialog says so before the click.
 */
export function CopyDialog({
  row,
  name,
  onClose,
  onCopied,
}: {
  row: TemplateRow;
  /** The row's title as the page shows it ("Untitled" for an empty one). */
  name: string;
  onClose: () => void;
  onCopied: (id: number) => void;
}) {
  const t = useTranslation('admin');
  const refused = useAdminRefusal();
  // A starter's copy is the person's first invoice, not a copy of one: its
  // title prints on every document issued from it, so "(copy)" would too.
  const fromStarter = row.starter_key !== null;
  const [title, setTitle] = useState(() =>
    fromStarter ? name : t('documentTemplates.copy.defaultTitle', '{name} (copy)', { name })
  );
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  const submit = async () => {
    setError(null);
    setSubmitting(true);
    try {
      const id = await copyTemplate(row.id, title, (answer, status) => refused(answer, t('documentTemplates.copy.failed', 'The copy wasn’t made. Try again.'), status));
      onCopied(id);
    } catch (e) {
      setError(e instanceof Error ? e.message : t('documentTemplates.copy.failed', 'The copy wasn’t made. Try again.'));
      setSubmitting(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>
            {fromStarter
              ? t('documentTemplates.copy.starterTitle', 'Start from “{name}”', { name })
              : t('documentTemplates.copy.title', 'Use a copy of “{name}”', { name })}
          </DialogTitle>
          <DialogDescription>
            {fromStarter
              ? t(
                  'documentTemplates.copy.starterDescription',
                  'You get your own draft of {product}’s starter: only you see it until you publish and share it. The title prints on every document issued from it.'
                )
              : t(
                  'documentTemplates.copy.description',
                  'The copy is your own draft: only you see it until you publish and share it. The original stays as it is.'
                )}
          </DialogDescription>
        </DialogHeader>

        <form
          className="space-y-1.5"
          onSubmit={(e) => {
            e.preventDefault();
            void submit();
          }}
        >
          <label className="text-sm font-medium" htmlFor="copy-title">
            {fromStarter
              ? t('documentTemplates.copy.starterLabel', 'Title')
              : t('documentTemplates.copy.label', 'Title of the copy')}
          </label>
          <Input id="copy-title" dir="auto" autoFocus value={title} onChange={(e) => setTitle(e.target.value)} />
        </form>

        {error !== null && <p className="text-sm text-destructive">{error}</p>}

        <DialogFooter>
          <Button variant="outline" onClick={onClose} disabled={submitting}>
            {t('documentTemplates.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void submit()} loading={submitting}>
            {fromStarter
              ? t('documentTemplates.copy.starterSubmit', 'Create template')
              : t('documentTemplates.copy.submit', 'Make a copy')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
