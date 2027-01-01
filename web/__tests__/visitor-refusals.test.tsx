/** #3480: why a message to a business wasn't sent, or its customer area changed, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useAreaRefusal } from '@/components/customer-area/use-area-refusal';
import { useVisitorChatRefusal } from '@/components/messages/use-visitor-chat-refusal';
import { useSettingsRefusal } from '@/app/(protected)/admin/settings/use-settings-refusal';
import { codedAnswer } from '@/lib/refused-text';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

const root = path.resolve(__dirname, '../..');
const read = (file: string) => fs.readFileSync(path.join(root, file), 'utf8');
const codes = (file: string) => [...read(file).matchAll(/'(?:code|reason)' => '([a-z_]+)'/g)].map((match) => match[1] ?? '');
const answer = (code: string) => ({ error: 'The sentence', details: { code } });

beforeEach(() => {
  language = 'ar';
});

it('words why a visitor’s message wasn’t sent', () => {
  const said = renderHook(() => useVisitorChatRefusal()).result.current;
  expect(said(answer('email_wrong'), 'the fallback')).toContain('leave it empty');
  expect(said(undefined, 'the fallback')).toBe('the fallback');
  expect(said({ error: 'The sentence' }, 'the fallback')).toBe('The sentence');
  const words = read('web/components/messages/use-visitor-chat-refusal.ts');
  const found = [...new Set([...codes('src/Api/PublicChatApiHandler.php'), 'message_empty'])];
  expect(found.length).toBeGreaterThan(2);
  expect(found.filter((code) => !words.includes(`        ${code}:`))).toEqual([]);
});

it('words the same in the customer area', () => {
  const said = renderHook(() => useAreaRefusal()).result.current;
  expect(said(answer('messages_off'), 'the fallback')).toContain('doesn’t take messages');
  expect(said(answer('message_empty'), 'the fallback')).toBe('«Write a message first.»');
  expect(codes('src/Api/CustomerAreaApiHandler.php')).toContain('messages_off');
  // What no screen has words for says only that it didn't work.
  expect(said(codedAnswer({ error: 'This page is not here.' }), 'the fallback')).toBe('the fallback');
});

it('leaves an English reader the server’s sentence', () => {
  language = 'en';
  expect(renderHook(() => useVisitorChatRefusal()).result.current(answer('email_wrong'), 'the fallback')).toBe('The sentence');
});

it('has words for every code the customer area’s settings are refused with', () => {
  const words = read('web/app/(protected)/admin/settings/use-settings-refusal.ts');
  const found = codes('src/Api/CustomerAreaSettingsApiHandler.php');
  expect(found).toContain('screen_gone');
  // The screen asks for the confirmation itself.
  expect(found.filter((code) => code !== 'confirm_required' && !words.includes(`        ${code}:`))).toEqual([]);
  const said = renderHook(() => useSettingsRefusal()).result.current;
  expect(said({ error: 'x', details: { reason: 'not_customer_grade' } }, 'the fallback', 409)).toContain('people who work here');
});
