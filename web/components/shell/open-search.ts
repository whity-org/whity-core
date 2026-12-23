/** Fired on `window` to open search, e.g. by the top bar's field. */
export const OPEN_COMMAND_PALETTE_EVENT = 'whity:open-command-palette';
/** Fired on `window` to put the cursor in the field that searches this page. */
export const FOCUS_PAGE_SEARCH_EVENT = 'whity:focus-page-search';

/** Words to search everywhere for. `fromPage`: a command typed in the page's field, which search goes back to. */
export interface SearchStart {
  words: string;
  fromPage?: boolean;
}

/** Without words: this page's own search if it has one, or everywhere. */
export function openSearch(from?: SearchStart): void {
  window.dispatchEvent(new CustomEvent(OPEN_COMMAND_PALETTE_EVENT, { detail: from }));
}

export function focusPageSearch(): void {
  window.dispatchEvent(new CustomEvent(FOCUS_PAGE_SEARCH_EVENT));
}
