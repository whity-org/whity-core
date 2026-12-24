/**
 * WHIT-1837: Arabic month names follow the workspace's country, one set on the
 * whole screen. The table is the one the server's tests read, so the names a
 * browser writes are the names an email or a paper prints.
 */
import { render, screen } from '@testing-library/react';
import { DatePicker } from '@whity/ui/date-picker';
import { dateLocaleFor, formatDate, monthNames, readArabicMonths } from '../../packages/features/src/datetime/format';
import { readUiPreferences } from '@/lib/ui-preferences-shape';
import table from '../../tests/fixtures/arabic-months.json';

const SETS = ['levant', 'gregorian'] as const;

describe('Arabic month names', () => {
  it.each(SETS)('writes the server’s own names for %s', (set) => {
    expect(monthNames(dateLocaleFor('ar', set))).toEqual(table.names[set]);
    // The short form is the whole name in Arabic, as on a paper.
    expect(formatDate('2026-12-06', dateLocaleFor('ar', set))).toBe(`6 ${table.names[set][11]} 2026`);
  });

  it('gives every Arabic the workspace’s names, and leaves other languages alone', () => {
    expect(dateLocaleFor('ar-SA', 'levant')).toBe('ar-JO-u-nu-latn');
    expect(dateLocaleFor('ar-JO', 'gregorian')).toBe('ar-EG-u-nu-latn');
    expect(dateLocaleFor('en-US', 'levant')).toBe('en-GB-u-nu-latn');
    expect(dateLocaleFor('fr', 'levant')).toBe('fr-u-nu-latn');
    expect(dateLocaleFor(undefined, 'levant')).toBe('en-GB-u-nu-latn');
  });

  it('reads an answer it doesn’t know as an unknown country', () => {
    expect(readArabicMonths('levant')).toBe('levant');
    expect(readArabicMonths(undefined)).toBe('gregorian');
    expect(readUiPreferences({ data: { hideDates: false, arabicMonths: 'levant' } }).arabicMonths).toBe('levant');
    expect(readUiPreferences({ data: { hideDates: false, arabicMonths: 'x' } }).arabicMonths).toBe('gregorian');
    expect(readUiPreferences({ data: { hideDates: false } }).arabicMonths).toBeUndefined();
  });

  it.each(SETS)('shows the same names in the date picker for %s', (set) => {
    render(<DatePicker locale={dateLocaleFor('ar', set)} value="2026-12-06" />);
    expect(screen.getByText(`6 ${table.names[set][11]} 2026`)).toBeInTheDocument();
  });
});
