'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';

/**
 * Why one of the workspace's own fields can't take a value, by the server's code
 * (#3480). A contact's form and an import both ask.
 */
export function useOwnFieldWords(): (values: Readonly<Record<string, unknown>>) => Record<string, string> {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (values) => {
      const text = (key: string) => String(values[key] ?? '');
      const name = text(language === 'ar' && values.name_ar !== undefined ? 'name_ar' : 'name');
      return {
        own_not_text: t('import.why.ownNotText', '{name} takes text.', { name }),
        own_long: t('import.why.ownLong', '{name} is longer than {max} characters.', { name, max: text('max') }),
        own_not_number: t('import.why.ownNotNumber', '{name} takes a number.', { name }),
        own_not_date: t('import.why.ownNotDate', '{name} takes a date, such as 2026-11-12.', { name }),
        own_not_yes_no: t('import.why.ownNotYesNo', '{name} takes yes or no.', { name }),
        own_not_choice: t('import.why.ownNotChoice', '{name} takes one of these: {choices}.', { name, choices: text('choices') }),
        own_not_list: t('import.why.ownNotList', '{name} takes a list of choices.', { name }),
        own_choice_unknown: t('import.why.ownChoiceUnknown', '“{value}” isn’t one of the choices for {name}.', { value: text('value'), name }),
        own_not_person: t('import.why.ownNotPerson', '{name} takes somebody in this workspace.', { name }),
        own_closed: t('import.why.ownClosed', '{name} can’t be filled in here.', { name }),
        own_gone: t('import.why.ownGone', 'This field is no longer there.'),
        own_locked: t('import.why.ownLocked', 'You can’t change this field.'),
      };
    },
    [language, t]
  );
}
