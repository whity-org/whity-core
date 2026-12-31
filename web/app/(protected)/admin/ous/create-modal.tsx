'use client';

import { useState } from 'react';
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
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { LocalizedNameField } from '@/components/localized-name-field';
import type { BilingualValue } from '@whity/ui/bilingual-input';
import type { OU } from './types';
import { type BilingualLanguage, cleanLocalizedText } from '@whity/ui/localized-text';
import { useStructureRefusal } from '@/components/use-structure-refusal';

interface CreateOuModalProps {
  isOpen: boolean;
  onClose: () => void;
  onSuccess: () => void;
  ous: OU[];
  /** Pre-select a parent OU (used by the tree/graph "Create child OU" action). */
  defaultParentId?: number | null;
}

export function CreateOuModal({
  isOpen,
  onClose,
  onSuccess,
  ous,
  defaultParentId = null,
}: CreateOuModalProps) {
  const { addToast } = useToast();
  const t = useTranslation('admin');
  const refused = useStructureRefusal();
  const [isLoading, setIsLoading] = useState(false);
  // #821: the name in Arabic and English, and which one is the original. Until
  // the person picks, the original is the only language filled in, or the
  // language they are reading in.
  const readerLanguage = useLanguageCode();
  const [names, setNames] = useState<BilingualValue>({});
  const [chosenLanguage, setChosenLanguage] = useState<BilingualLanguage | null>(null);
  const [nameError, setNameError] = useState<string | null>(null);
  const filled = Object.keys(cleanLocalizedText(names));
  const nameLanguage: BilingualLanguage =
    chosenLanguage ??
    (filled.length === 1 && (filled[0] === 'ar' || filled[0] === 'en')
      ? filled[0]
      : readerLanguage === 'ar'
        ? 'ar'
        : 'en');
  const [description, setDescription] = useState('');
  // Initialised from the (possibly pre-selected) parent. The page remounts this
  // modal per open via a `key` tied to defaultParentId, so the initial value is
  // always correct without a sync effect.
  const [parentId, setParentId] = useState<string>(
    defaultParentId !== null ? String(defaultParentId) : 'null'
  );

  const handleCreate = async () => {
    const cleaned = cleanLocalizedText(names);
    const original = cleaned[nameLanguage] ?? '';
    if (original === '') {
      setNameError(
        Object.keys(cleaned).length === 0
          ? t('ous.create.validation.nameRequired', 'Name is required')
          : t('ous.create.validation.originalRequired', 'Fill in the name in the original language.')
      );
      return;
    }
    setNameError(null);

    try {
      setIsLoading(true);
      const payload: components['schemas']['OuCreateRequest'] = {
        name: original,
        names: cleaned,
        name_language: nameLanguage,
        description: description.trim(),
      };

      if (parentId && parentId !== 'null') {
        payload.parent_id = parseInt(parentId, 10);
      }

      const { response, error } = await api.POST('/api/v1/ous', { body: payload });

      if (!response.ok) {
        throw new Error(
          refused(error, t('ous.create.error', 'Failed to create organizational unit'))
        );
      }

      addToast(t('ous.create.success', 'Organizational unit created successfully'), 'success');
      setNames({});
      setChosenLanguage(null);
      setNameError(null);
      setDescription('');
      setParentId('');
      onSuccess();
    } catch (error) {
      const message =
        error instanceof Error
          ? error.message
          : t('ous.create.error', 'Failed to create organizational unit');
      addToast(message, 'error');
    } finally {
      setIsLoading(false);
    }
  };

  const handleOpenChange = (open: boolean) => {
    if (!open) {
      setNames({});
      setChosenLanguage(null);
      setNameError(null);
      setDescription('');
      setParentId('');
      onClose();
    }
  };

  return (
    <Dialog open={isOpen} onOpenChange={handleOpenChange}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('ous.create.title', 'Create Organizational Unit')}</DialogTitle>
          <DialogDescription>
            {t('ous.create.subtitle', 'Add a new organizational unit to your organization')}
          </DialogDescription>
        </DialogHeader>

        <div className="space-y-4">
          <LocalizedNameField
            id="ou-create-name"
            label={t('ous.create.name.label', 'Name *')}
            names={names}
            originalLanguage={nameLanguage}
            onNamesChange={setNames}
            onOriginalLanguageChange={setChosenLanguage}
            disabled={isLoading}
            error={nameError}
          />

          <div>
            <label className="text-sm font-medium">
              {t('ous.create.description.label', 'Description')}
            </label>
            <Textarea
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              placeholder={t(
                'ous.create.description.placeholder',
                'Optional description for this OU'
              )}
              disabled={isLoading}
              rows={3}
            />
          </div>

          <div>
            <label className="text-sm font-medium">{t('ous.create.parent.label', 'Parent OU')}</label>
            <Select value={parentId} onValueChange={setParentId} disabled={isLoading}>
              <SelectTrigger>
                <SelectValue
                  placeholder={t('ous.create.parent.placeholder', 'Select a parent OU (optional)')}
                />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="null">{t('ous.create.parent.none', 'None (Root OU)')}</SelectItem>
                {ous.map((ou) => (
                  <SelectItem key={ou.id} value={ou.id.toString()}>
                    {ou.name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>

          <div className="flex justify-end gap-3">
            <Button
              variant="outline"
              onClick={onClose}
              disabled={isLoading}
            >
              {t('ous.create.cancel', 'Cancel')}
            </Button>
            <Button
              onClick={handleCreate}
              disabled={isLoading}
            >
              {isLoading
                ? t('ous.create.submitting', 'Creating...')
                : t('ous.create.submit', 'Create')}
            </Button>
          </div>
        </div>
      </DialogContent>
    </Dialog>
  );
}
