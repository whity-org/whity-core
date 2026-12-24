'use client';

import * as datetime from '@whity/features/datetime';

/**
 * The locale the design system's date picker writes in: the interface language
 * with the workspace's Arabic month names (WHIT-1837), as every other date on
 * the screen. Read through the namespace so a test that mocks
 * `@whity/features/datetime` with only `useDateDisplay` still renders the shared
 * Input and DatePicker wrappers: the hook is chosen once, when the module
 * loads, so every render calls the same one.
 */
export const useInterfaceLocale: () => string | undefined =
  typeof datetime.useDateLocale === 'function' ? datetime.useDateLocale : () => undefined;
