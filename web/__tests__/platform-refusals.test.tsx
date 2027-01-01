/** #3480: why a platform, a vendor or an application refused something, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { usePlatformErrorText } from '@/components/platform/use-platform-refusal';
import { PlatformRequestError } from '@/lib/platform/api';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

const said = (details: Record<string, unknown>, status = 422) =>
  renderHook(() => usePlatformErrorText()).result.current(
    new PlatformRequestError(status, 'The sentence', typeof details.code === 'string' ? details.code : null, null, { error: 'The sentence', details })
  );

beforeEach(() => {
  language = 'ar';
});

it('says which remedy fits, where one code has more than one', () => {
  expect(said({ code: 'in_use', by: 'categories' }, 409)).toContain('Move or delete them first');
  expect(said({ code: 'in_use', by: 'vendors' }, 409)).toContain('another one first');
  expect(said({ code: 'in_use', by: 'plan' }, 409)).toContain('Archive it');
  expect(said({ code: 'already_vendor', here: true }, 409)).toContain('already on the platform');
  expect(said({ code: 'already_vendor' }, 409)).toContain('one at a time');
});

it('shows a rule’s limit as people type it', () => {
  expect(said({ code: 'value_high', max: 1250, unit: 'percent' })).toBe('«This can’t be more than 12.5%.»');
  expect(said({ code: 'value_low', min: 5, unit: 'days' })).toBe('«This can’t be less than 5.»');
  expect(said({ code: 'value_high', max: 100000, unit: 'money' })).not.toContain('100000');
});

it('keeps a plugin’s own reason, and says plainly when the server broke', () => {
  expect(said({ code: 'vetoed' }, 409)).toBe('The sentence');
  expect(said({}, 500)).toBe('«That didn’t work. Try again.»');
  expect(said({ code: 'payments_away' }, 503)).toContain('in a few minutes');
  expect(said({ required: 'platform:manage' }, 403)).toContain('don’t have the permission');
});

it('keeps the server’s sentence for an English reader, but where ours reads better', () => {
  language = 'en';
  expect(said({ code: 'key_taken' }, 409)).toBe('The sentence');
  expect(said({ code: 'wrong_status' }, 409)).toContain('has just changed');
});

it('says the same whether a platform is closed or was never there', () => {
  expect(said({ code: 'platform_gone' }, 404)).toBe('«There is no platform open here.»');
});

it('has words for every code the server refuses with', () => {
  const root = path.resolve(__dirname, '../..');
  const read = (file: string) => fs.readFileSync(path.join(root, file), 'utf8');
  const folder = 'src/Core/Platform';
  const source = [...fs.readdirSync(path.join(root, folder)).filter((file) => file.endsWith('.php')).map((file) => `${folder}/${file}`), 'src/Api/PlatformApiHandler.php', 'src/Api/PlatformMembershipApiHandler.php']
    .map(read)
    .join('\n');
  const found = (pattern: RegExp) => [...source.matchAll(pattern)].map((match) => match[1] ?? '');
  const codes = new Set([
    ...found(/code: '([a-z_]+)'/g),
    ...found(/'code' => '([a-z_]+)'/g),
    ...found(/conflict\('([a-z_]+)'/g),
    ...found(/, \d{3}, '([a-z_]+)'\)/g),
    ...found(/=> \['([a-z_]+)', \[/g),
    ...found(/notFound\('([A-Za-z]+)'\)/g).map((what) => `${what.toLowerCase()}_gone`),
  ]);
  expect(codes.size).toBeGreaterThan(50);
  // A plugin's objection comes in the plugin's own words.
  codes.delete('vetoed');
  const words = read('web/components/platform/use-platform-refusal.ts');
  expect([...codes].filter((code) => !words.includes(`        ${code}:`))).toEqual([]);
});
