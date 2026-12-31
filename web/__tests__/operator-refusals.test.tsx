/** #3480: why plans, promotions, affiliates and cash payments refused, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useOperatorRefusal } from '@/components/billing/use-operator-refusal';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

const said = (answer: unknown, feature?: string) => renderHook(() => useOperatorRefusal()).result.current(answer, 'the fallback', feature);

beforeEach(() => {
  language = 'ar';
});

it('words a refusal by its code, even when a field is called code', () => {
  expect(said({ error: 'Validation failed', details: { code: 'A code must be 64 characters or fewer.', name: 'A name is required.', reason: 'code_long', max: 64 } })).toBe(
    '«The code is too long. Use at most 64 characters.»'
  );
  expect(said({ error: 'x', details: { 'members.max': 'This reduces members.max', reason: 'reduces_access', workspaces: 3 } }, 'Staff members')).toBe(
    '«Workspaces on this tier now (3) get less of this at once: Staff members.»'
  );
  // A cash payment has both; `code` is the closer one.
  expect(said({ error: 'x', details: { reason: 'invalid_cash_payment', code: 'amount_wrong', max: 3, currency: 'JOD' } })).toBe(
    '«Type the amount as a number. JOD has up to 3 decimal places.»'
  );
  expect(said({ error: 'x', details: { amount_off: 'must be a positive number of minor units', reason: 'amount_wrong' } })).toBe('«Type an amount above zero.»');
});

it('leaves an English reader the field’s sentence, never the code', () => {
  language = 'en';
  expect(said({ error: 'Validation failed', details: { name: 'name is required', reason: 'name_missing' } })).toBe('name is required');
  expect(said({ error: 'Plan not found', details: { reason: 'plan_gone' } })).toBe('Plan not found');
  expect(said(undefined)).toBe('the fallback');
});

it('shows the server’s sentence for a code nobody worded yet', () => {
  expect(said({ error: 'Validation failed', details: { name: 'A new rule.', reason: 'new_rule' } })).toBe('A new rule.');
});

it('has words for every code these screens can be refused with', () => {
  const root = path.resolve(__dirname, '../..');
  const read = (file: string) => fs.readFileSync(path.join(root, file), 'utf8');
  const words = read('web/components/billing/use-operator-refusal.ts');
  const codes: string[] = [];
  for (const file of ['PlansApiHandler', 'PlanPricesApiHandler', 'PromotionsApiHandler', 'AffiliatesApiHandler']) {
    codes.push(...[...read(`src/Api/${file}.php`).matchAll(/'reason' => '([a-z_]+)'/g)].map((match) => match[1] ?? ''));
  }
  for (const file of ['Plan/PlanService', 'Plan/PlanPriceRepository', 'Promotion/PromotionRepository']) {
    for (const [call] of read(`src/Core/${file}.php`).matchAll(/new (?:Plan|Promotion)ValidationException\([\s\S]*?\);/g)) {
      // The code is the last plain word, before the numbers its words need.
      const code = /,\s*'([a-z_]+)'(?:,\s*\[[\s\S]*\])?\s*\);$/.exec(call)?.[1];
      if (code) codes.push(code);
    }
  }
  codes.push(...[...read('src/Core/Plan/PlanUsage.php').matchAll(/=> '(tier_[a-z_]+)'/g)].map((match) => match[1] ?? ''));
  for (const file of ['src/Core/Billing/Cash/CashPayments.php', 'src/Api/CashPaymentsApiHandler.php']) {
    codes.push(...[...read(file).matchAll(/'code' => '([a-z_]+)'/g)].map((match) => match[1] ?? ''));
  }
  expect(new Set(codes).size).toBeGreaterThan(45);
  expect([...new Set(codes)].filter((code) => !words.includes(`        ${code}: `))).toEqual([]);
});
