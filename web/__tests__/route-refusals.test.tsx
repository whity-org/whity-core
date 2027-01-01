/** #3480: why an answer, a signature or a question on a document's way was refused, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useRoutingRefusal } from '@/components/documents/use-routing-refusal';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

const said = (details: unknown) => renderHook(() => useRoutingRefusal()).result.current({ error: 'The server’s sentence', details }, 'Try again');

beforeEach(() => {
  language = 'ar';
});

it('says what to do next, with the names and numbers it needs', () => {
  expect(said({ code: 'worked_on', name: 'Awss Haddad' })).toContain('Awss Haddad has already worked on this');
  expect(said({ code: 'worked_on' })).toContain('Somebody has already worked on this');
  expect(said({ code: 'value_long', label: 'Reason', limit: 200 })).toBe('«“Reason” is too long. Use at most 200 characters.»');
  expect(said({ code: 'ask_fewer', limit: 10 })).toBe('«Ask at most 10 people at once.»');
});

it('words a signature by its reason, or by what to do when that says more', () => {
  expect(said({ reason: 'content_changed' })).toContain('Read it again before you sign');
  expect(said({ reason: 'second_factor_invalid' })).toContain('Ask for a new one');
  expect(said({ reason: 'second_factor_invalid', code: 'fresh_sign_in' })).toContain('Sign in again');
  expect(said({ reason: 'second_factor_required', code: 'no_email' })).toContain('no email address');
});

it('keeps the server’s sentence for an English reader, and for a reason it doesn’t know', () => {
  expect(said({ code: 'not_known_yet' })).toBe('The server’s sentence');
  expect(said([])).toBe('The server’s sentence');
  language = 'en';
  expect(said({ code: 'moved_on' })).toBe('The server’s sentence');
});

const root = path.resolve(__dirname, '../..');
const read = (file: string) => fs.readFileSync(path.join(root, file), 'utf8');

it('has words for every code the server refuses with', () => {
  const words = read('web/components/documents/use-routing-refusal.ts');
  const codes = new Set<string>();
  for (const file of [
    'src/Core/Document/Routing/DocumentRouter.php',
    'src/Core/Document/Routing/RouteStepInputs.php',
    'src/Core/Document/Opinion/RouteOpinions.php',
    'src/Core/Document/Question/RouteQuestions.php',
    'src/Core/Document/Signing/SigningService.php',
    'src/Core/Document/Signing/SigningSecondFactor.php',
    'src/Core/Document/Signing/SigningRefusedException.php',
    'src/Api/GuidedAskingApiHandler.php',
    'src/Api/GuidedReviewsApiHandler.php',
    'src/Api/RoutesApiHandler.php',
    'src/Api/DocumentRoutingApiHandler.php',
  ]) {
    const source = read(file);
    for (const match of [
      ...source.matchAll(/\['code' => '([a-z_]+)'/g),
      ...source.matchAll(/todo: (?:\$\w+ === self::\w+ \? )?'([a-z_]+)'/g),
      ...source.matchAll(/public const [A-Z_]+ = '([a-z_]+)';/g),
      ...source.matchAll(/'(value_[a-z]+)'/g),
    ]) {
      if (match[1] !== undefined && (file.endsWith('RefusedException.php') || !match[0].startsWith('public const'))) codes.add(match[1]);
    }
  }
  expect(codes.size).toBeGreaterThan(70);
  expect([...codes].filter((code) => !words.includes(`        ${code}:`))).toEqual([]);
});

it('says why the size of a group or a rule can’t be shown, on both screens that ask for it', () => {
  const codes = [...read('src/Api/UserGroupsApiHandler.php').matchAll(/\['code' => '(group_gone|rule_refused)'/g)].map((match) => match[1]);
  expect(new Set(codes).size).toBe(2);
  for (const file of ['web/components/documents/use-routing-refusal.ts', 'web/app/(protected)/admin/document-route-templates/use-route-refusal.ts']) {
    const words = read(file);
    expect(['not_allowed', ...codes].filter((code) => !words.includes(`        ${code}:`))).toEqual([]);
  }
});

it('never sends a question, or who asked it, with a refusal', () => {
  for (const file of ['src/Core/Document/Question/RouteQuestions.php', 'src/Api/GuidedReviewsApiHandler.php']) {
    const sent = [...read(file).matchAll(/\['code' => '[a-z_]+'(.*?)\]/g)].map((match) => match[1]).filter((rest) => rest !== '');
    expect(sent.every((rest) => /^, 'limit' => \w+::\w+$/.test(rest ?? ''))).toBe(true);
  }
});
