"use client"

import { useEffect, useMemo, useState } from "react"
import { useTranslation } from "../i18n"
import { EmptyState } from "@whity/ui/empty-state"
import { createFormsApi } from "./api"
import { ResponseDialog } from "./responses-tab"
import type { FormsScreenEnv } from "./types"

/**
 * One response at its own address, where the QR code on a printout leads
 * (WHIT-1708): the sender sees their own, the people who read the workspace's
 * responses see theirs, and anybody else is told so and nothing about it.
 */
export function ResponsePage({ env, submissionId, home }: { env: FormsScreenEnv; submissionId: number; home: string }) {
  const t = useTranslation("forms")
  const api = useMemo(() => createFormsApi(env.transport), [env.transport])
  const [access, setAccess] = useState<"asking" | "mine" | "reader" | "none">("asking")

  useEffect(() => {
    let left = false
    void (async () => {
      const mine = await api.getMySubmission(submissionId, "")
      const next = mine.ok ? "mine" : (await api.getSubmission(submissionId, "")).ok ? "reader" : "none"
      if (!left) setAccess(next)
    })()
    return () => {
      left = true
    }
  }, [api, submissionId])

  if (access === "asking") return <p className="text-sm text-muted-foreground">{t("responses.loading", "Loading responses")}</p>
  if (access === "none") {
    return (
      <EmptyState
        title={t("response.none.title", "You can’t open this response")}
        description={t("response.none.body", "It may belong to another workspace, or only the person who sent it and the people who review it can read it.")}
      />
    )
  }

  return <ResponseDialog env={env} submissionId={submissionId} mine={access === "mine"} onClose={() => env.navigate(home)} />
}
