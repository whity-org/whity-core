'use client';

import { useState } from 'react';
import { isLastReportHandler } from '@/lib/last-report-handler';
import { api, type components } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Button } from '@whity/ui/button';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@whity/ui/select';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';
import type { OU } from './types';
import { LocalizedNameField } from '@/components/localized-name-field';
import type { BilingualValue } from '@whity/ui/bilingual-input';
import { buildOuTree, getDescendantIds } from './ou-tree-util';
import { type BilingualLanguage, cleanLocalizedText } from '@whity/ui/localized-text';
import { useStructureRefusal } from '@/components/use-structure-refusal';

interface EditOuModalProps {
  isOpen: boolean;
  onClose: () => void;
  onSuccess: () => void;
  ou: OU;
  ous: OU[];
}

export function EditOuModal({ isOpen, onClose, onSuccess, ou, ous }: EditOuModalProps) {
  const { addToast } = useToast();
  const t = useTranslation('admin');
  const refused = useStructureRefusal();
  const [isLoading, setIsLoading] = useState(false);
  // Form state seeds from the `ou` prop. The parent remounts this component via
  // `key={ou.id}` whenever a different OU is edited, so these initializers re-run
  // on the new record instead of synchronising state inside an effect (which the
  // React lint rules disallow).
  // #821: the name in Arabic and English, and which one is the original.
  const originalLanguage: BilingualLanguage = ou.name_language === 'ar' ? 'ar' : 'en';
  const [names, setNames] = useState<BilingualValue>(() =>
    ou.names && Object.keys(ou.names).length > 0 ? { ...ou.names } : { [originalLanguage]: ou.name }
  );
  const [nameLanguage, setNameLanguage] = useState<BilingualLanguage>(originalLanguage);
  const [nameError, setNameError] = useState<string | null>(null);
  const [description, setDescription] = useState(ou.description || '');
  const [parentId, setParentId] = useState<string>(ou.parent_id ? ou.parent_id.toString() : 'null');

  const handleUpdate = async () => {
    const cleaned = cleanLocalizedText(names);
    const original = cleaned[nameLanguage] ?? '';
    if (original === '') {
      setNameError(t('ous.edit.validation.originalRequired', 'Fill in the name in the original language.'));
      return;
    }
    setNameError(null);

    try {
      setIsLoading(true);
      const payload: components['schemas']['OuUpdateRequest'] = {
        name: original,
        names: cleaned,
        name_language: nameLanguage,
        description: description.trim(),
      };

      // Move-to-parent: send the chosen parent (or null for "root"). Only
      // include parent_id when it actually changed so an unrelated rename does
      // not also re-assert the parent.
      const nextParentId = parentId === 'null' ? null : parseInt(parentId, 10);
      const currentParentId = ou.parent_id ?? null;
      if (nextParentId !== currentParentId) {
        payload.parent_id = nextParentId;
      }

      const { response, error } = await api.PATCH('/api/v1/ous/{id}', {
        params: { path: { id: ou.id } },
        body: payload,
      });

      if (!response.ok) {
        throw new Error(
          isLastReportHandler(error)
            ? t('users.lastReportHandler', 'This would leave nobody to handle reported messages, and private chats are on. First let somebody else handle them.')
            : refused(error, t('ous.edit.error', 'Failed to update organizational unit'))
        );
      }

      addToast(t('ous.edit.success', 'Organizational unit updated successfully'), 'success');
      onSuccess();
    } catch (error) {
      const message =
        error instanceof Error
          ? error.message
          : t('ous.edit.error', 'Failed to update organizational unit');
      addToast(message, 'error');
    } finally {
      setIsLoading(false);
    }
  };

  const handleOpenChange = (open: boolean) => {
    if (!open) {
      onClose();
    }
  };

  // Eligible move targets exclude the OU itself and all of its descendants, so
  // the picker can never form a cycle (the backend rejects cycles too — defense
  // in depth). getDescendantIds(tree, ou.id) returns ou.id + every descendant.
  const excludedIds = new Set(getDescendantIds(buildOuTree(ous), ou.id));
  const availableParents = ous.filter((o) => !excludedIds.has(o.id));

  return (
    <Dialog open={isOpen} onOpenChange={handleOpenChange}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('ous.edit.title', 'Edit Organizational Unit')}</DialogTitle>
          <DialogDescription>
            {t('ous.edit.subtitle', 'Update the details of {name}', { name: ou.name })}
          </DialogDescription>
        </DialogHeader>

        <div className="space-y-4">
          <LocalizedNameField
            id="ou-edit-name"
            label={t('ous.edit.name.label', 'Name *')}
            names={names}
            originalLanguage={nameLanguage}
            onNamesChange={setNames}
            onOriginalLanguageChange={setNameLanguage}
            disabled={isLoading}
            error={nameError}
          />

          <div>
            <label className="text-sm font-medium">
              {t('ous.edit.description.label', 'Description')}
            </label>
            <Textarea
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              placeholder={t('ous.edit.description.placeholder', 'Optional description for this OU')}
              disabled={isLoading}
              rows={3}
            />
          </div>

          <div>
            <label className="text-sm font-medium">
              {t('ous.edit.parent.label', 'Move to parent')}
            </label>
            <Select value={parentId} onValueChange={setParentId} disabled={isLoading}>
              <SelectTrigger aria-label={t('ous.edit.parent.label', 'Move to parent')}>
                <SelectValue
                  placeholder={t('ous.edit.parent.placeholder', 'Select a parent OU (optional)')}
                />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="null">{t('ous.edit.parent.none', 'None (Root OU)')}</SelectItem>
                {availableParents.map((parent) => (
                  <SelectItem key={parent.id} value={parent.id.toString()}>
                    {parent.name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <p className="mt-1 text-xs text-muted-foreground">
              {t(
                'ous.edit.parent.hint',
                'The OU itself and its descendants are excluded to prevent cycles.'
              )}
            </p>
          </div>

          <div className="flex justify-end gap-3">
            <Button
              variant="outline"
              onClick={onClose}
              disabled={isLoading}
            >
              {t('ous.edit.cancel', 'Cancel')}
            </Button>
            <Button
              onClick={handleUpdate}
              disabled={isLoading}
            >
              {isLoading
                ? t('ous.edit.submitting', 'Updating...')
                : t('ous.edit.submit', 'Update')}
            </Button>
          </div>
        </div>
      </DialogContent>
    </Dialog>
  );
}
