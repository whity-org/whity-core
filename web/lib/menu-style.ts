/** Where the menu stands on a computer (WHIT-2332): at the side, or across the top. */
export type MenuStyle = 'sidebar' | 'topbar';

/** Undefined from a server that doesn't say, and then the skin's own layout counts. */
export function parseMenuStyle(value: unknown): MenuStyle | undefined {
  return value === 'sidebar' || value === 'topbar' ? value : undefined;
}
