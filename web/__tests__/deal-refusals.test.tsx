/** #3480: why a deal, a pipeline or a shared calendar refused somebody, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useCalendarWords } from '@/components/calendar/use-calendar-words';
import { useCrmErrorText } from '@/components/crm/use-crm-refusal';
import { CalendarRequestError } from '@/lib/calendar/api';
import { CrmRequestError } from '@/lib/crm/api';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language, useFormattingLocale: () => language, useLanguage: () => ({ language }) };
});

const deal = (details: Record<string, unknown>, status = 422) =>
  renderHook(() => useCrmErrorText()).result.current(new CrmRequestError('Not saved', status, 'The server’s sentence', String(details.code ?? ''), null, details));
const event = (details: Record<string, unknown>, status = 422) =>
  renderHook(() => useCalendarWords()).result.current.errorText(new CalendarRequestError('Not saved', status, 'The server’s sentence', null, String(details.code ?? ''), details), 'Try again');

beforeEach(() => {
  language = 'ar';
});

it('words a refused deal, with its numbers', () => {
  expect(deal({ code: 'text_long', max: 200 })).toBe('«This is too long. Use at most 200 characters.»');
  expect(deal({ code: 'stage_has_deals', open_deals: 3 }, 409)).toContain('open deals (3)');
  expect(deal({ code: 'closed' }, 409)).toContain('Reopen it');
  expect(deal({ code: 'closed', kind: 'lead' }, 409)).toContain('This lead is closed');
});

it('keeps a plugin’s own reason, and never shows an English failure to an Arabic reader', () => {
  expect(deal({ code: 'vetoed' }, 409)).toBe('The server’s sentence');
  expect(deal({}, 500)).toBe('«This did not work. Try again.»');
  language = 'en';
  expect(deal({}, 500)).toBe('Not saved');
  expect(deal({ code: 'closed' }, 409)).toBe('The server’s sentence');
});

it('words a refused shared event, and no longer blames the time for too many categories', () => {
  expect(event({ code: 'event_long', max: 366 })).toBe('«An event lasts at most 366 days.»');
  expect(event({ code: 'too_many_categories', max: 50 }, 409)).toContain('up to 50 categories');
  expect(event({ code: 'may_not_post' }, 403)).toContain('post to this calendar');
});

it('has words for every code the server refuses with', () => {
  const root = path.resolve(__dirname, '../..');
  const read = (file: string) => fs.readFileSync(path.join(root, file), 'utf8');
  const missing = (words: string, files: string[], elsewhere: string[] = []) => {
    const source = files.map(read).join('\n');
    const codes = new Set([...source.matchAll(/code: '([a-z_]+)'/g), ...source.matchAll(/\['code' => '([a-z_]+)'/g)].map((match) => match[1] ?? ''));
    expect(codes.size).toBeGreaterThan(10);
    return [...codes].filter((code) => !elsewhere.includes(code) && !read(words).includes(`        ${code}:`));
  };
  // A plugin's reason comes in the plugin's own words.
  expect(missing('web/components/crm/use-crm-refusal.ts', ['Activities', 'DealLinks', 'DealWonRouteSubject', 'Deals', 'Leads', 'Pipelines', 'CrmRejectedException'].map((file) => `src/Core/Crm/${file}.php`), ['vetoed'])).toEqual([]);
  expect(missing('web/components/calendar/use-calendar-words.ts', ['src/Core/Calendar/Shared/SharedEvents.php', 'src/Core/Calendar/Shared/SharedCategories.php', 'src/Api/SharedCalendarApiHandler.php'])).toEqual([]);
});
