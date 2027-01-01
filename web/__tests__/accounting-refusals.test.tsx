import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useAccountingErrorText, useAccountingLoadProblem } from '@/components/money/use-accounting-error-text';
import { AccountingRequestError } from '@/lib/accounting/api';

let language = 'en';
jest.mock('@whity/features/i18n', () => ({
  ...jest.requireActual('@whity/features/i18n'),
  useLanguageCode: () => language,
}));

const say = (error: unknown) => renderHook(() => useAccountingErrorText()).result.current(error);
const refusal = (about: Record<string, unknown>, server: string | null = 'lines[2].quantity must be more than 0', status = 422) =>
  new AccountingRequestError('The invoice could not be saved', status, server, null, about);

describe('why the books refused something', () => {
  beforeEach(() => {
    language = 'en';
  });

  it('never shows field names, in English either, and names the line', () => {
    expect(say(refusal({ why: 'quantity_zero', field: 'lines[2]' }))).toBe('Line 3: The quantity must be more than 0.');
  });

  it('fills in what the sentence names', () => {
    expect(say(refusal({ why: 'not_customer', field: 'contact_id', name: 'Orbit' }))).toBe('Orbit isn’t marked as a customer. Change that on their contact page first.');
  });

  it('keeps the server’s sentence for a reason nobody has words for yet', () => {
    expect(say(refusal({ why: 'something_new' }, 'Something new'))).toBe('Something new');
    expect(say(refusal({ why: 'toString' }, 'Something new'))).toBe('Something new');
  });

  it('does not show English for a failure without a reason to a reader of another language', () => {
    language = 'ar';
    expect(say(refusal({}, null, 500))).toBe('That didn’t work. Reload the page and try again.');
    language = 'en';
    expect(say(refusal({}, null, 500))).toBe('The invoice could not be saved');
  });

  it('says on the page why a report could not be made, and keeps the page’s words without a reason', () => {
    const load = (failure: unknown) => renderHook(() => useAccountingLoadProblem()).result.current(failure, 'The report could not be loaded.');
    expect(load(refusal({ why: 'dates_order', field: 'from' }))).toBe('The first day must be on or before the last day.');
    expect(load(refusal({ field: 'compare' }))).toBe('The report could not be loaded.');
    expect(load(new Error('Failed to fetch'))).toBe('The report could not be loaded.');
    expect(load(null)).toBe('The report could not be loaded.');
  });

  it('words every reason a report or an export of the books is refused with', () => {
    const root = path.resolve(__dirname, '../..');
    const words = fs.readFileSync(path.join(root, 'web/components/money/use-accounting-error-text.ts'), 'utf8');
    const reasons = ['src/Core/Accounting/FinancialReports.php', 'src/Core/Accounting/AccountingReports.php', 'src/Api/AccountingReportsApiHandler.php'].flatMap((file) =>
      [...fs.readFileSync(path.join(root, file), 'utf8').matchAll(/->because\('([a-z_]+)'/g)].map((match) => match[1] ?? '')
    );
    expect(new Set(reasons).size).toBe(3);
    expect(reasons.filter((why) => !words.includes(`        ${why}: t(`))).toEqual([]);
    expect(say(refusal({ why: 'report_months', limit: 24 }))).toContain('at most 24');
  });
});
