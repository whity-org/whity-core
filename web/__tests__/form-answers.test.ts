import { answersFrom } from '@/lib/form-answers';

const earlier = (data: Record<string, unknown>) => answersFrom(data, new Set(['photo']), true);

describe('earlier form answers', () => {
  it.each([
    ['stored as numbers', [2025, 2026], ['2025', '2026']],
    ['stored as text', ['2025', '2026'], ['2025', '2026']],
    ['numbers among words', [2025, 'later', '007'], ['2025', 'later', '007']],
    ['nothing chosen', [], []],
  ])('keeps a multiple choice: %s', (_name, stored, shown) => {
    expect(earlier({ year: stored })).toEqual({ year: shown });
  });

  it('keeps a table as rows, its numbers as text', () => {
    expect(earlier({ crew: [{ person: 7, lead: true, note: 'Sam' }, { person: '8', lead: false }] })).toEqual({
      crew: [{ person: '7', lead: true, note: 'Sam' }, { person: '8', lead: false }],
    });
  });

  it('keeps a single number as text and leaves out a signature', () => {
    expect(earlier({ total: 12, sign: { name: 'Sam Rivera' }, photo: true })).toEqual({ total: '12', photo: true });
  });
});
