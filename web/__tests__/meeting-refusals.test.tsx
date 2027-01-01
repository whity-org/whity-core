/** #3480: why a meeting, its body or a decision could not be changed, in plain words and the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useMeetingErrorText } from '@/components/meetings/use-meeting-refusal';
import { MeetingRequestError } from '@/lib/meetings/api';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

const said = (details: Record<string, unknown>, status = 422) =>
  renderHook(() => useMeetingErrorText()).result.current(new MeetingRequestError('ours', status, 'The server’s sentence', details), 'the fallback');

it.each(['ar', 'en'])('says it in plain words, in %s', (now) => {
  language = now;
  expect(said({ code: 'number_taken', number: 'B-7' })).toBe('«The number B-7 is already used by another decision. Use a different one.»');
  expect(said({ code: 'item_decided' }, 409)).toContain('can’t be removed');
  expect(said({}, 403)).toBe('«You can’t do that.»');
  expect(said({}, 500)).toBe('the fallback');
});

it('uses the words a route already has when a decision can’t move its document', () => {
  language = 'ar';
  expect(said({ code: 'withdrawn' })).toBe('«This was withdrawn, so nothing more can happen to it.»');
  language = 'en';
  expect(said({ code: 'withdrawn' })).toBe('The server’s sentence');
});

it('has words for every code the server refuses with', () => {
  const root = path.resolve(__dirname, '../..');
  const words = fs.readFileSync(path.join(root, 'web/components/meetings/use-meeting-refusal.ts'), 'utf8');
  const folder = path.join(root, 'src/Core/Convening');
  const files = fs.readdirSync(folder).filter((file) => file.endsWith('.php')).map((file) => path.join(folder, file));
  files.push(path.join(root, 'src/Api/ConveningBodiesApiHandler.php'));
  const source = files.map((file) => fs.readFileSync(file, 'utf8')).join('\n');
  const codes = [...source.matchAll(/\['code' => '([a-z_]+)'/g)].map((match) => match[1] ?? '');
  expect(new Set(codes).size).toBeGreaterThan(35);
  expect([...new Set(codes)].filter((code) => !words.includes(`        ${code}:`))).toEqual([]);
});
