/**
 * What somebody wrote in a private chat and didn't send (WHIT-1791), for as
 * long as the page is open: opening another chat loses nothing. It belongs to
 * one person, and `AuthProvider` forgets all of it, in every tab, when somebody
 * else signs in or nobody is. It is never written to the device.
 */

const drafts = new Map<string, string>();

/** Null for a page that doesn't know who is there: nothing is kept then. */
export function privateDraftKey(person: number | null | undefined, address: string, chatId: number): string | null {
  return person ? `${person}:${address}/${chatId}` : null;
}

export function readPrivateDraft(key: string | null): string {
  return (key === null ? undefined : drafts.get(key)) ?? '';
}

export function keepPrivateDraft(key: string | null, text: string): void {
  if (key === null) return;
  if (text === '') drafts.delete(key);
  else drafts.set(key, text);
}

export function forgetPrivateDrafts(): void {
  drafts.clear();
}
