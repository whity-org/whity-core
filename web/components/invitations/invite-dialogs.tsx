"use client";

/**
 * Inviting somebody by email, on Users › Invitations and on My workspaces
 * (WHIT-1365): the form, what became of the email, and the link to pass on when
 * this server sends none.
 */

import { useEffect, useMemo, useState } from "react";
import type { components } from "@whity/api-client";
import { useToast } from "@/lib/toast-context";
import { Button } from "@whity/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { NAME_MAX_LENGTH } from "@/lib/my-name";
import {
  Form,
  FormControl,
  FormDescription,
  FormField,
  FormItem,
  FormLabel,
  FormMessage,
} from "@whity/ui/form";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@whity/ui/select";
import { useForm } from "react-hook-form";
import { z } from "zod";
import { zodResolver } from "@hookform/resolvers/zod";
import { useTranslation, type TranslateFn } from "@whity/features/i18n";

type SentInvitation = components["schemas"]["InvitationSentItem"];

/** What became of an invitation email, whichever screen sent it. */
export type InvitationDelivery = Pick<SentInvitation, "email" | "delivery" | "link">;

export interface RoleOption {
  value: string;
  label: string;
}

const buildInviteSchema = (t: TranslateFn) =>
  z.object({
    email: z
      .string()
      .email(t("invitations.invite.validation.email", "Invalid email address")),
    name: z.string(),
    role: z
      .string()
      .min(1, t("invitations.invite.validation.role", "Role is required")),
  });

type InviteFormData = z.infer<ReturnType<typeof buildInviteSchema>>;

/** Say what became of the email, never more than the server knows. */
export function useReportDelivery(
  handOver: (sent: InvitationDelivery) => void,
): (sent: InvitationDelivery, success: string) => void {
  const { addToast } = useToast();
  const t = useTranslation("admin");
  return (sent, success) => {
    if (sent.delivery === "off") {
      handOver(sent);
    } else if (sent.delivery === "failed") {
      addToast(
        t(
          "invitations.delivery.failed",
          "The invitation for {email} is saved, but the email could not be sent. Check the email settings, then choose Resend.",
          { email: sent.email },
        ),
        "error",
      );
    } else {
      addToast(success, "success");
    }
  };
}

/**
 * Email is off on this server, so nothing was sent. The server gives the link
 * only in this case: while email works, the link is the proof that somebody
 * controls the mailbox, and nobody else should hold it.
 */
export function InviteLinkDialog({
  invitation,
  onClose,
}: {
  invitation: InvitationDelivery | null;
  onClose: () => void;
}) {
  const { addToast } = useToast();
  const t = useTranslation("admin");
  const link = invitation?.link ?? "";
  const email = invitation?.email ?? "";

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(link);
      addToast(t("invitations.link.copied", "Link copied."), "success");
    } catch {
      addToast(
        t(
          "invitations.link.copyFailed",
          "Could not copy. Select the link and copy it yourself.",
        ),
        "error",
      );
    }
  };

  return (
    <Dialog
      open={invitation !== null}
      onOpenChange={(open) => {
        if (!open) onClose();
      }}
    >
      <DialogContent>
        <DialogHeader>
          <DialogTitle>
            {t("invitations.link.title", "No email was sent")}
          </DialogTitle>
          <DialogDescription>
            {link !== ""
              ? t(
                  "invitations.link.description",
                  "This server does not send invitation emails. Copy the link and send it to {email} yourself. Anyone who has it can join in their place, so send it to nobody else.",
                  { email },
                )
              : t(
                  "invitations.link.unavailable",
                  "This server does not send invitation emails. The invitation for {email} is saved; turn email on, then choose Resend.",
                  { email },
                )}
          </DialogDescription>
        </DialogHeader>
        {link !== "" && (
          <div className="space-y-2">
            <Input
              readOnly
              dir="ltr"
              value={link}
              aria-label={t("invitations.link.label", "Invitation link")}
              onFocus={(event) => event.currentTarget.select()}
            />
            <p className="text-sm text-muted-foreground">
              {t(
                "invitations.link.password",
                "They choose a password on the page it opens, then sign in with it; anyone who already has an account signs in as usual.",
              )}
            </p>
            <p className="text-sm text-muted-foreground">
              {t(
                "invitations.link.once",
                "It works once and is shown only now. Resend makes a new one and stops this one.",
              )}
            </p>
          </div>
        )}
        <DialogFooter>
          <Button type="button" variant="outline" onClick={onClose}>
            {t("invitations.link.close", "Close")}
          </Button>
          {link !== "" && (
            <Button type="button" onClick={() => void copy()}>
              {t("invitations.link.copy", "Copy link")}
            </Button>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

interface InviteModalProps {
  isOpen: boolean;
  onOpenChange: (open: boolean) => void;
  onSuccess: (sent: SentInvitation) => void;
  initialEmail?: string;
  /** The roles this person may give, `value` being the role's name. */
  roleOptions: RoleOption[];
  isLoadingRoles?: boolean;
  /** Sends the invitation: into the current workspace, or into a named one. */
  send: (body: { email: string; role: string; name?: string }) => Promise<{
    data?: { data: SentInvitation };
    error?: unknown;
    response: Response;
  }>;
  /** The workspace they are invited to, when it isn't the one on screen. */
  workspaceName?: string;
}

/**
 * Invite by email. No password field, deliberately — the point of the whole
 * flow is that nobody but the invitee ever chooses or handles their password.
 */
export function InviteModal({
  isOpen,
  onOpenChange,
  onSuccess,
  initialEmail,
  roleOptions,
  isLoadingRoles = false,
  send,
  workspaceName,
}: InviteModalProps) {
  const { addToast } = useToast();
  const t = useTranslation("admin");
  const [isSubmitting, setIsSubmitting] = useState(false);

  const schema = useMemo(() => buildInviteSchema(t), [t]);
  const form = useForm<InviteFormData>({
    resolver: zodResolver(schema),
    defaultValues: { email: "", name: "", role: "" },
  });

  // Filled in, never sent: the person still chooses a role and presses Invite.
  useEffect(() => {
    if (isOpen && initialEmail) form.setValue("email", initialEmail);
  }, [isOpen, initialEmail, form]);

  const onSubmit = async (values: InviteFormData) => {
    try {
      setIsSubmitting(true);
      const {
        data: body,
        error,
        response,
      } = await send({
        email: values.email,
        role: values.role,
        ...(values.name.trim() !== "" ? { name: values.name.trim() } : {}),
      });

      if (error !== undefined || body === undefined || !response.ok) {
        throw new Error(
          (error as { error?: string } | undefined)?.error ??
            t("invitations.invite.error", "Failed to send the invitation"),
        );
      }

      form.reset();
      onSuccess(body.data);
    } catch (err) {
      addToast(
        err instanceof Error
          ? err.message
          : t("invitations.invite.error", "Failed to send the invitation"),
        "error",
      );
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <Dialog open={isOpen} onOpenChange={onOpenChange}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>
            {workspaceName
              ? t("invitations.invite.titleTo", "Invite someone to {workspace}", {
                  workspace: workspaceName,
                })
              : t("invitations.invite.title", "Invite someone")}
          </DialogTitle>
          <DialogDescription>
            {t(
              "invitations.invite.description",
              "They receive a single-use link and choose their own password. If they already have an account, this workspace is added to it.",
            )}
          </DialogDescription>
        </DialogHeader>

        <Form {...form}>
          <form onSubmit={form.handleSubmit(onSubmit)} className="space-y-4">
            <FormField
              control={form.control}
              name="email"
              render={({ field }) => (
                <FormItem>
                  <FormLabel>
                    {t("invitations.invite.email.label", "Email")}
                  </FormLabel>
                  <FormControl>
                    <Input
                      type="email"
                      placeholder="sara@example.com"
                      {...field}
                    />
                  </FormControl>
                  <FormMessage />
                </FormItem>
              )}
            />

            <FormField
              control={form.control}
              name="name"
              render={({ field }) => (
                <FormItem>
                  <FormLabel>
                    {t("invitations.invite.name.label", "Name (optional)")}
                  </FormLabel>
                  <FormControl>
                    <Input
                      dir="auto"
                      autoComplete="off"
                      maxLength={NAME_MAX_LENGTH}
                      {...field}
                    />
                  </FormControl>
                  <FormDescription>
                    {t(
                      "invitations.invite.name.hint",
                      "They can change it when they accept, if they are new here.",
                    )}
                  </FormDescription>
                  <FormMessage />
                </FormItem>
              )}
            />

            <FormField
              control={form.control}
              name="role"
              render={({ field }) => (
                <FormItem>
                  <FormLabel>
                    {t("invitations.invite.role.label", "Role")}
                  </FormLabel>
                  <Select onValueChange={field.onChange} value={field.value}>
                    <FormControl>
                      <SelectTrigger>
                        <SelectValue
                          placeholder={
                            isLoadingRoles
                              ? t(
                                  "invitations.invite.role.loading",
                                  "Loading roles…",
                                )
                              : t(
                                  "invitations.invite.role.placeholder",
                                  "Select a role",
                                )
                          }
                        />
                      </SelectTrigger>
                    </FormControl>
                    <SelectContent>
                      {roleOptions.map((role) => (
                        <SelectItem key={role.value} value={role.value}>
                          {role.label}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                  <FormMessage />
                </FormItem>
              )}
            />

            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                onClick={() => onOpenChange(false)}
              >
                {t("invitations.invite.cancel", "Cancel")}
              </Button>
              <Button type="submit" disabled={isSubmitting}>
                {isSubmitting
                  ? t("invitations.invite.submit.pending", "Sending…")
                  : t("invitations.invite.submit", "Send invitation")}
              </Button>
            </DialogFooter>
          </form>
        </Form>
      </DialogContent>
    </Dialog>
  );
}
