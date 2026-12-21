"use client"

import { useEffect, useMemo, useState } from "react"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@whity/ui/card"
import { localizedText } from "@whity/ui/localized-text"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@whity/ui/table"

import { useDateDisplay } from "../datetime"
import { useTranslation, type TranslateFn } from "../i18n"
import { createFormsApi } from "./api"
import { useCurrentLanguage } from "./language"
import type { FormsScreenEnv, GuidedTestResults, GuidedVersionResults } from "./types"

/** "45 sec", "12 min 5 sec", "3 h 20 min", "2 d 4 h": the two largest parts. */
export function durationText(seconds: number, t: TranslateFn): string {
  const parts = [
    { n: Math.floor(seconds / 86400), text: (n: number) => t("guidedTest.days", "{n} d", { n }) },
    { n: Math.floor(seconds / 3600) % 24, text: (n: number) => t("guidedTest.hours", "{n} h", { n }) },
    { n: Math.floor(seconds / 60) % 60, text: (n: number) => t("guidedTest.minutes", "{n} min", { n }) },
    { n: seconds % 60, text: (n: number) => t("guidedTest.seconds", "{n} sec", { n }) },
  ]
  const from = Math.max(0, seconds > 0 ? parts.findIndex((part) => part.n > 0) : 3)
  return parts
    .slice(from, from + 2)
    .filter((part) => part.n > 0 || seconds === 0)
    .map((part) => part.text(part.n))
    .join(" ")
}

/**
 * What a form's test of the guided way shows so far (WHIT-1707): both versions side
 * by side, by the version each person was given. It says plainly when there are too
 * few people to tell. Nothing is drawn for a form that has never been tested.
 */
export function GuidedTestResultsCard({ env, formId }: { env: FormsScreenEnv; formId: number }) {
  const t = useTranslation("forms")
  const { currentLanguage } = useCurrentLanguage()
  const { date } = useDateDisplay()
  const api = useMemo(() => createFormsApi(env.transport), [env.transport])
  const [results, setResults] = useState<GuidedTestResults | null>(null)

  useEffect(() => {
    let cancelled = false
    // Like the summary, a bonus: a server without it leaves the page as it was.
    void api.getGuidedTest(formId, "").then((result) => {
      if (!cancelled) setResults(result.ok ? result.data : null)
    })
    return () => {
      cancelled = true
    }
  }, [api, formId])

  if (results === null || !("normal" in results) || (results.mode !== "test" && results.normal.opened + results.guided.opened === 0)) return null

  const percent = (share: number | null | undefined, count: number) =>
    share === null || share === undefined ? "–" : `${count} (${Math.round(share * 100)}%)`
  const time = (seconds: number | null | undefined) => (seconds === null || seconds === undefined ? "–" : durationText(seconds, t))
  const stop = (version: GuidedVersionResults) => {
    const at = version.stopped_most_at
    if (at === null || at === undefined) return "–"
    const step = at.review
      ? t("guidedTest.review", "Checking the answers")
      : localizedText(at.title ?? null, currentLanguage) || t("guidedTest.step", "Step {number}", { number: at.step })
    return t("guidedTest.stopAt", "{step} ({count} of {total})", { step, count: at.people, total: version.stopped })
  }
  const suggestions = ({ suggestions: given }: GuidedVersionResults) =>
    given ? t("guidedTest.suggestionsKept", "{kept} kept, {changed} changed", { kept: given.kept_each, changed: given.changed_each }) : "–"
  const rows: Array<[string, (version: GuidedVersionResults) => string]> = [
    [t("guidedTest.started", "Started"), (v) => String(v.started)],
    [t("guidedTest.finished", "Finished"), (v) => percent(v.finished_share, v.finished)],
    [t("guidedTest.active", "Time spent filling in"), (v) => time(v.median_active_seconds)],
    [t("guidedTest.elapsed", "From opening to sending"), (v) => time(v.median_elapsed_seconds)],
    [t("guidedTest.switched", "Switched to the other version"), (v) => percent(v.switched_share, v.switched)],
    [t("guidedTest.stopped", "Where most people stopped"), stop],
    // Only a form that suggests answers has something to say here (WHIT-1710).
    ...(results.normal.suggestions || results.guided.suggestions ? [[t("guidedTest.suggestions", "Suggested answers in each form"), suggestions] as [string, typeof suggestions]] : []),
  ]
  const conclusion = {
    too_few: t(
      "guidedTest.tooFew",
      "Too few people so far to say which is faster. Each version needs at least {enough} finished forms: the normal form has {normal}, the guided way {guided}.",
      { enough: results.enough, normal: results.normal.finished, guided: results.guided.finished }
    ),
    no_clear_difference: t("guidedTest.noDifference", "No clear difference in the time spent. What you see could be chance."),
    guided_faster: t("guidedTest.guidedFaster", "People given the guided way spent less time filling in, more than chance would explain."),
    normal_faster: t("guidedTest.normalFaster", "People given the normal form spent less time filling in, more than chance would explain."),
  }[results.conclusion]
  const leftOut = results.not_counted.already_started + results.not_counted.staff

  return (
    <Card data-testid="guided-test-results">
      <CardHeader>
        <CardTitle className="text-base">{t("guidedTest.title", "Normal form and guided way (beta)")}</CardTitle>
        <CardDescription>
          {results.mode === "test"
            ? t("guidedTest.running", "{share}% of people start in the guided way. Everyone counts under the version they were given, even if they switched.", { share: results.share })
            : t("guidedTest.over", "The test is not running now. Everyone counts under the version they were given, even if they switched.")}
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-4">
        <p className="rounded-lg bg-muted px-3 py-2 text-sm font-medium" data-testid="guided-test-conclusion">
          {conclusion}
        </p>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>
                <span className="sr-only">{t("guidedTest.measure", "What was measured")}</span>
              </TableHead>
              <TableHead>{t("guidedTest.normal", "Normal form")}</TableHead>
              <TableHead>{t("guidedTest.guided", "Guided way")}</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {rows.map(([label, value]) => (
              <TableRow key={label}>
                <TableHead scope="row" className="whitespace-normal">
                  {label}
                </TableHead>
                <TableCell className="whitespace-normal tabular-nums">{value(results.normal)}</TableCell>
                <TableCell className="whitespace-normal tabular-nums">{value(results.guided)}</TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
        <div className="space-y-1 text-sm text-muted-foreground">
          <p>
            {t(
              "guidedTest.about",
              "Times are the middle value of the people who finished. Time spent filling in leaves out breaks. People count as stopped after a day without coming back."
            )}
          </p>
          {results.since !== null && results.since !== undefined && (
            <p>{t("guidedTest.since", "Counting since {date}.", { date: date(results.since) ?? "" })}</p>
          )}
          {leftOut > 0 && (
            <p>
              {t("guidedTest.leftOut", "Left out: {started} who had already started before, and {staff} who manage forms here.", {
                started: results.not_counted.already_started,
                staff: results.not_counted.staff,
              })}
            </p>
          )}
        </div>
      </CardContent>
    </Card>
  )
}
