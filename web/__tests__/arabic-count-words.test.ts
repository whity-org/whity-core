/** #3481: counts a screen used to fill in by itself now change their noun with the number in Arabic. */
import fs from 'node:fs';
import path from 'node:path';
import { interpolate } from '@whity/features/i18n';
import { undoWindowWords, type ProposalWords } from '@/components/agents/proposals';
import { fill } from '@whity/ui/editor/labels';

const catalogue = (domain: string): Record<string, string> =>
  JSON.parse(fs.readFileSync(path.resolve(__dirname, `../../database/i18n/ar/${domain}.json`), 'utf8')).keys;
const admin = catalogue('admin');
const documents = catalogue('documents');

const words = {
  minute: admin['approvals.undo.minute'],
  minutes: (n: number) => interpolate(admin['approvals.undo.minutes'], { n }, 'ar'),
  hour: admin['approvals.undo.hour'],
  hours: (n: number) => interpolate(admin['approvals.undo.hours'], { n }, 'ar'),
  day: admin['approvals.undo.day'],
  days: (n: number) => interpolate(admin['approvals.undo.days'], { n }, 'ar'),
} as ProposalWords;

it('says how long something can be undone with the right word for the number', () => {
  expect(undoWindowWords(60, words)).toBe('دقيقة واحدة');
  expect(undoWindowWords(5 * 60, words)).toBe('5 دقائق');
  expect(undoWindowWords(30 * 60, words)).toBe('30 دقيقة');
  expect(undoWindowWords(2 * 3600, words)).toBe('ساعتين');
  expect(undoWindowWords(3 * 86400, words)).toBe('3 أيام');
  expect(undoWindowWords(14 * 86400, words)).toBe('14 يومًا');
});

it('hands the number to a label of the document editor', () => {
  const replies = (values: Record<string, string | number>) => interpolate(documents['blockEditor.replies'], values, 'ar');
  expect([2, 4, 12].map((n) => fill(replies, { n }))).toEqual(['ردان', '4 ردود', '12 ردًا']);
  expect(fill('{n} replies', { n: 4 })).toBe('4 replies');
});
