/** #3480: why Chat could not do something, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { ChatError, chatRefused } from '@/components/chat/chat-api';
import { useChatErrorText } from '@/components/chat/use-chat-refusal';

let language = 'ar';
jest.mock('@whity/features/i18n', () => ({
  useTranslation: () => (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`,
  useLanguageCode: () => language,
}));

const said = (e: unknown) => renderHook(() => useChatErrorText()).result.current(e, 'the fallback');

beforeEach(() => {
  language = 'ar';
});

it('words a refusal with its names and numbers', () => {
  expect(said(new ChatError('The sentence', 422, { code: 'agent_not_theirs', agent: 'Mira', name: 'Emad Nasser' }))).toBe(
    '«Mira doesn’t work for Emad Nasser yet. Emad Nasser can set it up in Agents.»'
  );
  expect(said(chatRefused(422, { error: 'The sentence', details: { code: 'message_too_long', max: 500 } }))).toBe('«This is too long. Use at most 500 characters.»');
  expect(said(chatRefused(503, { error: 'The sentence', details: { code: 'file_not_stored' } }))).toBe('«The file could not be kept. Try again.»');
});

it('keeps the server’s sentence for an English reader, and says the fallback when nobody said why', () => {
  expect(said(new Error('Failed to fetch'))).toBe('the fallback');
  expect(said(new ChatError('', 500))).toBe('the fallback');
  language = 'en';
  expect(said(new ChatError('The sentence', 422, { code: 'message_empty' }))).toBe('The sentence');
});

it('is the same function when the language changes, and speaks the new one', () => {
  const { result, rerender } = renderHook(() => useChatErrorText());
  const before = result.current;
  const refusal = new ChatError('The sentence', 422, { code: 'message_empty' });
  expect(before(refusal, '')).toBe('«Write something first.»');
  language = 'en';
  rerender();
  expect(result.current).toBe(before);
  expect(before(refusal, '')).toBe('The sentence');
});

it('has words for every code the server refuses with', () => {
  const root = path.resolve(__dirname, '../..');
  const words = fs.readFileSync(path.join(root, 'web/components/chat/use-chat-refusal.ts'), 'utf8');
  const folder = path.join(root, 'src/Core/Chat');
  // Private chats, in folders of their own, have words of their own.
  const files = fs.readdirSync(folder).filter((file) => file.endsWith('.php')).map((file) => path.join(folder, file));
  files.push(path.join(root, 'src/Core/Messaging/MessagingService.php'));
  files.push(...['ChatApiHandler', 'MessagesApiHandler'].map((file) => path.join(root, `src/Api/${file}.php`)));
  const source = files.map((file) => fs.readFileSync(file, 'utf8')).join('\n');
  const codes = [
    ...source.matchAll(/reason: '([a-z_]+)'/g),
    ...source.matchAll(/ChatException\([^;]*, \d{3}, '([a-z_]+)'/g),
    ...source.matchAll(/\d{3}, \['code' => '([a-z_]+)'/g),
  ].map((match) => match[1] ?? '');
  expect(new Set(codes).size).toBeGreaterThan(90);
  expect([...new Set(codes)].filter((code) => !words.includes(`    ${code}:`))).toEqual([]);
});
