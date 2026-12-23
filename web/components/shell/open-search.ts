/** Fired on `window` to open search, e.g. by the top bar's field. */
export const OPEN_COMMAND_PALETTE_EVENT = 'whity:open-command-palette';

/** Words to start with, and the list on the screen to take them back to ("In this list"). */
export interface SearchStart {
  words: string;
  back: (words: string) => void;
}

export function openSearch(from?: SearchStart): void {
  window.dispatchEvent(new CustomEvent(OPEN_COMMAND_PALETTE_EVENT, { detail: from }));
}
