/**
 * WHIT-2342: which page a sign-in may go back to. The cases are the ones the
 * server's `ReturnPathTest` reads, so the two can't come to disagree.
 */
import { safeReturnPath, signInHref } from '@/lib/return-path';
import cases from '../../tests/fixtures/return-paths.json';

describe('the page a sign-in goes back to', () => {
  it.each(cases.kept)('keeps %s', (path) => {
    expect(safeReturnPath(path)).toBe(path);
  });

  it.each(cases.refused.map(({ why, path }) => [why, path]))('does not keep %s', (_why, path) => {
    expect(safeReturnPath(path)).toBeNull();
  });

  it('never leads off the site', () => {
    for (const path of cases.kept) {
      const there = new URL(path, 'https://app.example');
      expect(there.origin).toBe('https://app.example');
      expect(there.pathname + there.search + there.hash).toBe(path);
    }
  });

  it('names nothing when nothing was asked for', () => {
    expect(safeReturnPath(null)).toBeNull();
    expect(safeReturnPath(undefined)).toBeNull();
  });
});

describe('the address of the sign-in page', () => {
  it('carries the page, its query and its fragment', () => {
    expect(signInHref('/goals/3?tab=all#updates', '/dashboard')).toBe('/login?next=%2Fgoals%2F3%3Ftab%3Dall%23updates');
  });

  it.each(['/dashboard', '/home', '/', '/onboarding', '/tasks?token=abc'])('is plain for %s', (path) => {
    expect(signInHref(path, '/home')).toBe('/login');
  });
});
