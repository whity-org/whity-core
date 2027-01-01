/** #3480: why an ownership change, a reset or a connection to Whity ID was refused, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useWhityIdRefusal } from '@/components/admin/use-whity-id-refusal';
import { useRecoveryRefusal } from '@/components/security/use-recovery-refusal';
import { useOwnershipRefusal } from '@/lib/ownership-words';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string) => `«${english}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

beforeEach(() => {
  language = 'ar';
});

type Hook = typeof useOwnershipRefusal;
const said = (hook: Hook, details: unknown, status = 409) =>
  renderHook(() => hook()).result.current({ error: 'The server’s sentence', details }, 'the fallback', status);

const root = path.resolve(__dirname, '../..');
const read = (file: string) => fs.readFileSync(path.join(root, file), 'utf8');
const found = (file: string, pattern: RegExp) => [...read(file).matchAll(pattern)].map((match) => match[1] ?? '');
const without = (codes: string[], hook: string) => [...new Set(codes)].filter((code) => !read(hook).includes(`        ${code}: t(`));

it('says why, and keeps the server’s sentence for an English reader or an unknown reason', () => {
  expect(said(useOwnershipRefusal, { code: 'last_admin' })).toContain('only administrator');
  expect(said(useRecoveryRefusal, { reason: 'same_admin' })).toContain('A different administrator');
  expect(said(useWhityIdRefusal, { code: 'connection_expired' })).toContain('Connect again');
  for (const hook of [useOwnershipRefusal, useRecoveryRefusal, useWhityIdRefusal]) {
    expect(said(hook, { code: 'not_known_yet' })).toBe('The server’s sentence');
    expect(said(hook, undefined, 500)).toBe('the fallback');
  }
  language = 'en';
  expect(said(useRecoveryRefusal, { reason: 'same_admin' })).toBe('The server’s sentence');
});

it('says no more about a missing request than that it is not waiting', () => {
  const gone = said(useRecoveryRefusal, { reason: 'request_gone' }, 404);
  expect(gone).toBe('«This request is no longer waiting. Load the page again.»');
});

it('has words for every code the server refuses with', () => {
  const ownership = found('src/Core/Tenant/OwnershipException.php', /public const [A-Z_]+ = '([a-z_]+)'/g);
  expect(ownership.length).toBeGreaterThan(10);
  expect(without([...ownership, ...found('src/Api/WorkspaceOwnersApiHandler.php', /'code' => '([a-z_]+)'/g)], 'web/lib/ownership-words.ts')).toEqual([]);

  const recovery = [
    ...found('src/Core/Identity/TwoFactorRecoveryService.php', /public const REFUSED_[A-Z_]+ = '([a-z_]+)'/g),
    ...found('src/Core/Identity/PasswordResetService.php', /public const REFUSED_[A-Z_]+ = '([a-z_]+)'/g),
    ...['TwoFactorRecoveryApprovalsApiHandler', 'PasswordResetApprovalsApiHandler'].flatMap((name) => found(`src/Api/${name}.php`, /'reason' => '([a-z_]+)'/g)),
  ];
  expect(recovery.length).toBeGreaterThan(5);
  expect(without(recovery, 'web/components/security/use-recovery-refusal.ts')).toEqual([]);

  const connector = read('src/Core/Identity/WhityIdConnector.php');
  const whityId = found('src/Core/Identity/WhityIdConnector.php', /(?:, |^ +)'([a-z_]+)'(?:\)|,\r?\n +\));/gm).filter((code) => connector.includes(`'${code}'`));
  expect(new Set(whityId).size).toBeGreaterThan(7);
  expect(without([...whityId, 'whity_id_failed', 'operator_only'], 'web/components/admin/use-whity-id-refusal.ts')).toEqual([]);
});
