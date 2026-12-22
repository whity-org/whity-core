"use client"

import { useEffect, useMemo, useState } from "react"
import { Button } from "@whity/ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@whity/ui/card"
import { Checkbox } from "@whity/ui/checkbox"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@whity/ui/dialog"
import { Switch } from "@whity/ui/switch"
import { localizedText } from "@whity/ui/localized-text"

import { useTranslation } from "../i18n"
import { createFormsApi } from "./api"
import { useCurrentLanguage } from "./language"
import { Bars } from "./responses-summary"
import type { FormsScreenEnv, UnfinishedSummary } from "./types"

/** The numbers, or null while they load and from a server without them. */
function useUnfinished(env: FormsScreenEnv, formId: number): UnfinishedSummary | null {
  const api = useMemo(() => createFormsApi(env.transport), [env.transport])
  const [summary, setSummary] = useState<UnfinishedSummary | null>(null)
  useEffect(() => {
    let live = true
    void api.getUnfinished(formId, "").then((result) => {
      if (live) setSummary(result.ok && Array.isArray(result.data?.steps) ? result.data : null)
    })
    return () => {
      live = false
    }
  }, [api, formId])

  return summary
}

/** "3 people started this and have not sent it", and at which step they stopped (WHIT-1762). */
export function UnfinishedCard({ env, formId }: { env: FormsScreenEnv; formId: number }) {
  const t = useTranslation("forms")
  const { currentLanguage } = useCurrentLanguage()
  const summary = useUnfinished(env, formId)
  if (summary === null || summary.total === 0) return null

  const stops = [
    ...summary.steps.map((step, index) => ({
      label: localizedText(step.title, currentLanguage) || t("step.untitled", "Part {number}", { number: index + 1 }),
      count: step.count,
    })),
    { label: t("unfinished.review", "Review, before sending"), count: summary.review },
  ].filter((row) => row.count > 0)

  return (
    <Card data-testid="unfinished-forms">
      <CardHeader>
        <CardTitle className="text-base">{t("unfinished.title", "Started, not sent: {count}", { count: summary.total })}</CardTitle>
        <CardDescription>
          {t("unfinished.body", "The step where each person stopped. Their names and answers stay private until they send the form.")}
        </CardDescription>
      </CardHeader>
      {summary.steps.length > 1 && (
        <CardContent>
          <Bars rows={stops} max={Math.max(0, ...stops.map((row) => row.count))} />
        </CardContent>
      )}
    </Card>
  )
}

/** The switch for reminders, and what turning it on asks first. */
export function UnfinishedReminders({
  env,
  formId,
  on,
  disabled,
  onChange,
}: {
  env: FormsScreenEnv
  formId: number
  on: boolean
  disabled: boolean
  onChange: (changes: { draft_reminders: boolean; remind_started?: boolean }) => void
}) {
  const t = useTranslation("forms")
  const summary = useUnfinished(env, formId)
  const [asking, setAsking] = useState(false)
  const [include, setInclude] = useState(false)
  const canRemind = summary?.can_remind ?? 0

  function change(next: boolean) {
    if (!next) return onChange({ draft_reminders: false })
    if (canRemind === 0) return onChange({ draft_reminders: true })
    setInclude(false)
    setAsking(true)
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle>{t("unfinished.reminders", "People who don't finish")}</CardTitle>
        <CardDescription>
          {summary === null
            ? t("unfinished.reminders.body", "For people who sign in, start this form and don't send it.")
            : t("unfinished.reminders.count", "Started and not sent now: {count}.", { count: summary.total })}
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-1">
        <div className="flex items-center gap-3">
          <Switch id="form-draft-reminders" checked={on} disabled={disabled} onCheckedChange={change} />
          <label htmlFor="form-draft-reminders" className="text-sm font-medium">
            {t("unfinished.reminders.switch", "Remind them to finish it")}
          </label>
        </div>
        <p className="text-xs text-muted-foreground">
          {t(
            "unfinished.reminders.how",
            "By email and in the app, 2 days after they last saved and once more after 7 days, then never again. The reminder opens the form where they stopped. They can stop it with one click, and nobody is reminded once they send it or the form closes."
          )}
        </p>
      </CardContent>
      {asking && (
        <Dialog open onOpenChange={(open) => !open && setAsking(false)}>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>{t("unfinished.ask.title", "Turn on reminders?")}</DialogTitle>
              <DialogDescription>
                {t("unfinished.ask.body", "From now on, people who start this form and don't send it get up to two reminders.")}
              </DialogDescription>
            </DialogHeader>
            <label className="flex items-start gap-3 text-sm">
              <Checkbox className="mt-0.5" checked={include} onCheckedChange={(value) => setInclude(value === true)} />
              <span>
                <span className="font-medium">
                  {t("unfinished.ask.include", "Also remind those who already started ({count})", { count: canRemind })}
                </span>
                <span className="block text-muted-foreground">
                  {t("unfinished.ask.once", "Each of them gets one reminder, not two. It goes out during the day, once 2 days have passed since they last saved.")}
                </span>
              </span>
            </label>
            <DialogFooter>
              <Button variant="outline" onClick={() => setAsking(false)}>
                {t("unfinished.ask.cancel", "Cancel")}
              </Button>
              <Button
                onClick={() => {
                  setAsking(false)
                  onChange({ draft_reminders: true, ...(include ? { remind_started: true } : {}) })
                }}
              >
                {t("unfinished.ask.confirm", "Turn on")}
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}
    </Card>
  )
}
