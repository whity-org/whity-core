/** #3480: why loyalty, or a business's own pages, refused somebody, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useAreaBookingRefusal, useAreaRefusal } from '@/components/customer-area/use-area-refusal';
import { useLoyaltyError, useLoyaltyReportError } from '@/components/loyalty/staff-bits';
import { LoyaltyRequestError } from '@/lib/loyalty/api';
import { ReportRequestError } from '@/lib/reports/api';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

const staff = (code: string | null, details: Record<string, unknown> = {}, field: string | null = null, status = 422) =>
  renderHook(() => useLoyaltyError()).result.current(new LoyaltyRequestError('Not saved', status, 'The server’s sentence', code, field, { code, ...details }));

beforeEach(() => {
  language = 'ar';
});

it('words a refusal for the team, with its numbers', () => {
  expect(staff('too_much', { count: 12500, most: 1000 })).toBe('«This earns 12,500. The most added at once is 1,000.»');
  expect(staff('number_range', { least: 1, most: 3650 }, 'expire_days')).toBe('«Type a whole number from 1 to 3,650.»');
  expect(staff('number_range', { least: 1, most: 1_000_000_000 }, 'amount_minor')).toBe('«That amount can’t be used. Type another one.»');
  expect(staff('most_rewards', {}, null, 409)).toContain('as many rewards as it can');
  expect(staff('not_known_yet')).toBe('The server’s sentence');
});

it('words a refusal for a customer', () => {
  const area = renderHook(() => useAreaRefusal()).result.current;
  expect(area({ error: 'x', details: { code: 'confirm_email' } }, 'Try again')).toBe('«Confirm your email address first, then try again.»');
  expect(area({ error: 'x', details: { code: 'expired' } }, 'Try again')).toContain('can no longer be answered here');
  expect(area(undefined, 'Try again')).toBe('Try again');
  const booking = renderHook(() => useAreaBookingRefusal()).result.current;
  expect(booking({ error: 'x', details: { code: 'call_to_move' } }, 422, 'Try again')).toContain('please call us');
  expect(booking({ error: 'x', details: [] }, 409, 'Try again')).toContain('just booked that time');
});

it('leaves an English reader the server’s sentence', () => {
  language = 'en';
  expect(staff('too_little')).toBe('The server’s sentence');
  expect(renderHook(() => useAreaBookingRefusal()).result.current({ error: 'Too soon.', details: { code: 'too_soon' } }, 422, 'Try again')).toBe('Too soon.');
});

it('words a refused report, and has words for every code a loyalty report refuses with', () => {
  const said = (error: unknown) => renderHook(() => useLoyaltyReportError()).result.current(error);
  expect(said(new ReportRequestError('x', 'Choose at most a year', { field: 'from', code: 'dates_long' }))).toBe('«Choose at most a year.»');
  expect(said(new Error('Failed to fetch'))).toBe('«The file wasn’t made. Try again.»');
  language = 'en';
  expect(said(new ReportRequestError('x', 'from is on or before to', { field: 'from', code: 'dates_order' }))).toBe('from is on or before to');

  const root = path.resolve(__dirname, '../..');
  const words = fs.readFileSync(path.join(root, 'web/components/loyalty/staff-bits.tsx'), 'utf8').split('function useLoyaltyReportError')[1] ?? '';
  for (const file of ['LoyaltyReportSource.php', 'Referrals/ReferralsReportSource.php']) {
    const source = fs.readFileSync(path.join(root, 'src/Core/Loyalty', file), 'utf8');
    const codes = [...source.matchAll(/new InvalidReportQueryException\(.*, '([a-z_]+)'\)/g)].map((match) => match[1] ?? '');
    expect(codes).toHaveLength((source.match(/new InvalidReportQueryException\(/g) ?? []).length);
    expect(codes.filter((code) => !words.includes(` ${code}: t(`))).toEqual([]);
  }
});

it('has words for every code loyalty refuses with', () => {
  const root = path.resolve(__dirname, '../..');
  const words = fs.readFileSync(path.join(root, 'web/components/loyalty/staff-bits.tsx'), 'utf8');
  // Only another program that adds points sends a reference; no screen of ours does.
  const elsewhere = ['external_ref'];
  const missing: string[] = [];
  let seen = 0;
  for (const file of ['LoyaltyAccounts.php', 'LoyaltyPrograms.php', 'Referrals/ReferralSettings.php', 'Referrals/Referrals.php']) {
    const source = fs.readFileSync(path.join(root, 'src/Core/Loyalty', file), 'utf8');
    const codes = [
      ...source.matchAll(/::conflict\('([a-z_]+)'/g),
      ...source.matchAll(/::field\(.*', '([a-z_]+)'(?:, \[.*\])?\)/g),
      ...source.matchAll(/::whole\(.*, '([a-z_]+)'\)/g),
    ];
    for (const [, code] of codes) {
      seen++;
      if (!elsewhere.includes(code) && !words.includes(`case '${code}'`) && !words.includes(` ${code}: t(`)) missing.push(code);
    }
  }
  expect(seen).toBeGreaterThan(35);
  expect(missing).toEqual([]);
});
