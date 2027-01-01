/** #3480: why the plugin store, an install or an update refused, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useStoreRefusal } from '@/components/plugins/use-store-refusal';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name] ?? name))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

const said = (answer: unknown) => renderHook(() => useStoreRefusal()).result.current(answer, 'the fallback');

beforeEach(() => {
  language = 'ar';
});

it('words a refusal by its code or its reason', () => {
  expect(said({ error: 'x', details: { reason: 'revoked' } })).toBe('«Whity has withdrawn this version, so it can’t be installed.»');
  expect(said({ error: 'x', details: { max_bytes: 20971520, code: 'package_large' } })).toBe('«This package is too large. The most allowed is 20 MB.»');
  expect(said({ error: 'x', details: { plugin: 'Example', required: '^3', host: '2.1.0', code: 'plugin_incompatible' } })).toContain('(2.1.0)');
});

it('keeps another store’s own sentence, and the server’s for an English reader', () => {
  expect(said({ error: 'This plugin is not for sale.' })).toBe('This plugin is not for sale.');
  expect(said(undefined)).toBe('the fallback');
  language = 'en';
  expect(said({ error: 'The sentence', details: { code: 'store_unreachable' } })).toBe('The sentence');
});

it('words a missing permission, and says a crash in the screen’s own words', () => {
  expect(said({ error: 'Insufficient permissions', required: 'plugins:enable' })).toContain('You don’t have the permission');
  const failed = (status: number) => renderHook(() => useStoreRefusal()).result.current({ error: 'Failed to disable plugin' }, 'the fallback', status);
  expect(failed(500)).toBe('the fallback');
  expect(failed(422)).toBe('Failed to disable plugin');
  language = 'en';
  expect(failed(500)).toBe('Failed to disable plugin');
  expect(said({ error: 'Insufficient permissions', required: 'plugins:enable' })).toBe('Insufficient permissions');
});

it('is the same function on every render, so a screen does not load again and again', () => {
  const { result, rerender } = renderHook(() => useStoreRefusal());
  const before = result.current;
  rerender();
  expect(result.current).toBe(before);
});

it('has words for every code the store can be refused with', () => {
  const root = path.resolve(__dirname, '../..');
  const read = (file: string) => fs.readFileSync(path.join(root, file), 'utf8');
  const words = read('web/components/plugins/use-store-refusal.ts');
  const found = (file: string, pattern: RegExp) => [...read(file).matchAll(pattern)].map((match) => match[1] ?? '');
  const codes = [
    ...found('src/Api/InstallFromStoreApiHandler.php', /'(?:code|reason)' => '([a-z_]+)'/g),
    // Installing a file, turning on and off, uninstalling and bringing back.
    ...found('src/Api/PluginsApiHandler.php', /'(?:code|reason)' => '([a-z_]+)'/g),
    // A plugin of one workspace. Its manifest is for whoever builds it.
    ...found('src/Api/TenantPluginVersionsApiHandler.php', /'(?:code|reason)' => '(version_withdrawn|not_found)'/g),
    ...found('src/Core/Plugin/PluginOperatorGate.php', /'code' => '([a-z_]+)'/g),
    ...found('src/Core/Plugin/Store/WhityStoreConnector.php', /WhityStoreConnectException\([\s\S]*?\d{3},\s*'([a-z_]+)'\s*\)/g),
    ...found('src/Core/PluginInstaller.php', /'code' => '([a-z_]+)'/g),
    // Why a signature did not hold.
    ...found('src/Core/Plugin/Trust/PluginTrust.php', /'ok' => false, 'reason' => '([a-z_]+)'/g),
  ];
  for (const name of ['AlreadyInstalled', 'EnableMigrationFailed', 'ExtractionUnsafe', 'Incompatible', 'NameUnsafe']) {
    codes.push(...found(`src/Core/Exception/Plugin${name}.php`, /const CODE = '([a-z_]+)'/g));
  }
  codes.push(...found('src/Core/Exception/PluginInstallException.php', /const CODE = '([a-z_]+)'/g));
  // Two reasons that are answered as `unsigned`, and a question no screen asks.
  const inside = ['missing', 'no_keys', 'confirm_name'];
  expect(new Set(codes).size).toBeGreaterThan(45);
  expect([...new Set(codes)].filter((code) => !inside.includes(code) && !words.includes(`        ${code}: `))).toEqual([]);
});

it('knows every place connecting a store can fail', () => {
  const source = fs.readFileSync(path.resolve(__dirname, '../../src/Core/Plugin/Store/WhityStoreConnector.php'), 'utf8');
  const thrown = source.match(/new WhityStoreConnectException\(/g) ?? [];
  const coded = source.match(/new WhityStoreConnectException\((?:(?!new WhityStoreConnectException)[\s\S])*?\d{3},\s*'[a-z_]+'\s*\)/g) ?? [];
  expect(coded.length).toBe(thrown.length);
});
