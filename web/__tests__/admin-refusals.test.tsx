/** #3480: why a reporting key, a stamp, a domain, a template or a connected product was refused, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useAdminRefusal, useAdminResponseRefusal } from '@/components/admin/use-admin-refusal';
import { useAccountRefusal } from '@/components/use-account-refusal';
import { useCrmErrorText } from '@/components/crm/use-crm-refusal';
import { CrmRequestError } from '@/lib/crm/api';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

const said = (details: Record<string, unknown>, status = 422) =>
  renderHook(() => useAdminRefusal()).result.current({ error: 'The sentence', details }, 'the fallback', status);

beforeEach(() => {
  language = 'ar';
});

it('words a refusal with its number, and a field by its name in the reader’s language', () => {
  expect(said({ code: 'keys_many', max: 25 }, 409)).toContain('up to 25 working keys');
  expect(said({ code: 'field_needed', name: 'API key', name_ar: 'المفتاح' })).toBe('«Fill in “المفتاح”.»');
  expect(said({ code: 'account_other', name: '' }, 409)).toContain('the same one');
  expect(said({ code: 'numbering_wrong' })).toContain('{SEQ} once');
});

it('keeps a sentence nobody has words for, and the server’s own for an English reader', () => {
  expect(said({ code: 'product_refused' }, 502)).toBe('The sentence');
  expect(said({}, 500)).toBe('the fallback');
  language = 'en';
  expect(said({ code: 'keys_many', max: 25 }, 409)).toBe('The sentence');
});

it('reads a raw answer, also one that isn’t JSON', async () => {
  const read = renderHook(() => useAdminResponseRefusal()).result.current;
  const answer = (body: unknown, status: number) => ({ status, json: () => (body === undefined ? Promise.reject(new Error('no JSON')) : Promise.resolve(body)) }) as unknown as Response;
  expect(await read(answer({ error: 'x', details: { code: 'key_gone' } }, 404), 'the fallback')).toContain('no longer here');
  expect(await read(answer(undefined, 502), 'the fallback')).toBe('the fallback');
});

it('says what is wrong with a report’s dates, in English too', () => {
  const dates = (code: string) => renderHook(() => useCrmErrorText()).result.current(new CrmRequestError('Not loaded', 422, 'to is on or after from', code, 'to', { code }));
  expect(dates('period_wrong')).toContain('up to two years');
  language = 'en';
  expect(dates('period_wrong')).toContain('up to two years');
});

it('has words for every code the server refuses with', () => {
  const root = path.resolve(__dirname, '../..');
  const read = (file: string) => fs.readFileSync(path.join(root, file), 'utf8');
  const codes = (files: string[]) => {
    const source = files.map(read).join('\n');
    return new Set(
      [/'code' => '([a-z_]+)'/g, /code: '([a-z_]+)'/g, /why: '([a-z_]+)'/g, /, 4\d\d, '([a-z_]+)'/g, /, 5\d\d, '([a-z_]+)'/g, /StampImageRejectedException\(.*, '([a-z_]+)'\)/g].flatMap((pattern) =>
        [...source.matchAll(pattern)].map((match) => match[1] ?? '')
      )
    );
  };
  const missing = (found: Set<string>, hook: string) => [...found].filter((code) => !read(hook).includes(`        ${code}:`));

  const admin = codes([
    'src/Api/FeedKeysApiHandler.php',
    'src/Api/CompanyStampsApiHandler.php',
    'src/Api/TenantEmailDomainApiHandler.php',
    'src/Api/ConnectionsApiHandler.php',
    'src/Api/DocumentSourcesApiHandler.php',
    'src/Core/Connectors/ConnectionService.php',
    'src/Core/Document/Signing/StampImage.php',
  ]);
  expect(admin.size).toBeGreaterThan(35);
  // `product_` ends in why the connector failed; `product_refused` keeps the connector's own sentence.
  admin.delete('product_');
  ['product_sign_in', 'product_rate_limited', 'product_temporary'].forEach((code) => admin.add(code));
  // The document editor words these.
  admin.delete('suggestion_in_draft');
  admin.delete('blocks_many');
  expect(missing(admin, 'web/components/admin/use-admin-refusal.ts')).toEqual([]);

  const account = codes(['src/Api/MeIdentitiesApiHandler.php', 'src/Api/PasswordResetHandler.php']);
  expect(account.size).toBeGreaterThan(4);
  expect(missing(account, 'web/components/use-account-refusal.ts')).toEqual([]);
  expect(renderHook(() => useAccountRefusal()).result.current({ error: 'x', details: { code: 'password_short', limit: 12 } }, '')).toContain('at least');

  const reports = codes(['src/Core/Crm/PipelineReports.php']);
  expect(reports.size).toBe(2);
  expect(missing(reports, 'web/components/crm/use-crm-refusal.ts')).toEqual([]);
});
