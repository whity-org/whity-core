/** #3480: why a proposal or its catalog was refused, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useProposalsErrorText } from '@/components/proposals/use-proposals-refusal';
import { ProposalsRequestError } from '@/lib/proposals/api';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

const said = (details: Record<string, unknown>, status = 422) =>
  renderHook(() => useProposalsErrorText()).result.current(new ProposalsRequestError('Not saved', status, 'The server’s sentence', String(details.code ?? ''), details));

beforeEach(() => {
  language = 'ar';
});

it('words a refusal with its numbers', () => {
  expect(said({ code: 'number_range', min: 1, max: 365 })).toBe('«Type a whole number from 1 to 365.»');
  expect(said({ code: 'accepted' }, 409)).toBe('«This was already accepted.»');
  expect(said({ code: 'no_storage' }, 503)).toContain('Try again later');
});

it('keeps an add-on’s own reason, and never shows an English failure to an Arabic reader', () => {
  expect(said({ code: 'vetoed' }, 409)).toBe('The server’s sentence');
  expect(said({}, 500)).toBe('«This did not work. Try again.»');
  language = 'en';
  expect(said({ code: 'not_draft' }, 409)).toBe('The server’s sentence');
  expect(said({}, 500)).toBe('Not saved');
});

it('has words for every code the server refuses with', () => {
  const root = path.resolve(__dirname, '../..');
  const words = fs.readFileSync(path.join(root, 'web/components/proposals/use-proposals-refusal.ts'), 'utf8');
  const folder = path.join(root, 'src/Core/Proposals');
  // The import screen has words of its own.
  const files = fs.readdirSync(folder).filter((file) => file.endsWith('.php') && file !== 'OptionImports.php').map((file) => path.join(folder, file));
  files.push(...['ProposalRatesApiHandler', 'ProposalWorkApiHandler', 'ProposalsCatalogApiHandler'].map((file) => path.join(root, `src/Api/${file}.php`)));
  const source = files.map((file) => fs.readFileSync(file, 'utf8')).join('\n');
  const codes = [
    ...source.matchAll(/code: '([a-z_]+)'/g),
    // The code is the last argument, after a sentence that may hold anything.
    ...source.matchAll(/(?:conflict|\$problem|self::whole)\((?:'(?:\\.|[^'\\])*'|[^;'])*?,\s*'([a-z_]+)'\s*\)/g),
    ...source.matchAll(/\d{3}, \[(?:'field' => [^,]+, )?'code' => '([a-z_]+)'/g),
    ...source.matchAll(/string \$code = '([a-z_]+)'/g),
  ].map((match) => match[1] ?? '');
  expect(new Set(codes).size).toBeGreaterThan(80);
  expect([...new Set(codes)].filter((code) => code !== 'vetoed' && !words.includes(`        ${code}:`))).toEqual([]);
});
