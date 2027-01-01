/** #3480: why a setting, a two-step rule, an identity provider or a translation was refused, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useSettingErrors, useSettingsRefusal } from '@/app/(protected)/admin/settings/use-settings-refusal';
import { useLanguageRefusal } from '@/app/(protected)/admin/languages/use-language-refusal';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name] ?? `{${name}}`))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

beforeEach(() => {
  language = 'ar';
});

const root = path.resolve(__dirname, '../..');
const read = (file: string) => fs.readFileSync(path.join(root, file), 'utf8');
const found = (file: string, pattern: RegExp) => [...read(file).matchAll(pattern)].map((match) => match[1] ?? '');

const setting = (answer: unknown, status?: number) => renderHook(() => useSettingsRefusal()).result.current(answer, 'the fallback', status);
const word = (answer: unknown, status?: number) => renderHook(() => useLanguageRefusal()).result.current(answer, 'the fallback', status);

const refused = {
  error: 'Validation failed',
  details: {
    timezone: 'timezone must be a valid IANA time zone identifier.',
    'mail.smtp.port': 'mail.smtp.port must be between 1 and 65535.',
    'other:key': 'Something new.',
    reasons: { timezone: { code: 'timezone_wrong' }, 'mail.smtp.port': { code: 'out_of_range', min: 1, max: 65535 }, 'other:key': { code: 'not_known_yet' } },
  },
};

it('says why each setting was refused, beside its field and in one message', () => {
  expect(renderHook(() => useSettingErrors()).result.current(refused)).toEqual({
    timezone: '«Choose a time zone from the list.»',
    'mail.smtp.port': '«Write a whole number from 1 to 65535.»',
    'other:key': 'Something new.',
  });
  expect(setting(refused)).toContain('«Timezone»: «Choose a time zone from the list.»');
  expect(setting(refused)).toContain('Something new.');
});

it('names the people who could not sign in, and the entry that is wrong', () => {
  const people = 'operator@example.test, second@example.test';
  const key = 'auth.password_login_enabled';
  const answer = (name: string, code: string) => ({ error: 'x', details: { [key]: 'x', reasons: { [key]: { code, name } } } });
  expect(setting(answer(people, 'operators_unlinked'))).toContain(`could not sign in: ${people}. Each of them can link it`);
  expect(setting(answer('x y!', 'page_unknown'))).toContain('“x y!” is not the id of a page');
});

it('keeps the server’s sentences for an English reader', () => {
  language = 'en';
  expect(setting(refused)).toBe('timezone must be a valid IANA time zone identifier. mail.smtp.port must be between 1 and 65535. Something new.');
  expect(setting({ error: 'A policy already exists for this scope', details: { code: 'policy_exists' } })).toBe('A policy already exists for this scope');
});

it('never shows a code, a permission’s id or a date as the message', () => {
  expect(setting({ error: 'Insufficient permissions', details: { required: 'settings:write', setting: 'timezone' } })).toContain('You don’t have the permission');
  expect(setting({ error: 'x', details: { code: 'reminded_today', last_reminded_at: '2026-12-30' } })).toContain('already reminded today');
  expect(setting({ error: 'x', details: { code: 'too_long', max: 255 } })).toContain('Write 255 characters or fewer');
  expect(setting({ error: 'Something new.', details: { code: 'not_known_yet' } })).toBe('Something new.');
  expect(setting({ error: 'Failed to fetch' }, 500)).toBe('the fallback');
});

it('words a refused language by its reason, not by the code that was typed', () => {
  expect(word({ error: 'x', details: { code: 'name_missing', reason: 'code_invalid' } })).toContain('Write a language code');
  expect(word({ error: 'x', details: { code: 'too_long', field: 'key', limit: 255 } })).toContain('Write 255 characters or fewer');
  expect(word({ error: 'Something new.' }, 422)).toBe('Something new.');
});

it('has words for every code the server refuses with', () => {
  const hook = read('web/app/(protected)/admin/settings/use-settings-refusal.ts');
  const why = found('src/Core/Settings/SettingWhy.php', /' => '([a-z_]+)',/g);
  const mail = found('src/Core/Mail/MailException.php', / => '(mail_[a-z_]+)',/g);
  expect(why.length).toBeGreaterThan(45);
  expect(mail.length).toBe(8);
  const settings = [
    ...why,
    ...mail,
    ...found('src/Core/Mail/SmtpAuthRejectedException.php', /return '([a-z_]+)'/g),
    ...['SettingsApiHandler', 'TwoFactorPoliciesApiHandler', 'MailSettingsApiHandler', 'IdentityProvidersApiHandler', 'InstanceApiHandler'].flatMap((name) =>
      found(`src/Api/${name}.php`, /'code' => (?:\$scopeType === 'ou' \? )?'([a-z_]+)'/g)
    ),
    'person_gone',
  ];
  expect(settings.filter((code) => !new RegExp(`^ +${code}: t\\(`, 'm').test(hook))).toEqual([]);

  const languages = read('web/app/(protected)/admin/languages/use-language-refusal.ts');
  const codes = ['LanguagesApiHandler', 'TranslationsApiHandler'].flatMap((name) => found(`src/Api/${name}.php`, /'(?:code|reason)' => '([a-z_]+)'/g));
  expect(new Set(codes).size).toBeGreaterThan(9);
  expect(codes.filter((code) => !languages.includes(`        ${code}: t(`))).toEqual([]);
});
