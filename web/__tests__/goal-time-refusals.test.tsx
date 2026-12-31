/** #3480: why a goal, a KPI or logged time was refused, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useGoalErrorText } from '@/components/goals/use-goal-refusal';
import { useTimeErrorText } from '@/components/time/use-time-refusal';
import { KpiRequestError } from '@/lib/goals/api';
import { TimeRequestError } from '@/lib/time/api';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

const goal = (details: Record<string, unknown>, status = 422) =>
  renderHook(() => useGoalErrorText()).result.current(new KpiRequestError('Not saved', status, 'The server’s sentence', details));
const time = (details: Record<string, unknown>, status = 422) =>
  renderHook(() => useTimeErrorText()).result.current(new TimeRequestError('Not saved', status, 'The server’s sentence', null, details));

beforeEach(() => {
  language = 'ar';
});

it('words a refusal with its numbers', () => {
  expect(goal({ code: 'most_goals', max: 500 }, 409)).toContain('already 500 open goals');
  expect(goal({ code: 'fewer_decimals', max: 2 })).toContain('The most is 2');
  expect(time({ code: 'day_full', hours: 23, minutes: 15 })).toContain('already has 23 h and 15 min');
  expect(time({ code: 'forbidden' }, 403)).toContain('your own time');
});

it('shows the server’s sentence in English, and for a reason it doesn’t know', () => {
  expect(goal({})).toBe('The server’s sentence');
  language = 'en';
  expect(goal({ code: 'goal_closed' }, 409)).toBe('The server’s sentence');
  expect(time({ code: 'running' }, 409)).toBe('The server’s sentence');
});

it('never shows an English failure to an Arabic reader', () => {
  expect(time({}, 500)).toBe('«This did not work. Try again.»');
  expect(goal({}, 500)).toContain('Check your connection');
});

it('has words for every code the server refuses with', () => {
  const root = path.resolve(__dirname, '../..');
  const read = (file: string) => fs.readFileSync(path.join(root, file), 'utf8');
  const missing = (words: string, files: string[], elsewhere: string[] = []) => {
    const source = files.map(read).join('\n');
    const codes = new Set([...source.matchAll(/code: (?:\$\w+(?: === 0)? \? )?'([a-z_]+)'(?: : '([a-z_]+)')?/g), ...source.matchAll(/\d{3}, \['code' => '([a-z_]+)'/g)].flatMap((match) => [match[1], match[2]]));
    codes.delete(undefined);
    expect(codes.size).toBeGreaterThan(10);
    return [...codes].filter((code) => !elsewhere.includes(code ?? '') && !read(words).includes(`        ${code}:`));
  };
  expect(missing('web/components/goals/use-goal-refusal.ts', ['Goals', 'GoalProgress', 'Kpis', 'KpiAmount', 'GoalsRejectedException'].map((file) => `src/Core/Goals/${file}.php`))).toEqual([]);
  // Only another program sends a reference or makes a time code; no screen here does.
  expect(missing('web/components/time/use-time-refusal.ts', ['src/Core/TimeLog/TimeLog.php', 'src/Core/TimeLog/TimeLogRejectedException.php'], ['external_ref_conflict', 'exists'])).toEqual([]);
});
