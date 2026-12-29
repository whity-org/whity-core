"use client";

/**
 * Inviting several people at once (WHIT-2019): paste a list, see a line for
 * each person before anything is sent, then what became of each. Every
 * invitation is its own request, so each address counts towards the limits
 * exactly as one invited alone.
 */

import { useRef, useState } from "react";
import type { components } from "@whity/api-client";
import { useTranslation } from "@whity/features/i18n";
import { Alert, AlertDescription } from "@whity/ui/alert";
import { Button } from "@whity/ui/button";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@whity/ui/select";
import { Textarea } from "@whity/ui/textarea";
import { DialogFooter } from "@/components/ui/dialog";
import { INVITE_LIST_MAX, parseInviteList } from "@/lib/invite-list";
import { isInviteNoteUsable } from "@/lib/invite-note";
import { InviteNote, useInviteNote } from "./invite-note";
import type { InviteSend, RoleOption } from "./invite-dialogs";
import { InviteRefused, MorePlaces, useInviteRefusal, type InviteRefusal } from "./invite-refusals";

type Checked = components["schemas"]["InvitationCheckResponse"]["data"];

/** Asks what is known in the workspace about each address. */
export type InviteCheck = (emails: string[]) => Promise<{ data?: { data: Checked }; error?: unknown; response: Response }>;

type State =
  | "ready" // will be sent
  | "invited" // waiting already: nothing is sent
  | "member" // here already: nothing is sent
  | "full" // the plan has no place left for them
  | "sending"
  | "sent"
  | "link" // no email here: a link to pass on
  | "mail" // saved, and the email failed
  | "refused"
  | "later"; // too many just now, or stopped before their turn

interface Line {
  email: string;
  name: string;
  state: State;
  link?: string;
  why?: string;
}

const TO_SEND: State[] = ["ready"];
const codeOf = (error: unknown): string | undefined => (error as { details?: { code?: string } } | undefined)?.details?.code;
const TO_TRY_AGAIN: State[] = ["refused", "later", "full"];

export function InviteList({
  initialText,
  roleOptions,
  isLoadingRoles,
  check,
  send,
  elsewhere,
  onSent,
  onClose,
  onBusy,
}: {
  initialText: string;
  roleOptions: RoleOption[];
  isLoadingRoles: boolean;
  check: InviteCheck;
  send: InviteSend;
  /** Another workspace than the one on screen, so its Billing isn't a press away. */
  elsewhere: boolean;
  /** Something was sent: the list behind the window is out of date. */
  onSent: () => void;
  onClose: () => void;
  onBusy: (busy: boolean) => void;
}) {
  const t = useTranslation("admin");
  const refusalOf = useInviteRefusal();
  const [text, setText] = useState(initialText);
  const [role, setRole] = useState("");
  const { note, write } = useInviteNote(roleOptions, role);
  const [lines, setLines] = useState<Line[] | null>(null);
  const [problem, setProblem] = useState<InviteRefusal | null>(null);
  const [busy, setBusy] = useState(false);
  const [finished, setFinished] = useState(false);
  const stop = useRef(false);
  const sending = useRef(false);

  const list = parseInviteList(text);
  const say = (words: string) => setProblem({ text: words, full: false });

  const look = async () => {
    setProblem(null);
    if (list.people.length === 0) {
      say(t("invitations.list.none", "There is no email address in the list."));
      return;
    }
    if (list.people.length > INVITE_LIST_MAX) {
      say(
        t("invitations.list.tooMany", "The list has {count} addresses. Invite at most {max} at once.", {
          count: list.people.length,
          max: INVITE_LIST_MAX,
        }),
      );
      return;
    }
    if (role === "") {
      say(t("invitations.invite.validation.role", "Role is required"));
      return;
    }
    if (!isInviteNoteUsable(note)) {
      setProblem(refusalOf({ details: { field: "note" } }));
      return;
    }
    setBusy(true);
    try {
      const { data, error, response } = await check(list.people.map((person) => person.email));
      if (error !== undefined || data === undefined) {
        const refusal = refusalOf(error, response);
        setProblem(response?.status === 422 || response?.status === 429 ? refusal : { text: t("invitations.list.checkFailed", "The list could not be checked. Try again."), full: false });
        return;
      }
      const known = new Map(data.data.people.map((person) => [person.email, person.state]));
      const places = data.data.places;
      let free = places?.blocks ? Math.max(0, places.limit - places.used) : Infinity;
      setLines(
        list.people.map((person) => {
          const state = known.get(person.email);
          if (state === "member" || state === "invited") return { ...person, state };
          free -= 1;
          return { ...person, state: free >= 0 ? "ready" : "full" };
        }),
      );
    } catch {
      say(t("invitations.list.checkFailed", "The list could not be checked. Try again."));
    } finally {
      setBusy(false);
    }
  };

  const sendAll = async (which: State[]) => {
    // Two presses before the button is drawn as busy are still one.
    if (sending.current) return;
    sending.current = true;
    const rows = [...(lines ?? [])];
    const put = (index: number, change: Partial<Line>) => {
      rows[index] = { ...rows[index], ...change };
      setLines([...rows]);
    };
    const queue = rows.map((_, index) => index).filter((index) => which.includes(rows[index].state));
    stop.current = false;
    setBusy(true);
    onBusy(true);
    let full = false;
    let sentAny = false;
    for (const index of queue) {
      if (stop.current || full) {
        put(index, stop.current ? { state: "later" } : { state: "full" });
        continue;
      }
      put(index, { state: "sending", why: undefined });
      try {
        const { email, name } = rows[index];
        const { data, error, response } = await send({ email, role, only_new: true, ...(name !== "" ? { name } : {}), ...(note.trim() !== "" ? { note: note.trim() } : {}) });
        if (error !== undefined || data === undefined) {
          const refusal = refusalOf(error, response);
          if (response?.status === 429) {
            stop.current = true;
            setProblem(refusal);
            put(index, { state: "later" });
          } else if (codeOf(error) === "already_invited" || codeOf(error) === "already_member") {
            // Somebody was quicker, or the answer to an earlier try was lost.
            put(index, { state: codeOf(error) === "already_invited" ? "invited" : "member" });
          } else if (refusal.full) {
            full = true;
            put(index, { state: "full" });
          } else {
            put(index, { state: "refused", why: refusal.text });
          }
          continue;
        }
        sentAny = true;
        const { delivery, link } = data.data;
        put(index, delivery === "sent" ? { state: "sent" } : delivery === "off" ? { state: "link", link } : { state: "mail" });
      } catch {
        put(index, { state: "refused", why: refusalOf(undefined).text });
      }
    }
    sending.current = false;
    setBusy(false);
    onBusy(false);
    setFinished(true);
    if (sentAny) onSent();
  };

  const words = (line: Line): string => {
    switch (line.state) {
      case "ready":
        return t("invitations.list.ready", "Ready");
      case "invited":
        return t("invitations.list.invited", "Invited already: nothing is sent");
      case "member":
        return t("invitations.list.member", "Here already: nothing is sent");
      case "full":
        return t("invitations.list.full", "No place left on the plan");
      case "sending":
        return t("invitations.invite.submit.pending", "Sending…");
      case "sent":
        return t("invitations.list.sent", "Sent");
      case "link":
        return t("invitations.list.link", "This server sends no email. Pass this link on yourself:");
      case "mail":
        return t("invitations.list.mail", "Saved, but the email could not be sent. Use Resend later.");
      case "later":
        return t("invitations.list.later", "Not sent yet");
      case "refused":
        return line.why ?? t("invitations.refused.other", "The invitation was not sent. Check your connection and try again.");
    }
  };

  // Once it is over, whoever still needs something comes first: a long list scrolls.
  const needs = (line: Line) => [...TO_TRY_AGAIN, "mail", "link"].includes(line.state);
  const shown = finished && !busy ? [...(lines ?? []).filter(needs), ...(lines ?? []).filter((line) => !needs(line))] : (lines ?? []);
  const count = (states: State[]) => (lines ?? []).filter((line) => states.includes(line.state)).length;
  const toSend = count(TO_SEND);
  const again = count(TO_TRY_AGAIN);

  return (
    <div className="space-y-4">
      {lines === null ? (
        <>
          <div className="space-y-2">
            <label className="text-sm font-medium" htmlFor="invite-list">{t("invitations.list.label", "Email addresses")}</label>
            <Textarea
              id="invite-list"
              dir="auto"
              rows={6}
              autoFocus
              value={text}
              onChange={(event) => setText(event.target.value)}
              aria-describedby="invite-list-hint"
            />
            <p id="invite-list-hint" className="text-sm text-muted-foreground">
              {t(
                "invitations.list.hint",
                "One on each line, or with commas between them. Names are fine: Sara <sara@example.com>. At most {max} at once.",
                { max: INVITE_LIST_MAX },
              )}
            </p>
          </div>
          <div className="space-y-2">
            <label className="text-sm font-medium" htmlFor="invite-list-role">{t("invitations.list.role", "Role for everyone in the list")}</label>
            <Select value={role} onValueChange={setRole}>
              <SelectTrigger id="invite-list-role">
                <SelectValue
                  placeholder={
                    isLoadingRoles
                      ? t("invitations.invite.role.loading", "Loading roles…")
                      : t("invitations.invite.role.placeholder", "Select a role")
                  }
                />
              </SelectTrigger>
              <SelectContent>
                {roleOptions.map((option) => (
                  <SelectItem key={option.value} value={option.value}>
                    {option.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <InviteNote everyone note={note} onChange={write} />
        </>
      ) : (
        <ul className="max-h-72 divide-y overflow-y-auto" aria-label={t("invitations.list.people", "People in the list")}>
          {shown.map((line) => (
            <li key={line.email} className="space-y-1 py-2 text-sm" data-state={line.state}>
              <div>
                <span className="block break-words font-medium">
                  {line.name !== "" && <bdi>{line.name} </bdi>}
                  <bdi dir="ltr" className={line.name !== "" ? "font-normal text-muted-foreground" : ""}>
                    {line.email}
                  </bdi>
                </span>
                <span className={["refused", "full", "mail"].includes(line.state) ? "text-destructive" : line.state === "sent" ? "font-medium" : "text-muted-foreground"}>
                  {words(line)}
                </span>
              </div>
              {line.link && (
                <bdi dir="ltr" className="block select-all break-all rounded border p-2 text-xs">
                  {line.link}
                </bdi>
              )}
            </li>
          ))}
        </ul>
      )}

      {!finished && list.notAddresses.length > 0 && (
        <Alert variant="warning">
          <AlertDescription>
            {t("invitations.list.notAddresses", "Not an email address, so left out: {words}", {
              words: list.notAddresses.join(" · "),
            })}
          </AlertDescription>
        </Alert>
      )}
      {!finished && list.repeated > 0 && (
        <p className="text-sm text-muted-foreground">
          {t("invitations.list.repeated", "An address that is there twice is invited once.")}
        </p>
      )}
      <InviteRefused refusal={problem} elsewhere={elsewhere} />
      {count(["full"]) > 0 && <MorePlaces elsewhere={elsewhere} />}
      <p role="status" className="sr-only">
        {finished && !busy ? t("invitations.list.finished", "{sent} sent, {left} not sent", { sent: count(["sent", "link", "mail"]), left: again }) : ""}
      </p>

      <DialogFooter>
        {busy && lines !== null ? (
          <Button type="button" variant="outline" onClick={() => { stop.current = true; }}>
            {t("invitations.list.stop", "Stop")}
          </Button>
        ) : (
          <>
            {lines !== null && !finished && (
              <Button type="button" variant="outline" onClick={() => setLines(null)}>
                {t("invitations.list.back", "Change the list")}
              </Button>
            )}
            <Button type="button" variant={finished && again === 0 ? "default" : "outline"} onClick={onClose}>
              {finished ? t("invitations.list.done", "Done") : t("invitations.invite.cancel", "Cancel")}
            </Button>
          </>
        )}
        {lines === null && (
          <Button type="button" disabled={busy} onClick={() => void look()}>
            {t("invitations.list.check", "Check the list")}
          </Button>
        )}
        {lines !== null && !finished && (
          <Button type="button" disabled={busy || toSend === 0} onClick={() => void sendAll(TO_SEND)}>
            {t("invitations.list.send", "Send the invitations ({count})", { count: toSend })}
          </Button>
        )}
        {finished && again > 0 && !busy && (
          <Button type="button" onClick={() => { setProblem(null); void sendAll(TO_TRY_AGAIN); }}>
            {t("invitations.list.again", "Try the rest again ({count})", { count: again })}
          </Button>
        )}
      </DialogFooter>
    </div>
  );
}
