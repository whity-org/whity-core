"use client";

/** Why an invitation wasn't sent, and how many people the plan still has room for. */

import { useEffect, useRef } from "react";
import Link from "next/link";
import { Alert, AlertDescription } from "@whity/ui/alert";
import { Button } from "@whity/ui/button";
import { useTranslation } from "@whity/features/i18n";
import { useCapabilities } from "@/hooks/useCapabilities";
import { BILLING_VIEW } from "@/lib/capabilities";

/** What the plan includes and what is used of it; null when nothing is limited. */
export type InvitePlaces = { limit: number; used: number } | null | undefined;

/** Why an invitation wasn't sent, in the reader's words. */
export interface InviteRefusal {
  text: string;
  /** The plan is full: more room is bought on Billing. */
  full: boolean;
  /** Already a customer here: what makes them staff with the role that was asked for (WHIT-2341). */
  staff?: { id: number; roleId: number };
}

export function useInviteRefusal(): (error: unknown, response?: Response) => InviteRefusal {
  const t = useTranslation("admin");
  return (error, response) => {
    const details = (
      error as
        | { details?: { code?: string; reason?: string; field?: string; next?: { arguments?: { id?: unknown; role_id?: unknown } } } }
        | undefined
    )?.details;
    const said = (text: string): InviteRefusal => ({ text, full: false });
    if (details?.code === "seat_limit") {
      return {
        text: t(
          "invitations.refused.full",
          "Every place on the plan is used. Take back a waiting invitation, or move to a larger plan. Nobody already here is removed.",
        ),
        full: true,
      };
    }
    if (details?.code === "already_customer") {
      const { id, role_id: roleId } = details.next?.arguments ?? {};
      return typeof id === "number" && typeof roleId === "number"
        ? {
            ...said(t("invitations.refused.customer", "This person is already here as a customer, so no invitation was sent. Make them staff to give them this role.")),
            staff: { id, roleId },
          }
        : said(t("invitations.refused.customerThere", "This person is already in that workspace as a customer, so no invitation was sent. Open that workspace and choose Make staff for them in Users."));
    }
    if (details?.code === "already_invited") {
      return said(t("invitations.refused.invited", "This address already has an invitation waiting. If they can’t find it, send it again under Invitations."));
    }
    if (details?.code === "already_member") {
      return said(t("invitations.refused.member", "This person is already in the workspace. Find them in Users to change what they can do."));
    }
    if (details?.code === "invitation_gone") {
      return said(t("invitations.refused.gone", "That invitation is no longer open. It was accepted, revoked or replaced. If they still need one, invite them again."));
    }
    if (details?.reason === "exceeds_your_access") {
      return said(t("invitations.refused.role", "This role can do things you cannot, so you cannot give it to anyone. Choose another role, or ask somebody who has it to invite them."));
    }
    if (details?.code === "invitation_closed") {
      return said(t("invitations.refused.closed", "This invitation no longer works, because whoever sent it can no longer give its role. Revoke it and invite the person again."));
    }
    if (details?.code === "suspended") {
      return said(t("invitations.refused.suspended", "This person’s access to this workspace is suspended, so an invitation would not let them in. Give it back first, under Users with the Suspended filter."));
    }
    if (details?.code === "turned_down") {
      return said(t("invitations.refused.turnedDown", "This person’s registration was turned down, so an invitation would not let them in. Whoever reviews registrations can still approve it, under Approvals."));
    }
    if (details?.field === "email") {
      return said(t("invitations.refused.email", "This is not a complete email address. Check it and try again."));
    }
    if (details?.field === "role_id") {
      return said(t("invitations.refused.roleGone", "This role is no longer there. Close this window, open it again and choose another."));
    }
    if (details?.field === "name") {
      return said(t("invitations.refused.name", "Write the name with letters, up to 100 characters."));
    }
    if (details?.field === "note") {
      return said(t("invitations.note.refused", "Write what you will ask of them in plain words, up to 300 characters, with no web or email address."));
    }
    if (response?.status === 429) {
      return said(t("invitations.refused.tooMany", "Too many invitations were sent just now. Try again later."));
    }
    return said(t("invitations.refused.other", "The invitation was not sent. Check your connection and try again."));
  };
}

/** Where more places come from: Billing opens the workspace on screen, so for another one it is said in words. */
export function MorePlaces({ elsewhere }: { elsewhere: boolean }) {
  const t = useTranslation("admin");
  return elsewhere ? (
    <p>{t("invitations.places.elsewhere", "Open that workspace to add places.")}</p>
  ) : (
    <div>
      <OpenBilling />
    </div>
  );
}

function OpenBilling() {
  const t = useTranslation("admin");
  const { hasPermission } = useCapabilities();
  if (!hasPermission(BILLING_VIEW)) return null;
  return (
    <Button asChild variant="outline" size="sm" className="mt-2">
      <Link href="/billing">{t("invitations.places.billing", "Open Billing")}</Link>
    </Button>
  );
}

export function InviteRefused({
  refusal,
  elsewhere = false,
  makeStaff,
}: {
  refusal: InviteRefusal | null;
  elsewhere?: boolean;
  /** Offered when the person is a customer here: makes them staff with the role that was chosen. */
  makeStaff?: { role: string; busy: boolean; run: () => void };
}) {
  const t = useTranslation("admin");
  const shown = useRef<HTMLDivElement>(null);
  // It is last in the form, so on a phone it can come out behind the buttons.
  useEffect(() => shown.current?.scrollIntoView({ block: "center" }), [refusal]);
  if (refusal === null) return null;
  return (
    <Alert ref={shown} variant="destructive">
      <AlertDescription>
        {refusal.text}
        {refusal.full && <MorePlaces elsewhere={elsewhere} />}
        {refusal.staff !== undefined && makeStaff !== undefined && (
          <Button type="button" variant="outline" size="sm" className="mt-2 h-auto min-h-8 whitespace-normal" disabled={makeStaff.busy} onClick={makeStaff.run}>
            {t("invitations.refused.makeStaff", "Make staff as {role}", { role: makeStaff.role })}
          </Button>
        )}
      </AlertDescription>
    </Alert>
  );
}

export function PlacesUsed({ places, elsewhere }: { places: InvitePlaces; elsewhere: boolean }) {
  const t = useTranslation("admin");
  if (!places) return null;
  return (
    <div className="text-sm text-muted-foreground">
      {t("invitations.places.used", "{used} of {limit} places on the plan used", {
        used: places.used,
        limit: places.limit,
      })}
      {places.used >= places.limit && <MorePlaces elsewhere={elsewhere} />}
    </div>
  );
}
