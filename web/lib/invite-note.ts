/** The longest note an inviter may add; the server holds the same limit (InvitationNote). */
export const INVITE_NOTE_MAX = 300;

/** Whether the server would take it: plain words, with nothing a mail program makes a link of. */
export function isInviteNoteUsable(note: string): boolean {
  return note.trim().length <= INVITE_NOTE_MAX && !/:\/\/|[\p{L}\p{N}-]\.\p{L}{2,}/u.test(note);
}
