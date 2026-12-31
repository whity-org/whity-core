/** #3480: why a contact or one of the workspace's own fields wasn't saved, in the reader's language. */
import { renderHook } from '@testing-library/react';
import { useContactRefusal } from '@/components/contacts/use-contact-refusal';
import { useImportWords } from '@/components/import/use-import-words';
import { ContactRequestError } from '@/lib/contacts/api';
import { ImportRequestError } from '@/lib/import/api';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

const own = { code: 'own_not_number', name: 'Shirt size', name_ar: 'مقاس القميص' };
const refused = (details: Record<string, unknown>, status = 422) =>
  renderHook(() => useContactRefusal()).result.current(new ContactRequestError('Not saved', status, 'The server’s sentence', null, details));

beforeEach(() => {
  language = 'ar';
});

it('words a refused contact, naming the field as the form does', () => {
  expect(refused({ field: 'fields.shirt', ...own })).toBe('«مقاس القميص takes a number.»');
  expect(refused({ field: 'tax_number', code: 'contact_long', max: 60 })).toBe('««Tax number» is longer than 60 characters.»');
  expect(refused({ field: 'kind', code: 'contact_has_people', people: 3 }, 409)).toBe('«People work at this company: 3. Move them first.»');
  expect(refused({ field: 'website' })).toBe('The server’s sentence');
});

it('leaves an English reader the server’s sentence', () => {
  language = 'en';
  expect(refused({ field: 'fields.shirt', ...own })).toBe('The server’s sentence');
});

it('words the same field on an import row, and the row an import stopped at', () => {
  const words = renderHook(() => useImportWords((key) => key)).result.current;
  expect(words.why({ row: 4, action: 'skip', name: '', reason: 'Shirt size must be a number', why: own })).toBe('«مقاس القميص takes a number.»');
  expect(words.problem(new ImportRequestError(409, 'Row 5: no.', { row: 5, code: 'row_failed' }))).toContain('Row 5 couldn’t be brought in');
});
