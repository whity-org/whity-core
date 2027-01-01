'use client';

import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { ContactRequestError, contactErrorText } from '@/lib/contacts/api';
import { refusedText } from '@/lib/refused-text';
import { useOwnFieldWords } from './use-own-field-words';

/**
 * Why a contact, or one of the workspace's own fields, wasn't saved, in the reader's language (#3480).
 * `fallback` is for a refusal nobody has words for; without it that reads in English.
 */
export function useContactRefusal(): (error: unknown, fallback?: string) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const ownFieldWords = useOwnFieldWords();

  return (error, fallback) => {
    const ours = fallback !== undefined && language !== 'en';
    if (!(error instanceof ContactRequestError)) return ours ? fallback : contactErrorText(error);
    const said = ours && error.status !== 422 ? fallback : contactErrorText(error);
    // A 403 with no reason names a permission.
    const details: Record<string, unknown> = error.status === 403 && error.reason === null ? { code: 'not_allowed', ...error.details } : error.details;
    const text = (key: string) => String(details[key] ?? '');
    const name = text(language === 'ar' && details.name_ar !== undefined ? 'name_ar' : 'name');
    const fields: Record<string, string> = {
      name: t('contacts.field.name', 'Name'),
      contact_person: t('contacts.field.contactPerson', 'Contact person'),
      email: t('contacts.field.email', 'Email'),
      mobile: t('contacts.field.mobile', 'Mobile'),
      phone: t('contacts.field.phone', 'Phone'),
      tax_number: t('contacts.field.taxNumber', 'Tax number'),
      payment_terms: t('contacts.field.paymentTerms', 'How they pay'),
      address: t('contacts.field.address', 'Address'),
      job_title: t('contacts.field.jobTitle', 'Job title'),
      website: t('contacts.field.website', 'Website'),
      notes: t('contacts.field.notes', 'Notes'),
    };
    const field = fields[text('field')] ?? text('field');
    const words = {
      not_allowed: t('contacts.refused.notAllowed', 'You don’t have the permission for this. Ask an administrator.'),
      rate_limited: t('contacts.refused.tooManyTries', 'Too many tries. Wait a few minutes, then try again.'),
      contact_gone: t('contacts.refused.contactGone', 'This contact isn’t here any more.'),
      ...ownFieldWords(details),
      own_needed: t('contacts.refused.ownNeeded', '{name} needs a value.', { name }),
      field_name_taken: t('contacts.refused.fieldNameTaken', 'Every record already has a field with this name. Choose another name.'),
      fields_many: t('contacts.refused.fieldsMany', 'A record can have up to {max} fields of your own.', { max: text('max') }),
      field_no_name: t('contacts.refused.fieldNoName', 'Give the field a name.'),
      field_name_long: t('contacts.refused.fieldNameLong', 'A field’s name is up to {max} characters.', { max: text('max') }),
      field_no_choices: t('contacts.refused.fieldNoChoices', 'Add at least one choice.'),
      field_choices_many: t('contacts.refused.fieldChoicesMany', 'A field can have up to {max} choices.', { max: text('max') }),
      field_of_plugin: t('contacts.refused.fieldOfPlugin', 'This field belongs to a plugin. It hides when the plugin is turned off and comes back when it is turned on.'),
      contact_no_name: t('contacts.refused.contactNoName', 'Give the contact a name.'),
      contact_no_kind: t('contacts.refused.contactNoKind', 'A contact is a customer, a supplier, or both.'),
      contact_own_address: t('contacts.refused.contactOwnAddress', 'This address is yours, so a colleague has to confirm it.'),
      contact_long: t('contacts.refused.contactLong', '{field} is longer than {max} characters.', { field, max: text('max') }),
      contact_email_wrong: t('contacts.refused.contactEmailWrong', 'This email address doesn’t look right.'),
      contact_number_wrong: t('contacts.refused.contactNumberWrong', 'The number under {field} doesn’t look right.', { field }),
      contact_person_gone: t('contacts.refused.contactPersonGone', 'This person is no longer in this workspace.'),
      contact_has_people: t('contacts.refused.contactHasPeople', 'People work at this company: {people}. Move them first.', { people: text('people') }),
      contact_company_gone: t('contacts.refused.contactCompanyGone', 'This company is no longer here. Choose another one.'),
      contact_tags_many: t('contacts.refused.contactTagsMany', 'A contact can have up to {max} tags.', { max: text('max') }),
    };
    return refusedText({ error: said, details }, language, words, said);
  };
}
