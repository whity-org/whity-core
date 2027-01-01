/** WHIT-2180: every way a problem report is refused has words in the reader's language. */
import { renderHook } from '@testing-library/react';
import fs from 'node:fs';
import path from 'node:path';
import { useReportRefusal } from '@/components/problem-reports/use-report-refusal';
import { MAX_WORDS } from '@/components/problem-reports/answer-box';

let mockLanguage = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) => `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => mockLanguage };
});

const root = path.resolve(__dirname, '../..');
const php = ['src/Api/ProblemReportsApiHandler.php', 'src/Api/PublicProblemReportsApiHandler.php', ...fs.readdirSync(path.join(root, 'src/Core/ProblemReports')).map((file) => `src/Core/ProblemReports/${file}`)]
  .map((file) => fs.readFileSync(path.join(root, file), 'utf8'))
  .join('\n');
/** `new ReportRefused('sentence', 422, 'code'` and `['code' => 'code']`. */
const codes = [...php.matchAll(/ReportRefused\((?:'(?:[^'\\]|\\.)*'|[^,'])+,\s*\d{3},\s*'([a-z_]+)'/g), ...php.matchAll(/'code' => '([a-z_]+)'/g)].map((match) => match[1] ?? '');

const said = (details: Record<string, unknown>, status = 422) =>
  renderHook(() => useReportRefusal()).result.current({ error: 'The English sentence.', details }, 'the fallback', status);

it('reads the codes from the server', () => {
  const made = php.match(/new ReportRefused\(/g) ?? [];
  expect(codes.length).toBeGreaterThanOrEqual(made.length);
  expect(codes).toEqual(expect.arrayContaining(['words_too_long', 'picture_too_large', 'bot_check_needed', 'people_only', 'no_way_to_answer']));
});

it.each([...new Set(codes)])('has words for %s', (code) => {
  expect(said({ code, max: 4000, max_mb: 5 })).toMatch(/^«[^{}]+»$/);
});

it('says the limits, a pause after too many, and a missing permission', () => {
  expect(said({ code: 'words_too_long', max: 4000 })).toContain('4000');
  expect(said({ code: 'picture_too_large', max_mb: 5 })).toContain('5 MB');
  expect(said({}, 429)).toContain('Too many reports');
  expect(said({ required: 'problem_reports:manage' }, 403)).toContain('Your role');
});

it('counts as the server counts', () => {
  expect(php).toContain(`MAX_WORDS = ${MAX_WORDS};`);
});

it('has words in English too for what the page refuses itself', () => {
  mockLanguage = 'en';
  const say = renderHook(() => useReportRefusal()).result.current;
  expect(say({ details: { code: 'picture_wrong_type' } }, '')).toContain('must be a PNG or a JPG');
  expect(say({ error: 'The server’s sentence.', details: { code: 'picture_wrong_type' } }, '')).toBe('The server’s sentence.');
  mockLanguage = 'ar';
});
