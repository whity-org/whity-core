"use client";

/**
 * Who is being removed may have invited people, or their own second address.
 * The window that removes them lists what is still open, ticked to be revoked
 * with them (WHIT-2025).
 */

import { useCallback, useEffect, useRef, useState } from "react";
import { Checkbox } from "@whity/ui/checkbox";
import { useTranslation } from "@whity/features/i18n";
import { useCapabilities } from "@/hooks/useCapabilities";
import { api } from "@/lib/api/client";
import { USERS_READ, USERS_WRITE } from "@/lib/capabilities";

interface Sent {
  id: number;
  email: string;
}

/** The open invitations this person sent; throws when they can't be read. */
async function loadSent(profileId: number): Promise<Sent[]> {
  const { data, error } = await api.GET("/api/v1/invitations");
  if (error !== undefined || data === undefined) throw new Error();
  return data.data.filter((i) => i.invited_by === profileId && i.status === "pending").map(({ id, email }) => ({ id, email }));
}

/** `list` goes into the window; call `revokeTicked` once the person is removed. */
export function useInvitationsSent(profileId: number, open: boolean) {
  const t = useTranslation("admin");
  const { hasPermission } = useCapabilities();
  const allowed = hasPermission(USERS_READ) && hasPermission(USERS_WRITE);
  const [sent, setSent] = useState<Sent[] | "failed" | null>(null);
  const [kept, setKept] = useState<ReadonlySet<number>>(new Set());
  const loading = useRef<Promise<Sent[]> | null>(null);

  useEffect(() => {
    if (!open || !allowed) return;
    let current = true;
    const load = loadSent(profileId);
    loading.current = load;
    load.then(
      (found) => {
        if (current) {
          setKept(new Set());
          setSent(found);
        }
      },
      () => {
        if (current) setSent("failed");
      },
    );
    return () => {
      current = false;
    };
  }, [open, allowed, profileId]);

  /** False when one of them could not be revoked, or nobody knows. */
  const revokeTicked = useCallback(async (): Promise<boolean> => {
    if (!allowed || loading.current === null) return true;
    try {
      const wanted = (await loading.current).filter((i) => !kept.has(i.id));
      const done = await Promise.all(
        wanted.map(async ({ id }) => {
          const { response } = await api.DELETE("/api/v1/invitations/{id}", { params: { path: { id } } });
          // 404: answered or revoked in the meantime.
          return response.ok || response.status === 404;
        }),
      );
      return done.every(Boolean);
    } catch {
      return false;
    }
  }, [allowed, kept]);

  const notRevoked = t("invitations.sent.notRevoked", "The person was removed, but not every invitation they sent was revoked. Open Users › Invitations and check.");

  const list =
    sent === "failed" ? (
      <p role="alert" className="text-sm text-muted-foreground">
        {t("invitations.sent.unknown", "We couldn’t check whether this person has open invitations. Look under Users › Invitations afterwards.")}
      </p>
    ) : sent === null || sent.length === 0 ? null : (
      <fieldset className="space-y-2" data-testid="invitations-sent">
        <legend className="mb-1 text-sm font-medium">
          {sent.length === 1
            ? t("invitations.sent.one", "This person sent an invitation that is still open. Ticked, it is revoked too.")
            : t("invitations.sent.many", "This person sent {count} invitations that are still open. The ticked ones are revoked too.", { count: sent.length })}
        </legend>
        <div className="max-h-48 space-y-1 overflow-y-auto">
          {sent.map(({ id, email }) => (
            <label key={id} className="flex min-h-10 items-center gap-2 text-sm">
              <Checkbox
                checked={!kept.has(id)}
                onCheckedChange={(on) =>
                  setKept((before) => {
                    const next = new Set(before);
                    if (on === true) next.delete(id);
                    else next.add(id);
                    return next;
                  })
                }
              />
              <bdi dir="ltr" className="min-w-0 break-words">{email}</bdi>
            </label>
          ))}
        </div>
      </fieldset>
    );

  return { list, revokeTicked, notRevoked };
}
