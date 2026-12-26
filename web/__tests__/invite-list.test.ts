import { addressesIn, parseInviteList } from '@/lib/invite-list';

const emails = (text: string) => parseInviteList(text).people.map((person) => [person.email, person.name]);

test('reads what people paste: lines, commas, semicolons, sheets and address books', () => {
  expect(emails('sara@example.test\nomar@example.test, lina@example.test; huda@example.test')).toEqual([
    ['sara@example.test', ''], ['omar@example.test', ''], ['lina@example.test', ''], ['huda@example.test', ''],
  ]);
  expect(emails('"Haddad, Sara" <Sara@Example.test>, Omar <omar@example.test>')).toEqual([
    ['sara@example.test', 'Haddad, Sara'], ['omar@example.test', 'Omar'],
  ]);
  expect(emails('سارة حداد\tsara@example.test\r\nomar@example.test\tعمر')).toEqual([
    ['sara@example.test', 'سارة حداد'], ['omar@example.test', 'عمر'],
  ]);
  expect(emails('a@example.test b@example.test، c@example.test؛ d@example.test').map(([email]) => email)).toEqual([
    'a@example.test', 'b@example.test', 'c@example.test', 'd@example.test',
  ]);
});

test('the same address twice is one person, and says so', () => {
  const list = parseInviteList('sara@example.test\nSARA@example.test');
  expect(list.people).toHaveLength(1);
  expect(list.repeated).toBe(1);
});

test('what is not an address stays visible', () => {
  expect(parseInviteList('sara@example.test\nomar(at)example.test\nlina@example').notAddresses).toEqual(['omar(at)example.test', 'lina@example']);
  expect(parseInviteList(' \n , ')).toEqual({ people: [], notAddresses: [], repeated: 0 });
});

test('the quick command keeps every address and names the words it left out', () => {
  expect(addressesIn('sara@example.test, omar@example.test to sales')).toEqual({
    text: 'sara@example.test\nomar@example.test', leftOut: ['to', 'sales'],
  });
  expect(addressesIn('')).toEqual({ text: '', leftOut: [] });
});
