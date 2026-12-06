/**
 * WHIT-1536: one convention for Arabic month names. The calendar and every
 * shown date use the Levantine names (كانون الأول, docs/design/08-arabic.md);
 * the date picker read bare `ar` as the Egyptian ones (ديسمبر).
 */
import { pickerLocale } from '@whity/ui/date-picker';

describe('the date picker’s Arabic', () => {
  it('reads bare Arabic as Jordan’s, as every other date does', () => {
    expect(pickerLocale('ar')).toBe('ar-JO');
    expect(pickerLocale('ar-u-nu-latn')).toBe('ar-JO');
    const month = new Intl.DateTimeFormat(pickerLocale('ar'), { month: 'long' }).format(new Date(2026, 11, 6));
    expect(month).toBe('كانون الأول');
  });

  it('keeps a region the reader chose, and every other language', () => {
    expect(pickerLocale('ar-EG')).toBe('ar-EG');
    expect(pickerLocale('en')).toBe('en');
    expect(pickerLocale('fr-FR')).toBe('fr-FR');
  });
});
