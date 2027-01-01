/** #3480: why the menu, a coupon or the opening hours could not be changed, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useCatalogueErrorText } from '@/components/catalogue/use-catalogue-refusal';
import { CatalogueRequestError } from '@/lib/catalogue/api';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

const said = (code: string | null, details: Record<string, unknown> = {}, status = 422, server = true) =>
  renderHook(() => useCatalogueErrorText()).result.current(new CatalogueRequestError('The sentence', status, null, code, details, server));

beforeEach(() => {
  language = 'ar';
});

it('words a refusal with its numbers, and one the stock made', () => {
  expect(said('photos_many', { max: 8 })).toBe('«The most photos allowed is 8. Remove one first.»');
  expect(said('needs_items', {}, 403, false)).toContain('not add new ones');
  expect(said('quantity_decimals', { limit: 2 })).toContain('The most decimals allowed here is 2');
});

it('keeps a sentence nobody has words for, and never shows our own English line to an Arabic reader', () => {
  expect(said('vetoed', {}, 409)).toBe('The sentence');
  expect(said(null, {}, 500, false)).toBe('«This did not work. Try again.»');
  language = 'en';
  expect(said('photos_many', { max: 8 })).toBe('The sentence');
});

it('has words for every code the server refuses with', () => {
  const root = path.resolve(__dirname, '../..');
  const read = (file: string) => fs.readFileSync(path.join(root, file), 'utf8');
  const words = read('web/components/catalogue/use-catalogue-refusal.ts') + read('web/components/inventory/use-inventory-refusal.ts');
  const source = [
    ...['AddOns', 'ListingMedia', 'Listings', 'Promotions'].map((file) => `src/Core/Catalogue/${file}.php`),
    'src/Core/Hours/OpeningHours.php',
    'src/Api/CatalogueApiHandler.php',
  ]
    .map(read)
    .join('\n');
  const codes = [
    ...source.matchAll(/code: '([a-z_]+)'/g),
    ...source.matchAll(/(?:\d{3}|status), \[(?:'field' => [^,]+, )?'code' => '([a-z_]+)'/g),
    ...source.matchAll(/self::number\(.*, '([a-z_]+)'\)/g),
  ].map((match) => match[1] ?? '');
  expect(new Set(codes).size).toBeGreaterThan(40);
  expect([...new Set(codes)].filter((code) => !words.includes(`        ${code}:`))).toEqual([]);
});
