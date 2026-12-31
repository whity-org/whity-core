/**
 * Why a language or a translation could not be saved, in the reader's language
 * (#3480). Shared by the Languages and the Translations pages.
 */
import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

export function useLanguageRefusal(): (answer: unknown, fallback: string, status?: number) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback, status) => {
      const body = (answer ?? {}) as { error?: unknown; required?: unknown; details?: Record<string, unknown> | null };
      const details = body.details ?? {};
      const limit = typeof details.limit === 'number' ? details.limit : 0;
      const words = {
        not_allowed: t('languages.refused.notAllowed', 'You don’t have the permission for this. Ask an administrator.'),
        operator_only: t('languages.refused.operatorOnly', 'Only whoever runs this Whity installation can change the languages.'),
        code_invalid: t('languages.refused.codeInvalid', 'Write a language code, such as ar or en-US.'),
        name_missing: t('languages.refused.nameMissing', 'Give the language a name.'),
        language_exists: t('languages.refused.languageExists', 'There is already a language with this code.'),
        language_gone: t('languages.refused.languageGone', 'This language isn’t here any more. Load the page again.'),
        too_long: t('languages.refused.tooLong', 'This is too long. Write {n} characters or fewer.', { n: limit }),
        domain_invalid: t('translations.refused.domainInvalid', 'Choose the part of the app the text belongs to, such as auth.'),
        key_missing: t('translations.refused.keyMissing', 'Write the key of the text.'),
        text_missing: t('translations.refused.textMissing', 'Write the translation.'),
        translation_exists: t('translations.refused.exists', 'This text already has a translation here. Change that one instead.'),
        translation_gone: t('translations.refused.gone', 'This translation isn’t here any more. Load the page again.'),
        shared_only: t('translations.refused.sharedOnly', 'This workspace has no words of its own. Change the translation everyone sees instead.'),
      };
      // A refused language code sends back what was typed as `code`, so the reason comes first.
      const said = { ...body, details: { ...details, code: details.reason ?? details.code } };
      return refusedText(said, language, words, fallback, status);
    },
    [language, t]
  );
}
