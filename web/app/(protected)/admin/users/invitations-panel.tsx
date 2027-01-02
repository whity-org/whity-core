"use client";

import { useState } from "react";
import { api } from "@/lib/api/client";
import type { components } from "@whity/api-client";
import { useToast } from "@/lib/toast-context";
import { useFetch } from "@/hooks/useFetch";
import { useCapabilities } from "@/hooks/useCapabilities";
import { USERS_READ, USERS_WRITE } from "@/lib/capabilities";
import { DataTable, type DataTableColumn } from "@/components/ui/data-table";
import { Button } from "@whity/ui/button";
import { ConfirmAction } from "@whity/ui/confirm-action";
import { Badge } from "@whity/ui/badge";
import {
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
} from "@whity/ui/card";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@whity/ui/dropdown-menu";
import { IconMenu2, IconSend } from "@tabler/icons-react";
import { useTranslation } from "@whity/features/i18n";
import { useDateDisplay } from "@whity/features/datetime";
import { useRoleLabel } from "@whity/features/roles";
import { useRoleOptions } from "./use-role-options";
import {
  CorrectAddressDialog,
  InviteLinkDialog,
  InviteModal,
  useReportDelivery,
  type InvitationDelivery,
} from "@/components/invitations/invite-dialogs";
import {
  InviteRefused,
  useInviteRefusal,
  type InvitePlaces,
  type InviteRefusal,
} from "@/components/invitations/invite-refusals";

/**
 * Pending invitations, on the Users screen rather than a page of its own
 * (WHIT-417).
 *
 * Deliberately here: an invitation is a user who has not arrived yet, and an
 * administrator asking "is Sara in?" should not have to know whether she was
 * added or invited to find out. It also puts Invite next to Create User, which
 * is the actual choice being made — the same decision with and without an
 * administrator typing somebody's password.
 *
 * WHAT THIS SCREEN CANNOT SHOW, and why: nothing here says whether an invited
 * address already has an account elsewhere on the platform. The API does not
 * return it (see InvitationsApiHandler), because an administrator may type any
 * address into the invite form and an "already registered" badge would turn
 * this table into an account-enumeration tool.
 */

type Invitation = components["schemas"]["InvitationItem"];

/**
 * The status labels reach `t()` through this table rather than as literals at
 * the call site, which no static scanner can read — so they are declared here
 * and the extractor takes the catalogue from this block. The English stays on
 * the record as the runtime fallback.
 *
 * `expired` is not a stored status: the API derives it from `expires_at` so
 * every client says the same thing about the same row.
 *
 * @i18n-keys admin
 *   invitations.status.pending = Pending
 *   invitations.status.accepted = Accepted
 *   invitations.status.revoked = Revoked
 *   invitations.status.superseded = Replaced
 *   invitations.status.expired = Expired
 *   invitations.status.declined = Declined
 */
const STATUS_LABELS: Record<
  Invitation["status"],
  { key: string; english: string }
> = {
  pending: { key: "invitations.status.pending", english: "Pending" },
  accepted: { key: "invitations.status.accepted", english: "Accepted" },
  revoked: { key: "invitations.status.revoked", english: "Revoked" },
  superseded: { key: "invitations.status.superseded", english: "Replaced" },
  expired: { key: "invitations.status.expired", english: "Expired" },
  declined: { key: "invitations.status.declined", english: "Declined" },
};

/** Still to be answered, or run out before it was: the ones somebody can do something about. */
const isOpenOne = (invitation: Invitation): boolean =>
  invitation.status === "pending" || invitation.status === "expired";

/**
 * `inviteOpen` and `onInviteOpenChange` let the page header's Invite people
 * button open the dialog that lives here. Without them the panel keeps its own
 * state and its own button.
 */
export function InvitationsPanel({
  inviteOpen,
  onInviteOpenChange,
  inviteEmail,
  leftOut,
}: {
  inviteOpen?: boolean;
  onInviteOpenChange?: (open: boolean) => void;
  /** Filled into the invite form when it opens (⌘K `/invite`, WHIT-1069). */
  inviteEmail?: string;
  /** What the quick command held besides addresses. */
  leftOut?: string[];
} = {}) {
  const { addToast } = useToast();
  const { hasPermission } = useCapabilities();
  const t = useTranslation("admin");
  const dates = useDateDisplay();
  const roleLabel = useRoleLabel();

  const canRead = hasPermission(USERS_READ);
  const canWrite = hasPermission(USERS_WRITE);

  const [ownInviteOpen, setOwnInviteOpen] = useState(false);
  const controlled = onInviteOpenChange !== undefined;
  const isInviteOpen = controlled ? (inviteOpen ?? false) : ownInviteOpen;
  const setIsInviteOpen = controlled ? onInviteOpenChange : setOwnInviteOpen;
  const [busyId, setBusyId] = useState<number | null>(null);
  // Revoking can't be taken back: it asks first and names the consequence (tier 2).
  const [revoking, setRevoking] = useState<Invitation | null>(null);
  // Email is off on this server: the link to pass on by hand, shown once.
  const [handOver, setHandOver] = useState<InvitationDelivery | null>(null);

  const [correcting, setCorrecting] = useState<Invitation | null>(null);
  const [refusal, setRefusal] = useState<InviteRefusal | null>(null);
  const [showClosed, setShowClosed] = useState(false);

  const refusalOf = useInviteRefusal();
  const reportDelivery = useReportDelivery(setHandOver);
  const { roleOptions, isLoadingRoles } = useRoleOptions(isInviteOpen);

  const {
    data,
    loading: isLoading,
    refetch,
  } = useFetch(async () => {
    if (!canRead) {
      return { invitations: [] as Invitation[], places: null as InvitePlaces };
    }
    const { data: body, error } = await api.GET("/api/v1/invitations");
    if (error !== undefined || body === undefined) {
      throw new Error(
        t("invitations.error.load", "Failed to load invitations"),
      );
    }
    return { invitations: body.data, places: body.places as InvitePlaces };
  }, [canRead]);

  const all = data?.invitations ?? [];
  const closed = all.filter((invitation) => !isOpenOne(invitation));
  // What needs somebody comes first; each group keeps the server's order, newest first.
  const invitations = [
    ...all.filter((invitation) => invitation.status === "pending"),
    ...all.filter((invitation) => invitation.status === "expired"),
    ...(showClosed ? closed : []),
  ];

  const handleResend = async (invitation: Invitation) => {
    setBusyId(invitation.id);
    setRefusal(null);
    try {
      const {
        data: body,
        error,
        response,
      } = await api.POST("/api/v1/invitations/{id}/resend", {
        params: { path: { id: invitation.id } },
      });
      if (error !== undefined || body === undefined || !response.ok) {
        setRefusal(refusalOf(error, response));
        // Somebody else was quicker: the list shows what became of it.
        if (response.status === 404) refetch();
        return;
      }
      reportDelivery(
        body.data,
        t(
          "invitations.resend.success",
          "A new invitation link was sent to {email}.",
          {
            email: invitation.email,
          },
        ),
      );
      refetch();
    } catch {
      setRefusal(refusalOf(undefined));
    } finally {
      setBusyId(null);
    }
  };

  const handleRevoke = async (invitation: Invitation) => {
    setBusyId(invitation.id);
    setRefusal(null);
    try {
      const { error, response } = await api.DELETE("/api/v1/invitations/{id}", {
        params: { path: { id: invitation.id } },
      });
      if (response.status === 404) {
        setRefusal(refusalOf(error, response));
        refetch();
        return;
      }
      if (error !== undefined || !response.ok) {
        throw new Error();
      }
      addToast(
        t(
          "invitations.revoke.success",
          "The invitation for {email} was revoked.",
          {
            email: invitation.email,
          },
        ),
        "success",
      );
      refetch();
    } catch {
      addToast(t("invitations.revoke.error", "Failed to revoke the invitation"), "error");
    } finally {
      setBusyId(null);
    }
  };

  const statusLabel = (status: Invitation["status"]): string =>
    t(STATUS_LABELS[status].key, STATUS_LABELS[status].english);

  // Only what the server knows (WHIT-2025): the mail service took the email, and
  // the link was opened. Not that it arrived, nor who opened it, and never that
  // it was not opened: an opening can be missed.
  const emailLine = (invitation: Invitation): string | null => {
    if (invitation.status !== "pending") return null;
    if (invitation.email_result === "failed") {
      return t("invitations.email.failed", "The mail service refused the email. Choose Resend, or tell them another way.");
    }
    if (invitation.email_result !== "sent") return null;
    if (invitation.opened_at) {
      const date = dates.dateTime(invitation.opened_at);
      return date === null
        ? t("invitations.email.opened", "The link was opened.")
        : t("invitations.email.openedOn", "The link was opened on {date}.", { date });
    }
    const date = dates.date(invitation.emailed_at);
    return date === null
      ? t("invitations.email.sent", "Email sent.")
      : t("invitations.email.sentOn", "Email sent on {date}.", { date });
  };

  const columns: DataTableColumn<Invitation>[] = [
    {
      accessorKey: "email",
      header: t("invitations.table.email", "Email"),
      enableSorting: true,
      enableColumnFilter: true,
      cell: (invitation) => {
        const line = emailLine(invitation);
        return (
          <>
            <bdi dir="ltr">{invitation.email}</bdi>
            {line !== null && <span className="block whitespace-normal text-sm font-normal text-muted-foreground">{line}</span>}
          </>
        );
      },
    },
    {
      accessorKey: "role_name", phone: "second",
      header: t("invitations.table.role", "Role"),
      enableSorting: true,
      cell: (invitation) => roleLabel(invitation.role_name),
    },
    {
      accessorKey: "status", phone: "second-end",
      header: t("invitations.table.status", "Status"),
      enableSorting: true,
      cell: (invitation) => (
        <Badge
          variant={invitation.status === "pending" ? "outline" : "secondary"}
        >
          {statusLabel(invitation.status)}
        </Badge>
      ),
    },
    // #1068: both go together, and both were rendering the raw wire string
    // before it — `accessorKey` with no `cell` is `String(value)`. The STATUS
    // column above still says whether an invitation is live, which is the
    // question this panel exists to answer; the resend and withdraw actions
    // are gated on that status and not on a date.
    ...dates.dateColumns<Invitation>([
      {
        id: "expires_at",
        header: t("invitations.table.expiresAt", "Expires"),
        value: (invitation) => invitation.expires_at,
        enableSorting: true,
      },
      {
        id: "created_at",
        header: t("invitations.table.createdAt", "Invited"),
        value: (invitation) => invitation.created_at,
        enableSorting: true,
      },
    ]),
  ];

  const rowActions = (invitation: Invitation) => {
    // One that ran out is sent again like a waiting one; the closed states are
    // history, kept so "we did invite them" stays answerable.
    if (!canWrite || !isOpenOne(invitation)) return null;
    return (
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <Button
            variant="ghost"
            size="icon-sm"
            disabled={busyId === invitation.id}
            aria-label={t("invitations.rowActions.label", "Invitation actions")}
          >
            <IconMenu2 />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          <DropdownMenuItem onClick={() => void handleResend(invitation)}>
            {t("invitations.rowActions.resend", "Resend")}
          </DropdownMenuItem>
          {invitation.kind !== "customer" && (
            <DropdownMenuItem onClick={() => setCorrecting(invitation)}>
              {t("invitations.rowActions.correct", "Wrong address?")}
            </DropdownMenuItem>
          )}
          <DropdownMenuItem
            variant="destructive"
            onClick={() => setRevoking(invitation)}
          >
            {t("invitations.rowActions.revoke", "Revoke")}
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    );
  };

  if (!canRead) {
    return null;
  }

  return (
    <Card className="in-data-[slot=tabs-card]:rounded-none in-data-[slot=tabs-card]:border-0 in-data-[slot=tabs-card]:pb-0">
      <CardHeader className="flex flex-row items-start justify-between gap-4">
        <div className="space-y-1.5">
          <CardTitle>{t("invitations.title", "Invitations")}</CardTitle>
          <CardDescription>
            {t(
              "invitations.description",
              "People who have been invited but have not accepted yet. An invitation link is single-use and expires.",
            )}
          </CardDescription>
        </div>
        {canWrite && !controlled && (
          <Button
            className="gap-2 shrink-0"
            onClick={() => setIsInviteOpen(true)}
          >
            <IconSend />
            {t("invitations.invite", "Invite")}
          </Button>
        )}
      </CardHeader>
      <CardContent className="space-y-3 in-data-[slot=tabs-card]:px-0">
        <InviteRefused refusal={refusal} />
        <DataTable
          ariaLabel={t("users.invitations.table.label", "Pending invitations")}
          columns={columns}
          data={invitations}
          getRowId={(invitation) => String(invitation.id)}
          rowActions={rowActions}
          isLoading={isLoading}
          pagination={{ pageSize: 10 }}
          // The page's own button hides on a phone: there the list's bottom bar holds it, as on People.
          phone={{
            mainAction:
              canWrite && controlled
                ? {
                    label: t("users.invitePeople", "Invite people"),
                    short: t("users.invite", "Invite"),
                    onClick: () => setIsInviteOpen(true),
                  }
                : undefined,
          }}
        />
        {closed.length > 0 && (
          <Button variant="ghost" size="sm" aria-expanded={showClosed} onClick={() => setShowClosed(!showClosed)}>
            {showClosed
              ? t("invitations.closed.hide", "Hide the closed ones")
              : t("invitations.closed.show", "Show the closed ones ({count})", { count: closed.length })}
          </Button>
        )}
      </CardContent>

      <ConfirmAction
        open={revoking !== null}
        onOpenChange={(open) => {
          if (!open) setRevoking(null);
        }}
        title={t(
          "invitations.revoke.title",
          "Revoke the invitation for {email}?",
          {
            email: revoking?.email ?? "",
          },
        )}
        description={t(
          "invitations.revoke.description",
          "The link in the email stops working. You can invite them again later.",
        )}
        confirmLabel={t("invitations.revoke.confirm", "Revoke invitation")}
        cancelLabel={t("invitations.revoke.cancel", "Cancel")}
        onConfirm={async () => {
          if (revoking !== null) await handleRevoke(revoking);
        }}
      />

      <InviteModal
        isOpen={isInviteOpen}
        onOpenChange={setIsInviteOpen}
        initialEmail={inviteEmail}
        places={data?.places}
        roleOptions={roleOptions}
        isLoadingRoles={isLoadingRoles}
        send={(body) => api.POST("/api/v1/invitations", { body })}
        check={(emails) => api.POST("/api/v1/invitations/check", { body: { emails } })}
        onListSent={refetch}
        onMadeStaff={refetch}
        leftOut={leftOut}
        onSuccess={(sent) => {
          setIsInviteOpen(false);
          reportDelivery(
            sent,
            t(
              "invitations.invite.success",
              "An invitation was sent to {email}.",
              {
                email: sent.email,
              },
            ),
          );
          refetch();
        }}
      />

      <CorrectAddressDialog
        invitation={correcting}
        role={correcting === null ? "" : roleLabel(correcting.role_name)}
        onClose={() => setCorrecting(null)}
        onSent={(sent) => {
          setCorrecting(null);
          reportDelivery(sent, t("invitations.invite.success", "An invitation was sent to {email}.", { email: sent.email }));
          refetch();
        }}
      />

      <InviteLinkDialog
        invitation={handOver}
        onClose={() => setHandOver(null)}
      />
    </Card>
  );
}
