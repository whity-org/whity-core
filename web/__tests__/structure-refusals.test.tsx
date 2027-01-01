/** #3480: a unit's or a workspace's name in several languages, refused in the reader's language. */
import { renderHook } from '@testing-library/react';
import fs from 'node:fs';
import path from 'node:path';
import { useStructureRefusal } from '@/components/use-structure-refusal';

jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => 'ar' };
});

it('words every way a name in several languages is refused, with its limit', () => {
  const said = (details: Record<string, unknown>) => renderHook(() => useStructureRefusal()).result.current({ error: 'names.en is wrong', details }, 'the fallback');
  expect(said({ code: 'text_empty' })).toBe('«Enter a name.»');
  expect(said({ code: 'text_long', max: 255 })).toBe('«That text is too long. The most allowed is 255 characters.»');

  const root = path.resolve(__dirname, '../..');
  const thrown = [...fs.readFileSync(path.join(root, 'src/Core/i18n/LocalizedText.php'), 'utf8').matchAll(/'code' => '([a-z_]+)'/g)].map((match) => match[1] ?? '');
  expect(new Set(thrown)).toEqual(new Set(['text_empty', 'text_long']));
  // Every screen with such names has words for both codes.
  for (const file of ['use-structure-refusal.ts', 'loyalty/staff-bits.tsx', 'platform/use-platform-refusal.ts', 'calendar/use-calendar-words.ts', 'goals/use-goal-refusal.ts']) {
    const words = fs.readFileSync(path.join(root, 'web/components', file), 'utf8');
    for (const code of thrown) expect(words).toMatch(new RegExp(` ${code}: t\\(|case '${code}'`));
  }
});
