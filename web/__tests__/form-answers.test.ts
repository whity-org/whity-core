import { answersFrom } from '@/lib/form-answers';

describe('earlier form answers', () => {
  it('keeps numeric multiple-choice values as text', () => {
    expect(answersFrom({ year: [2025, 2026] }, new Set(), true)).toEqual({
      year: ['2025', '2026'],
    });
  });
});
