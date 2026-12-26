"use client";

/** What the inviter will ask of the person: it goes into the invitation email (WHIT-2025). */

import { useState } from "react";
import { useTranslation } from "@whity/features/i18n";
import { Textarea } from "@whity/ui/textarea";
import { INVITE_NOTE_MAX, isInviteNoteUsable } from "@/lib/invite-note";
import type { RoleOption } from "./invite-dialogs";

/** Starts from the chosen role's own description, until the person writes something. */
export function useInviteNote(roleOptions: RoleOption[], role: string) {
  const [typed, setTyped] = useState<string | null>(null);
  const described = roleOptions.find((option) => option.value === role)?.description ?? "";
  return {
    note: typed ?? (isInviteNoteUsable(described) ? described : ""),
    write: (words: string) => setTyped(words),
    startAgain: () => setTyped(null),
  };
}

export function InviteNote({
  note,
  onChange,
  everyone = false,
}: {
  note: string;
  onChange: (note: string) => void;
  /** One note for a whole list. */
  everyone?: boolean;
}) {
  const t = useTranslation("admin");
  return (
    <div className="space-y-2">
      <label className="text-sm font-medium" htmlFor="invite-note">
        {everyone
          ? t("invitations.note.labelAll", "What will you ask of them all? (optional)")
          : t("invitations.note.label", "What will you ask of them? (optional)")}
      </label>
      <Textarea
        id="invite-note"
        dir="auto"
        rows={2}
        maxLength={INVITE_NOTE_MAX}
        value={note}
        onChange={(event) => onChange(event.target.value)}
        aria-describedby="invite-note-hint"
      />
      <p id="invite-note-hint" className="text-sm text-muted-foreground">
        {t("invitations.note.hint", "It is shown in the email.")}
      </p>
    </div>
  );
}
