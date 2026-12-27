import { nameToGreet } from '@/lib/my-name';

const who = (display_name: string | null, email = 'quiet-42@example.test') => ({ display_name, email });

test('people are greeted by their first name, and not by a piece of their address', () => {
  expect(nameToGreet(who('Rana Haddad'), null)).toBe('Rana');
  expect(nameToGreet(who('سارة حداد'), { kind: 'confirm' })).toBe('سارة');
  expect(nameToGreet(who('quiet-42'), { kind: 'ask' })).toBeNull();
  // They pressed "Not now": nobody asks any more, and there is still no name.
  expect(nameToGreet(who('quiet-42'), null)).toBeNull();
  expect(nameToGreet(who('omar', 'omar@example.test'), null)).toBe('omar');
  expect(nameToGreet(who(null), null)).toBeNull();
  expect(nameToGreet(null, null)).toBeNull();
});
