/** What a new owner reads while a page starts, and on Whity's own screens (WHIT-1973). */
import { act, renderHook } from '@testing-library/react';
import type { ReactNode } from 'react';
import { LanguageContext } from '@whity/features/i18n';
import { useProvidedBy } from '@/hooks/use-provided-by';
import { useTextsReady } from '@/hooks/use-texts-ready';

let mayReadPlugins = true;
let technical = true;
jest.mock('@whity/ui/display-preferences', () => ({ ...jest.requireActual('@whity/ui/display-preferences'), useDisplayPreferences: () => ({ showTechnicalDetails: technical }) }));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ hasPermission: () => mayReadPlugins }) }));

type Languages = NonNullable<React.ContextType<typeof LanguageContext>>;

const within = (value: Partial<Languages>) =>
  function Wrapper({ children }: { children: ReactNode }) {
    return <LanguageContext.Provider value={value as Languages}>{children}</LanguageContext.Provider>;
  };

test('a plugin is named, and Whity itself is not', () => {
  const { result } = renderHook(() => useProvidedBy());
  expect(result.current('Bakery')).toBe('Provided by the Bakery plugin.');
  expect(result.current('core')).toBeUndefined();
});

test('someone who doesn’t look after plugins isn’t told which one a page comes from', () => {
  mayReadPlugins = false;
  expect(renderHook(() => useProvidedBy()).result.current('Bakery')).toBeUndefined();
  mayReadPlugins = true;
  technical = false;
  expect(renderHook(() => useProvidedBy()).result.current('Bakery')).toBeUndefined();
  technical = true;
});

test('English needs no wait, and Arabic waits for its texts', () => {
  const ready = (value: Partial<Languages>) => renderHook(() => useTextsReady('admin'), { wrapper: within(value) }).result.current;
  expect(ready({ isLoading: false, currentLanguage: 'en', translations: {} })).toBe(true);
  expect(ready({ isLoading: true, currentLanguage: null, translations: {} } as Partial<Languages>)).toBe(false);
  expect(ready({ isLoading: false, currentLanguage: 'ar', translations: { auth: {} } })).toBe(false);
  expect(ready({ isLoading: false, currentLanguage: 'ar', translations: { admin: {} } })).toBe(true);
});

test('texts that never arrive hold nobody up', () => {
  jest.useFakeTimers();
  const { result } = renderHook(() => useTextsReady('admin'), {
    wrapper: within({ isLoading: false, currentLanguage: 'ar', translations: {} }),
  });
  expect(result.current).toBe(false);
  act(() => jest.advanceTimersByTime(3000));
  expect(result.current).toBe(true);
  jest.useRealTimers();
});
