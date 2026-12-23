import { renderHook } from '@testing-library/react';
import { useWhen } from '@/lib/use-when';

/** WHIT-1816: never "72 min ago" or "25 h ago". Noon, so no zone near UTC changes the day. */
describe('useWhen', () => {
  beforeEach(() => jest.useFakeTimers({ now: new Date(2026, 11, 23, 12, 0, 0) }));
  afterEach(() => jest.useRealTimers());

  it.each([
    [0, 'Just now'],
    [59, '59 min ago'],
    [72, '1 h ago'],
    [11 * 60, '11 h ago'],
    [13 * 60, 'Yesterday'],
    [25 * 60, 'Yesterday'],
  ])('%i minutes ago reads "%s"', (minutes, words) => {
    const { result } = renderHook(() => useWhen());
    expect(result.current(new Date(Date.now() - minutes * 60_000).toISOString())).toBe(words);
  });

  it('gives the date from the day before yesterday on', () => {
    const { result } = renderHook(() => useWhen());
    expect(result.current(new Date(2026, 11, 21, 12).toISOString())).toMatch(/21/);
  });
});
