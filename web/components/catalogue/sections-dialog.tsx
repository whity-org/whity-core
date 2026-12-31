'use client';

/** The menu's sections, in the order customers see them. Each change saves at once. */

import { useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { catalogueApi, type Section } from '@/lib/catalogue/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import type { BilingualValue } from '@whity/ui/bilingual-input';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Icon } from '@whity/ui/icon';
import { cleanLocalizedText } from '@whity/ui/localized-text';
import { useTranslation } from '@whity/features/i18n';
import { useText } from './bits';
import { WordsInput } from './fields';
import { useCatalogueErrorText } from './use-catalogue-refusal';

export function SectionsDialog({ sections, onChanged, onClose }: { sections: Section[]; onChanged: () => Promise<void> | void; onClose: () => void }) {
  const t = useTranslation('admin');
  const catalogueErrorText = useCatalogueErrorText();
  const text = useText();
  const [editing, setEditing] = useState<number | 'new' | null>(sections.length === 0 ? 'new' : null);
  const [name, setName] = useState<BilingualValue>({});
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [removing, setRemoving] = useState<Section | null>(null);

  const run = async (work: () => Promise<unknown>): Promise<boolean> => {
    setBusy(true);
    setProblem(null);
    try {
      await work();
      await onChanged();
      return true;
    } catch (e) {
      setProblem(catalogueErrorText(e));
      return false;
    } finally {
      setBusy(false);
    }
  };

  const save = async () => {
    const words = cleanLocalizedText(name);
    if (Object.keys(words).length === 0) {
      setProblem(t('catalogue.section.needsName', 'Give the section a name.'));
      return;
    }
    if (await run(() => (editing === 'new' ? catalogueApi.createSection(words) : catalogueApi.updateSection(Number(editing), { name: words })))) {
      setEditing(null);
      setName({});
    }
  };

  const form = (
    <form
      className="space-y-3 rounded-card border border-border p-3"
      onSubmit={(e) => {
        e.preventDefault();
        void save();
      }}
    >
      <WordsInput id="section-name" label={t('catalogue.section.name', 'Section name')} value={name} onChange={setName} disabled={busy} />
      <div className="flex gap-2">
        <Button type="submit" size="sm" loading={busy} data-testid="section-save">
          {t('action.save', 'Save')}
        </Button>
        <Button type="button" size="sm" variant="outline" onClick={() => setEditing(null)} disabled={busy}>
          {t('action.cancel', 'Cancel')}
        </Button>
      </div>
    </form>
  );

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl" data-testid="sections-dialog">
        <DialogHeader>
          <DialogTitle>{t('catalogue.sections.title', 'Sections')}</DialogTitle>
          <DialogDescription>{t('catalogue.sections.hint', 'The parts of your menu, such as Breakfast, in the order customers see them.')}</DialogDescription>
        </DialogHeader>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        {sections.length > 0 && (
          <ul className="divide-y divide-divider">
            {sections.map((section, i) => {
              const label = text(section.name);
              return (
                <li key={section.id} className="py-2">
                  {editing === section.id ? (
                    form
                  ) : (
                    <div className="flex min-h-10 items-center gap-1">
                      <span className="min-w-0 flex-1 text-sm">
                        <span className="block truncate font-medium text-foreground">{label}</span>
                        <span className="text-muted-foreground">
                          {section.listing_count === 1 ? t('catalogue.section.one', '1 item') : t('catalogue.section.count', '{count} items', { count: section.listing_count })}
                        </span>
                      </span>
                      <Button variant="ghost" size="icon" disabled={busy || i === 0} aria-label={t('catalogue.moveUp', 'Move {name} up', { name: label })} onClick={() => void run(() => catalogueApi.updateSection(section.id, { position: i - 1 }))}>
                        <Icon name="arrow-up" />
                      </Button>
                      <Button variant="ghost" size="icon" disabled={busy || i === sections.length - 1} aria-label={t('catalogue.moveDown', 'Move {name} down', { name: label })} onClick={() => void run(() => catalogueApi.updateSection(section.id, { position: i + 1 }))}>
                        <Icon name="arrow-down" />
                      </Button>
                      <Button
                        variant="ghost"
                        size="icon"
                        disabled={busy}
                        aria-label={t('catalogue.rename', 'Rename {name}', { name: label })}
                        onClick={() => {
                          setName({ ...section.name });
                          setEditing(section.id);
                        }}
                      >
                        <Icon name="edit" />
                      </Button>
                      <Button variant="ghost" size="icon" disabled={busy} aria-label={t('catalogue.remove', 'Remove {name}', { name: label })} onClick={() => setRemoving(section)}>
                        <Icon name="delete" />
                      </Button>
                    </div>
                  )}
                </li>
              );
            })}
          </ul>
        )}
        {editing === 'new' ? (
          form
        ) : (
          <div>
            <Button
              variant="outline"
              onClick={() => {
                setName({});
                setEditing('new');
              }}
              data-testid="section-new"
            >
              <Icon name="plus" />
              {t('catalogue.section.new', 'Add a section')}
            </Button>
          </div>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>
            {t('action.close', 'Close')}
          </Button>
        </DialogFooter>
        <ConfirmAction
          open={removing !== null}
          onOpenChange={(open) => !open && setRemoving(null)}
          title={t('catalogue.section.removeTitle', 'Remove the section {name}?', { name: text(removing?.name) })}
          description={t('catalogue.section.removeHint', 'What is in it stays on your menu, without a section.')}
          confirmLabel={t('catalogue.section.remove', 'Remove section')}
          cancelLabel={t('action.cancel', 'Cancel')}
          onConfirm={async () => {
            if (removing) await run(() => catalogueApi.deleteSection(removing.id));
          }}
        />
      </DialogContent>
    </Dialog>
  );
}
