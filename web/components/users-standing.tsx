"use client";

/**
 * Suspending somebody in this workspace, and giving their access back
 * (WHIT-2091): the same window and words from the people list and from the
 * person's own page.
 */

import { useState } from "react";
import { ConfirmAction } from "@whity/ui/confirm-action";
import { useTranslation } from "@whity/features/i18n";
import { useInvitationsSent } from "@/components/invitations/invitations-sent";
import { useApproverCoverage, wouldStrandTenant } from "@/hooks/useApproverCoverage";
import { api } from "@/lib/api/client";
import { useToast } from "@/lib/toast-context";

interface Person {
  id: number;
  name: string;
}

/** `suspend` opens the window; `giveBack` acts at once, since suspending again undoes it. */
export function useStanding(onChanged: () => void) {
  const t = useTranslation("admin");
  const { addToast } = useToast();
  const [person, setPerson] = useState<Person | null>(null);
  const [open, setOpen] = useState(false);

  const refusal = (body: unknown): string => {
    const details = (body as { details?: { code?: string; reason?: string; limit?: number } } | undefined)?.details;
    switch (details?.code ?? details?.reason) {
      case "is_owner":
        return t("users.standing.isOwner", "This person owns the workspace. Remove them as an owner in Settings › Owners first.");
      case "self":
        return t("users.standing.self", "You can’t suspend yourself.");
      case "exceeds_your_access":
        return t("users.standing.outranks", "This person has access you don’t have, so somebody with more access has to do this.");
      case "seat_limit":
        return t("users.standing.seats", "All {limit} staff places in your plan are taken. Free one, or move to a larger plan, and try again.", { limit: details?.limit ?? "" });
      case "not_active":
      case "not_suspended":
        return t("users.standing.already", "Somebody else changed this already. The list is up to date now.");
      default:
        return t("users.standing.error", "That didn’t work. Try again.");
    }
  };

  const send = async (path: "/api/v1/users/{id}/suspend" | "/api/v1/users/{id}/give-access-back", id: number): Promise<boolean> => {
    try {
      const { error, response } = await api.POST(path, { params: { path: { id } } });
      if (response.ok) return true;
      addToast(refusal(error), "error");
      if (response.status === 409) onChanged();
    } catch {
      addToast(refusal(undefined), "error");
    }
    return false;
  };

  const giveBack = async ({ id, name }: Person) => {
    if (!(await send("/api/v1/users/{id}/give-access-back", id))) return;
    addToast(t("users.standing.givenBack", "{name} can use this workspace again.", { name }), "success");
    onChanged();
  };

  return {
    suspend: ({ id, name }: Person) => {
      setPerson({ id, name });
      setOpen(true);
    },
    giveBack: (who: Person) => void giveBack(who),
    dialog: person && (
      <SuspendPerson
        person={person}
        open={open}
        onOpenChange={setOpen}
        onConfirm={async (revokeTicked, notRevoked) => {
          if (!(await send("/api/v1/users/{id}/suspend", person.id))) return;
          addToast(t("users.standing.suspended", "{name} is suspended. You can find them with the Suspended filter.", { name: person.name }), "success");
          if (!(await revokeTicked())) addToast(notRevoked, "error");
          onChanged();
        }}
      />
    ),
  };
}

function SuspendPerson({
  person,
  open,
  onOpenChange,
  onConfirm,
}: {
  person: Person;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onConfirm: (revokeTicked: () => Promise<boolean>, notRevoked: string) => Promise<void>;
}) {
  const t = useTranslation("admin");
  const { list, revokeTicked, notRevoked } = useInvitationsSent(person.id, open);
  const { coverage } = useApproverCoverage(open);

  return (
    <ConfirmAction
      open={open}
      onOpenChange={onOpenChange}
      variant="default"
      title={t("users.suspend.title", "Suspend {name}?", { name: person.name })}
      description={t(
        "users.suspend.description",
        "They are signed out of this workspace now and can’t use it until you give their access back. Their work stays. Their keys and connected apps stop until then. Their other workspaces are not affected. We don’t send them a message about it.",
      )}
      confirmLabel={t("users.suspend.confirm", "Suspend")}
      cancelLabel={t("users.suspend.cancel", "Cancel")}
      onConfirm={() => onConfirm(revokeTicked, notRevoked)}
    >
      {list}
      {wouldStrandTenant(coverage, person.id, null) && (
        <p role="alert" className="rounded-md border border-destructive/40 bg-destructive/10 p-3 text-sm text-destructive">
          {t("users.suspend.approverWarning", "This is one of the few people here who can approve a password reset. Without them, nobody may be able to.")}
        </p>
      )}
    </ConfirmAction>
  );
}
