/** Built-in roles in the reader's words, other roles as they were named (WHIT-1365). */
import { renderHook } from '@testing-library/react';
import { useMembershipRoles, useRoleWords } from '@/hooks/useRoleWords';

const arabic: Record<string, string> = { 'roles.builtIn.admin': 'مسؤول', 'roles.builtIn.user': 'عضو' };
let language = 'en';
jest.mock('@whity/features/i18n', () => ({
  useTranslation: () => (key: string, fallback: string) => (language === 'ar' ? (arabic[key] ?? fallback) : fallback),
}));

const words = (names: string[]) => {
  const { result } = renderHook(() => useRoleWords());
  return names.map((name) => result.current(name));
};

test('reads the built-in roles in English and in Arabic', () => {
  language = 'en';
  expect(words(['admin', 'user'])).toEqual(['Admin', 'Member']);
  language = 'ar';
  expect(words(['admin', 'user'])).toEqual(['مسؤول', 'عضو']);
});

test('leaves every other role as it was named', () => {
  language = 'ar';
  expect(words(['Branch manager', 'hello_viewer', 'مشرف', 'Admin'])).toEqual(['Branch manager', 'Hello viewer', 'مشرف', 'Admin']);
});

test('calls a customer a customer, whatever role is stored', () => {
  language = 'en';
  const { result } = renderHook(() => useMembershipRoles());
  expect(result.current({ role: 'user', kind: 'customer' })).toEqual(['Customer']);
  expect(result.current({ role: 'admin', roles: ['admin', 'Baker'], kind: 'member' })).toEqual(['Admin', 'Baker']);
});
