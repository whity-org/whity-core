"use client"

import { useCallback, useEffect, useMemo, useRef, useState } from "react"
import { Badge } from "@whity/ui/badge"
import { Button } from "@whity/ui/button"
import { DataTable } from "@whity/ui/data-table"
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@whity/ui/dialog"
import { OrderMenu } from "@whity/ui/order-menu"
import { AccessDeniedPanel, AreaError, EmptyFirstTime, LoadingRows } from "@whity/ui/page-states"

import { useDateDisplay } from "../datetime"
import { useTranslation } from "../i18n"
import { useCurrentLanguage } from "./language"
import { createFormsApi } from "./api"
import { GuidedTestResultsCard } from "./guided-test-results"
import { MoveRouteDialog } from "./move-route-dialog"
import { ResponsesSummaryCards } from "./responses-summary"
import { UnfinishedCard } from "./unfinished-forms"
import { useUsualAnswer } from "./usual-answer"
import type { FieldDraft, FormsScreenEnv, ResponsesOrder, ResponsesSummary, SubmissionDetail, SubmissionFile, SubmissionProgress, SubmissionRow } from "./types"
import { contentLanguage, localizedText } from "@whity/ui/localized-text"
import { ContentDirection } from "@whity/ui/content-direction"

/** Where a response is in its routing, in plain words. */
export function useRoutingLabel() {
  const t = useTranslation("forms")
  return (row: Pick<SubmissionRow, "state" | "current_step">): string => {
    if (row.state === "completed") return t("responses.routing.done", "Finished")
    if (row.state === "withdrawn") return t("responses.routing.withdrawn", "Withdrawn")
    // WHIT-920: waiting for the sender's changes, or ended on a rejection.
    if (row.state === "sent back") return t("responses.routing.sentBack", "Sent back for changes")
    if (row.state === "not approved") return t("responses.routing.notApproved", "Not approved")
    // WHIT-1373: nobody could do the first step when it was sent.
    if (row.state === "waiting to start") return t("responses.routing.waitingToStart", "Waiting for a reviewer")
    if (row.state === "in progress") {
      return row.current_step ? t("responses.routing.with", "With {step}", { step: row.current_step }) : t("responses.routing.inProgress", "In progress")
    }
    return t("responses.routing.none", "Not sent anywhere")
  }
}

/** The badge for where a response is: withdrawn reads as over, not as waiting. */
export function routingVariant(state: string | undefined): "success" | "secondary" | "outline" {
  if (state === "completed") return "success"
  return state === "withdrawn" || state === "not approved" ? "secondary" : "outline"
}

/** An answer as one line of words. */
export function answerText(field: Pick<FieldDraft, "field_type" | "options" | "validation">, value: unknown, language: string | null, yes: string, no: string, date: (value: string) => string): string {
  if (value === null || value === undefined || value === "") return ""
  if (typeof value === "boolean") return value ? yes : no
  if (field.field_type === "date" && typeof value === "string") return date(value)
  const optionLabel = (raw: unknown): string => {
    const match = field.options.find((o) => o.value === String(raw))
    return match ? localizedText(match.label, language) || String(raw) : String(raw)
  }
  if (Array.isArray(value)) {
    return value
      .map((item) => {
        if (typeof item === "object" && item !== null) {
          const named = (item as { name?: unknown; original_name?: unknown; filename?: unknown }).name ?? (item as { original_name?: unknown }).original_name ?? (item as { filename?: unknown }).filename
          if (typeof named === "string") return named
          return Object.values(item as Record<string, unknown>)
            .filter((v) => typeof v === "string" || typeof v === "number")
            .join(", ")
        }
        return optionLabel(item)
      })
      .join("; ")
  }
  if (typeof value === "object") {
    const named = (value as { name?: unknown; original_name?: unknown }).name ?? (value as { original_name?: unknown }).original_name
    return typeof named === "string" ? named : ""
  }
  return optionLabel(value)
}

/** The Responses tab: every response to this form, and each one's answers. */
export function ResponsesTab({ env, formId, canManage = false }: { env: FormsScreenEnv; formId: number; canManage?: boolean }) {
  const t = useTranslation("forms")
  const { currentLanguage } = useCurrentLanguage()
  const { dateTime } = useDateDisplay()
  const routingLabel = useRoutingLabel()
  const api = useMemo(() => createFormsApi(env.transport), [env.transport])
  const [rows, setRows] = useState<SubmissionRow[] | null>(null)
  const [late, setLate] = useState<SubmissionRow[]>([])
  const [onlyLate, setOnlyLate] = useState(false)
  const [failure, setFailure] = useState<{ denied: boolean; message: string } | null>(null)
  const [openId, setOpenId] = useState<number | null>(null)
  const [moving, setMoving] = useState(false)
  const [summary, setSummary] = useState<ResponsesSummary | null>(null)
  const [order, setOrder] = useState<ResponsesOrder>("newest")
  // What was picked here; until then the server knows what this person starts with.
  const picked = useRef<ResponsesOrder | null>(null)

  const load = useCallback(async () => {
    setFailure(null)
    // The summary is a bonus: a server without it leaves the table as it was.
    void api.getSummary(formId, "").then((result) => setSummary(result.ok ? result.data : null))
    // The late ones are the oldest, so the newest 200 may not have them.
    void api.listLateSubmissions(formId, picked.current, "").then((result) => {
      const found = result.ok ? result.data : []
      setLate(found)
      if (found.length === 0) setOnlyLate(false)
    })
    const asked = picked.current
    const result = await api.listResponses(formId, asked, t("responses.error", "The responses could not be loaded."))
    // Another order was picked while this one was read.
    if (asked !== picked.current) return
    if (result.ok) {
      setRows(result.data.rows)
      setOrder(result.data.order)
    } else setFailure({ denied: result.status === 403, message: result.message })
  }, [api, formId, t])

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- the fetch on mount is the effect
    void load()
  }, [load])

  const reorder = async (next: ResponsesOrder) => {
    picked.current = next
    setOrder(next)
    void load()
    const kept = await api.rememberResponsesOrder(next, t("responses.order.failed", "The order could not be saved for next time."))
    if (!kept.ok) env.notify(kept.message, "error")
  }
  const orders = [
    { value: "newest", label: t("responses.order.newest", "Newest first") },
    { value: "oldest", label: t("responses.order.oldest", "Oldest first") },
  ] as const

  const headers = [t("responses.col.reference", "Reference"), t("responses.col.submitted", "Submitted"), t("responses.col.routing", "Where it is")]

  if (failure?.denied) {
    return (
      <AccessDeniedPanel
        title={t("responses.denied.title", "You can't read the responses")}
        description={t("responses.denied.body", "Ask an administrator to let you read responses to this form.")}
      />
    )
  }
  if (failure !== null) return <AreaError message={failure.message} retryLabel={t("builder.retry", "Try again")} onRetry={() => void load()} />
  if (rows === null) return <LoadingRows headers={headers} label={t("responses.loading", "Loading responses")} />
  if (rows.length === 0) {
    return (
      <div className="space-y-6">
        <UnfinishedCard env={env} formId={formId} />
        <GuidedTestResultsCard env={env} formId={formId} />
        <EmptyFirstTime
          title={t("responses.empty.title", "No responses yet")}
          description={t("responses.empty.body", "Responses appear here as soon as somebody sends the form.")}
        />
      </div>
    )
  }

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap justify-end gap-2">
        {canManage && rows.some((row) => row.state === "in progress" || row.state === "sent back" || row.state === "waiting to start") && (
          <Button variant="outline" onClick={() => setMoving(true)}>
            {t("moveRoute.title", "Move to another route")}
          </Button>
        )}
        <Button asChild variant="outline">
          <a href={`/api/v1/forms/${formId}/responses/export?language=${currentLanguage === "ar" ? "ar" : "en"}`} download>
            {t("responses.export", "Export responses")}
          </a>
        </Button>
      </div>
      {late.length > 0 && (
        <div className="flex flex-wrap items-center justify-between gap-2 rounded-control border border-border bg-card px-3 py-2 text-sm">
          <p>{t("responses.late", "Taking longer than usual: {count}", { count: late.length })}</p>
          <Button variant="outline" size="sm" onClick={() => setOnlyLate(!onlyLate)}>
            {onlyLate ? t("responses.late.all", "Show all responses") : t("responses.late.only", "Show only these")}
          </Button>
        </div>
      )}
      {/* With only the late ones asked for, the list comes right under the button. */}
      {!onlyLate && (
        <>
          <UnfinishedCard env={env} formId={formId} />
          <GuidedTestResultsCard env={env} formId={formId} />
          {summary !== null && summary.total > 0 && <ResponsesSummaryCards summary={summary} />}
        </>
      )}
      <div className="space-y-2">
      {rows.length > 1 && (
        <div className="flex justify-end">
          <OrderMenu
            value={order}
            options={orders}
            label={t("responses.order.label", "Order: {name}", { name: order === "oldest" ? orders[1].label : orders[0].label })}
            onChange={(next) => void reorder(next)}
          />
        </div>
      )}
      <DataTable<SubmissionRow>
        aria-label={t("responses.title", "Responses")}
        data={onlyLate ? late : rows}
        getRowId={(row) => String(row.id)}
        onRowClick={(row) => setOpenId(row.id)}
        columns={[
          { id: "person", header: t("responses.col.person", "From"), cell: (row) => row.submitted_by_name ?? t("responses.visitor", "A visitor") },
          { id: "reference", phone: "second", header: headers[0], cell: (row) => <span className="font-mono">{row.reference ?? `#${row.id}`}</span> },
          { id: "submitted", phone: "second-end", header: headers[1], cell: (row) => dateTime(row.submitted_at) ?? "" },
          { id: "routing", phone: "top-end", header: headers[2], cell: (row) => (
              <span className="flex flex-wrap gap-1">
                <Badge variant={routingVariant(row.state)}>{routingLabel(row)}</Badge>
                {row.late === true && <Badge variant="warning">{t("responses.late.one", "Longer than usual")}</Badge>}
              </span>
            ) },
        ]}
      />
      </div>
      {moving && (
        <MoveRouteDialog
          env={env}
          formId={formId}
          onClose={() => setMoving(false)}
          onMoved={() => {
            setMoving(false)
            void load()
          }}
        />
      )}
      {openId !== null && <ResponseDialog env={env} submissionId={openId} onClose={() => setOpenId(null)} />}
    </div>
  )
}

/** One response as a record: the questions, and what was answered. */
export function ResponseDialog({ env, submissionId, mine = false, onClose }: { env: FormsScreenEnv; submissionId: number; mine?: boolean; onClose: () => void }) {
  const t = useTranslation("forms")
  const { currentLanguage } = useCurrentLanguage()
  const { date, dateTime } = useDateDisplay()
  const routingLabel = useRoutingLabel()
  const api = useMemo(() => createFormsApi(env.transport), [env.transport])
  const [detail, setDetail] = useState<SubmissionDetail | null>(null)
  const [error, setError] = useState<string | null>(null)

  const load = useCallback(async () => {
    setError(null)
    const failed = t("responses.error.one", "This response could not be loaded.")
    // Somebody reading their own holds no `forms:read`, so it has its own address.
    const result = mine ? await api.getMySubmission(submissionId, failed) : await api.getSubmission(submissionId, failed)
    if (result.ok) setDetail(result.data)
    else setError(result.message)
  }, [api, mine, submissionId, t])

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- the fetch on mount is the effect
    void load()
  }, [load])

  const answers = detail === null || Array.isArray(detail.data) ? {} : detail.data
  const filesBase = `/api/v1${mine ? "/me" : ""}/form-submissions/${submissionId}/files`
  // A question with a rule and no answer wasn't asked: the server keeps no answer to a
  // hidden question, so "No answer" would blame the person for something they never saw.
  const asked = (detail?.fields ?? []).filter((field) => field.visible_when === null || field.visible_when === undefined || !isBlank(answers[field.field_key]))

  // It waits for its sender: what is asked now comes first, not under every answer of a long form.
  const toChange = mine && detail?.progress?.can_resubmit === true ? (detail.progress.notes.findLast((note) => note.kind === "sent_back") ?? null) : undefined

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-h-[85vh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>{detail?.reference ?? t("responses.one.title", "Response")}</DialogTitle>
          <DialogDescription>
            {detail !== null && (
              <>
                <bdi>{detail.submitted_by_name ?? t("responses.visitor", "A visitor")}</bdi> · <bdi>{dateTime(detail.submitted_at) ?? ""}</bdi> ·{" "}
                <bdi>{routingLabel(detail)}</bdi>
              </>
            )}
          </DialogDescription>
        </DialogHeader>
        {/* Before the answers: it is what they came back to see, and a long form hides it below. */}
        {toChange !== undefined && (
          <section className="space-y-3 border-b border-border pb-4 text-sm">
            <h3 className="font-semibold">{t("mine.change", "What to change")}</h3>
            {toChange !== null && <p dir="auto" className="break-words whitespace-pre-line">{toChange.note}</p>}
            <Button onClick={() => detail !== null && env.navigate(`/forms/${detail.form_id}?edit=${detail.id}`)}>{t("mine.edit", "Edit and send again")}</Button>
          </section>
        )}
        {mine && detail?.progress && (
          <SubmissionProgressView progress={{ ...detail.progress, notes: detail.progress.notes.filter((note) => note !== toChange).reverse() }} submissionId={submissionId} askedAgain={toChange !== undefined && toChange !== null} />
        )}
        {error !== null ? (
          <AreaError message={error} retryLabel={t("builder.retry", "Try again")} onRetry={() => void load()} />
        ) : detail === null ? (
          <p className="text-sm text-muted-foreground">{t("responses.loading", "Loading responses")}</p>
        ) : (
          // WHIT-1379: the answers read in the form's language and direction, not the interface's.
          <ContentDirection content={contentLanguage(asked.map((field) => field.label), currentLanguage)}>
            <dl className="space-y-4">
              {asked.map((field) => (
                <div key={field.field_key} className="space-y-0.5">
                  <dt className="text-sm font-medium">{localizedText(field.label, currentLanguage) || field.field_key}</dt>
                  <dd data-private="" className="text-sm text-muted-foreground">
                    {field.field_type === "file" && answers[field.field_key] ? (
                      <AttachedFiles base={filesBase} files={(detail.files ?? []).filter((file) => file.field_key === field.field_key)} />
                    ) : (
                      answerText(field, answers[field.field_key], currentLanguage, t("responses.yes", "Yes"), t("responses.no", "No"), (value) => date(value) ?? "—") ||
                      t("responses.noAnswer", "No answer")
                    )}
                  </dd>
                </div>
              ))}
            </dl>
          </ContentDirection>
        )}
        <div className="flex flex-wrap justify-end gap-2">
          <Button variant="outline" onClick={onClose}>
            {t("builder.close", "Close")}
          </Button>
          {mine && detail?.state === "not approved" && (
            <Button variant="outline" onClick={() => env.navigate(`/forms/${detail.form_id}?from=${detail.id}`)}>
              {t("mine.startAgain", "Start a new one from this")}
            </Button>
          )}
        </div>
      </DialogContent>
    </Dialog>
  )
}

/**
 * WHIT-920: where the sender's own submission is — each stage and its outcome,
 * and the notes written for them. Who reviewed it shows only when the workspace
 * shows reviewer names. `askedAgain`: what is asked now stands above, so a request still
 * listed here is an older one.
 */
function SubmissionProgressView({ progress, submissionId, askedAgain }: { progress: SubmissionProgress; submissionId: number; askedAgain: boolean }) {
  const t = useTranslation("forms")
  const { date, dateTime } = useDateDisplay()
  const usual = useUsualAnswer()
  if (progress.stages.length === 0) return null
  const expect = progress.longer_than_usual === true ? t("usual.longer", "This is taking longer than usual.") : usual(progress.usual_answer_days)

  const nameOf = (stage: SubmissionProgress["stages"][number]): string =>
    stage.label ??
    (stage.kind === "finalise"
      ? t("progress.final.stage", "Final document")
      : t("progress.stage", "Stage {number}", { number: stage.position }))

  const statusWord = (stage: SubmissionProgress["stages"][number]): string => {
    // WHIT-921: nobody reviews the final document stage; it is made.
    if (stage.kind === "finalise") {
      if (stage.status === "done") return t("progress.final.ready", "Final document ready")
      if (stage.status === "current") return t("progress.final.waiting", "Final document waiting")
      return t("progress.waiting", "Not reached yet")
    }
    switch (stage.status) {
      case "not_approved":
        return t("progress.notApproved", "Not approved")
      case "sent_back":
        return t("progress.sentBack", "Sent back to you for changes")
      case "current":
        return t("progress.current", "Being reviewed")
      case "waiting":
        return t("progress.waiting", "Not reached yet")
      default:
        return stage.outcome === "approved" ? t("progress.approved", "Approved") : t("progress.done", "Done")
    }
  }

  // Null also where the workspace hides dates.
  const since = (stage: SubmissionProgress["stages"][number]): string | null => (stage.since ? date(stage.since) : null)

  // WHIT-1873: who has it, since when, and what comes after, before the list of stages.
  const readBy = progress.state === "in progress" ? progress.stages.filter((stage) => stage.status === "current" && stage.kind !== "finalise") : []
  const here = readBy[0]
  const next = here === undefined ? undefined : progress.stages.find((stage) => stage.status === "waiting" && stage.position > here.position)

  return (
    <section className="space-y-3 border-b border-border pb-4" aria-label={t("progress.title", "Where it is")}>
      <h3 className="text-sm font-medium">{t("progress.title", "Where it is")}</h3>
      {here !== undefined && (
        <div className="space-y-1 rounded-control bg-muted px-3 py-2 text-sm" data-testid="progress-now">
          <p className="font-medium">
            {since(here) !== null
              ? t("progress.now.since", "With {stage} since {date}", { stage: nameOf(here), date: since(here) ?? "" })
              : t("progress.now", "With {stage}", { stage: nameOf(here) })}
          </p>
          {next !== undefined && <p>{t("progress.next", "Next: {stage}", { stage: nameOf(next) })}</p>}
          {expect !== null && <p>{expect}</p>}
          <p>{t("progress.nothingNeeded", "Nothing is needed from you now. We tell you when there is news.")}</p>
        </div>
      )}
      <ol className="space-y-2">
        {progress.stages.map((stage) => (
          <li key={stage.position} className="flex flex-wrap items-baseline justify-between gap-2 text-sm">
            <span>
              {nameOf(stage)}
            </span>
            <span className="text-muted-foreground">
              {statusWord(stage)}
              {stage.reviewers && stage.reviewers.length > 0 ? ` · ${stage.reviewers.join(", ")}` : ""}
              {since(stage) !== null && <> · <bdi>{since(stage)}</bdi></>}
            </span>
          </li>
        ))}
      </ol>
      {progress.final_document?.can_open === true && (
        <p className="text-sm">
          <a href={`/api/v1/me/form-submissions/${submissionId}/final-document`} target="_blank" rel="noreferrer" className="text-primary underline-offset-4 hover:underline">
            {t("progress.final.open", "Open the final document")}
          </a>
        </p>
      )}
      {progress.final_document?.status === "waiting" && (
        <p className="text-xs text-muted-foreground">
          {/* Only a form that gives the document to its sender may promise it (WHIT-1613). */}
          {progress.final_document.to_applicant === true
            ? t("progress.final.waitingBody", "It has been approved. The final document is being made and will appear here.")
            : t("progress.final.waitingBodyOffice", "It has been approved. The final document is being made.")}
        </p>
      )}
      {progress.notes.length > 0 && (
        <div className="space-y-2">
          <h4 className="text-sm font-medium">{t("progress.notes", "Notes for you")}</h4>
          <ul className="space-y-2">
            {progress.notes.map((note, index) => (
              <li key={`${note.at}-${index}`} className="rounded-control bg-muted px-3 py-2 text-sm">
                <p className="text-xs text-muted-foreground">
                  {note.kind === "sent_back"
                    ? askedAgain
                      ? t("progress.note.askedEarlier", "Asked earlier")
                      : t("progress.note.sentBack", "Changes asked for")
                    : note.kind === "not_approved"
                      ? t("progress.note.notApproved", "Why it was not approved")
                      : t("progress.note.note", "Note")}
                  {note.stage ? ` · ${note.stage}` : ""}
                  {note.from ? ` · ${note.from}` : ""}
                  {" · "}<bdi>{dateTime(note.at) ?? ""}</bdi>
                </p>
                <p dir="auto" className="whitespace-pre-wrap">{note.note}</p>
              </li>
            ))}
          </ul>
        </div>
      )}
    </section>
  )
}

function isBlank(answer: unknown): boolean {
  return answer === null || answer === undefined || answer === "" || (Array.isArray(answer) && answer.length === 0)
}

/** The files answering one question. A submission older than the list still says one came. */
function AttachedFiles({ base, files }: { base: string; files: SubmissionFile[] }) {
  const t = useTranslation("forms")
  if (files.length === 0) return <>{t("responses.attached", "Attached")}</>
  return (
    <span className="flex flex-col items-start gap-2 pt-1">
      {files.map((file) => (
        <Button key={file.id} asChild variant="outline" className="h-auto min-h-10 max-w-full whitespace-normal break-all text-start">
          <a href={`${base}/${file.id}`} download>
            {t("responses.downloadFile", "Download {name}", { name: file.filename ?? t("responses.attachedFile", "attached file") })}
          </a>
        </Button>
      ))}
    </span>
  )
}
