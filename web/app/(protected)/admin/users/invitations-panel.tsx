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
import { useRoleOptions } from "./use-role-options";
import {
  InviteLinkDialog,
  InviteModal,
  useReportDelivery,
  type InvitationDelivery,
} from "@/components/invitations/invite-dialogs";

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
 *   invitations.status.superseded = Superseded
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
  superseded: { key: "invitations.status.superseded", english: "Superseded" },
  expired: { key: "invitations.status.expired", english: "Expired" },
  declined: { key: "invitations.status.declined", english: "Declined" },
};

/**
 * `inviteOpen` and `onInviteOpenChange` let the page header's Invite people
 * button open the dialog that lives here. Without them the panel keeps its own
 * state and its own button.
 */
export function InvitationsPanel({
  inviteOpen,
  onInviteOpenChange,
  inviteEmail,
}: {
  inviteOpen?: boolean;
  onInviteOpenChange?: (open: boolean) => void;
  /** Filled into the invite form when it opens (⌘K `/invite`, WHIT-1069). */
  inviteEmail?: string;
} = {}) {
  const { addToast } = useToast();
  const { hasPermission } = useCapabilities();
  const t = useTranslation("admin");
  const dates = useDateDisplay();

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

  const reportDelivery = useReportDelivery(setHandOver);
  const { roleOptions, isLoadingRoles } = useRoleOptions(isInviteOpen);

  const {
    data,
    loading: isLoading,
    refetch,
  } = useFetch(async () => {
    if (!canRead) {
      return [] as Invitation[];
    }
    const { data: body, error } = await api.GET("/api/v1/invitations");
    if (error !== undefined || body === undefined) {
      throw new Error(
        t("invitations.error.load", "Failed to load invitations"),
      );
    }
    return body.data;
  }, [canRead]);

  const invitations = data ?? [];

  const handleResend = async (invitation: Invitation) => {
    setBusyId(invitation.id);
    try {
      const {
        data: body,
        error,
        response,
      } = await api.POST("/api/v1/invitations/{id}/resend", {
        params: { path: { id: invitation.id } },
      });
      if (error !== undefined || body === undefined || !response.ok) {
        throw new Error(
          error?.error ??
            t("invitations.resend.error", "Failed to resend the invitation"),
        );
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
    } catch (err) {
      addToast(
        err instanceof Error
          ? err.message
          : t("invitations.resend.error", "Failed to resend the invitation"),
        "error",
      );
    } finally {
      setBusyId(null);
    }
  };

  const handleRevoke = async (invitation: Invitation) => {
    setBusyId(invitation.id);
    try {
      const { error, response } = await api.DELETE("/api/v1/invitations/{id}", {
        params: { path: { id: invitation.id } },
      });
      if (error !== undefined || !response.ok) {
        throw new Error(
          error?.error ??
            t("invitations.revoke.error", "Failed to revoke the invitation"),
        );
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
    } catch (err) {
      addToast(
        err instanceof Error
          ? err.message
          : t("invitations.revoke.error", "Failed to revoke the invitation"),
        "error",
      );
    } finally {
      setBusyId(null);
    }
  };

  const statusLabel = (status: Invitation["status"]): string =>
    t(STATUS_LABELS[status].key, STATUS_LABELS[status].english);

  const columns: DataTableColumn<Invitation>[] = [
    {
      accessorKey: "email",
      header: t("invitations.table.email", "Email"),
      enableSorting: true,
      enableColumnFilter: true,
    },
    {
      accessorKey: "role_name", phone: "second",
      header: t("invitations.table.role", "Role"),
      enableSorting: true,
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
        header: t("invitations.table.createdAt", "Sent"),
        value: (invitation) => invitation.created_at,
        enableSorting: true,
      },
    ]),
  ];

  const rowActions = (invitation: Invitation) => {
    // Only a live invitation can be resent or withdrawn; the closed states are
    // history, kept visible so "we did invite them" stays answerable.
    if (!canWrite || invitation.status !== "pending") return null;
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
          {/* The first owner's is sent from the server only (WHIT-2100). */}
          {invitation.makes_owner !== true && (
            <DropdownMenuItem onClick={() => void handleResend(invitation)}>
              {t("invitations.rowActions.resend", "Resend")}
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
    <Card>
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
      <CardContent>
        <DataTable
          ariaLabel={t("users.invitations.table.label", "Pending invitations")}
          columns={columns}
          data={invitations}
          getRowId={(invitation) => String(invitation.id)}
          rowActions={rowActions}
          isLoading={isLoading}
          pagination={{ pageSize: 10 }}
        />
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
        roleOptions={roleOptions}
        isLoadingRoles={isLoadingRoles}
        send={(body) => api.POST("/api/v1/invitations", { body })}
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

      <InviteLinkDialog
        invitation={handOver}
        onClose={() => setHandOver(null)}
      />
    </Card>
  );
}
