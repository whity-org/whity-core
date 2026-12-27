"use client"

import { useCallback, useEffect, useMemo, useState } from "react"
import { Button } from "@whity/ui/button"
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@whity/ui/dialog"
import { AreaError } from "@whity/ui/page-states"

import { useTranslation } from "../i18n"
import { createFormsApi } from "./api"
import { ChoiceSelect } from "./choice-select"
import type { FormsScreenEnv, RouteMoveItem, RouteMoveResult } from "./types"

/**
 * Move the open responses of a form to another route (WHIT-1714): choose the
 * route, read what would happen to each response, then move them. The server
 * works out the list by doing the move and undoing it, so what it shows is what
 * happens.
 */
export function MoveRouteDialog({ env, formId, onClose, onMoved }: { env: FormsScreenEnv; formId: number; onClose: () => void; onMoved: () => void }) {
  const t = useTranslation("forms")
  const api = useMemo(() => createFormsApi(env.transport), [env.transport])
  const [routes, setRoutes] = useState<Array<{ id: number; name: string }>>([])
  const [target, setTarget] = useState<number | null>(null)
  const [preview, setPreview] = useState<RouteMoveResult | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  const look = useCallback(
    async (routeId: number) => {
      setTarget(routeId)
      setPreview(null)
      setError(null)
      const result = await api.moveRoutes(formId, { route_template_id: routeId }, t("moveRoute.error", "What would move could not be worked out."))
      if (result.ok) setPreview(result.data)
      else setError(result.message)
    },
    [api, formId, t]
  )

  useEffect(() => {
    void (async () => {
      const failed = t("moveRoute.routesError", "The routes could not be loaded.")
      const [listed, form] = await Promise.all([api.listRoutes(failed), api.getForm(formId, failed)])
      const own = form.ok ? form.data.route_template_id : null
      if (listed.ok) setRoutes(listed.data)
      // Without the right to see routes, the form's own is still a choice.
      else if (own !== null) setRoutes([{ id: own, name: t("moveRoute.own", "The form's own route") }])
      else return setError(listed.message)
      if (own !== null) await look(own)
    })()
  }, [api, formId, look, t])

  const reason = (item: RouteMoveItem): string => {
    switch (item.reason) {
      case "same_route":
        return t("moveRoute.stay.same", "Already on this route")
      case "finalising":
        return t("moveRoute.stay.finalising", "Its final document is made or being made")
      case "finished":
        return t("moveRoute.stay.finished", "Finished")
      case "withdrawn":
        return t("moveRoute.stay.withdrawn", "Withdrawn")
      case "has_document":
        return t("moveRoute.stay.document", "Its route is on a document")
      case "several_routes":
        return t("moveRoute.stay.several", "Open on more than one route")
      case "nobody":
        return t("moveRoute.stay.nobody", "Nobody would get it at the first stage")
      case "template":
        return item.message ?? t("moveRoute.stay.template", "This route can't be used")
      default:
        return t("moveRoute.stay.other", "It can't be moved")
    }
  }
  const nameOf = (item: RouteMoveItem) => item.reference ?? `#${item.submission_id}`
  const stays = preview?.items.filter((item) => !item.can_move) ?? []
  const moves = preview?.items.filter((item) => item.can_move) ?? []

  const move = async () => {
    if (target === null || moves.length === 0) return
    setBusy(true)
    const result = await api.moveRoutes(
      formId,
      { route_template_id: target, submission_ids: moves.map((item) => item.submission_id), apply: true },
      t("moveRoute.failed", "The responses could not be moved. Look at the list again before you retry.")
    )
    setBusy(false)
    if (!result.ok) {
      env.notify(result.message, "error")
      return
    }
    const moved = result.data.items.filter((item) => item.can_move).length
    env.notify(
      moved === moves.length
        ? t("moveRoute.done", "Moved: {count}.", { count: moved })
        : t("moveRoute.doneSome", "Moved: {count}. The others changed in the meantime and stayed.", { count: moved }),
      moved === moves.length ? "success" : "info"
    )
    onMoved()
  }

  return (
    <Dialog open onOpenChange={(open) => !open && !busy && onClose()}>
      <DialogContent className="max-h-[85vh] overflow-y-auto sm:max-w-xl">
        <DialogHeader>
          <DialogTitle>{t("moveRoute.title", "Move to another route")}</DialogTitle>
          <DialogDescription>
            {t(
              "moveRoute.body",
              "Open responses start again at the new route's first stage. What happened before stays in each one's record. Whoever they now wait for gets one message; the people who sent them get none."
            )}
          </DialogDescription>
        </DialogHeader>
        {routes.length > 0 && (
          <div className="space-y-1">
            <label htmlFor="move-route-target" className="text-sm font-medium">
              {t("moveRoute.route", "Route")}
            </label>
            <ChoiceSelect
              id="move-route-target"
              value={target === null ? "" : String(target)}
              options={routes.map((route) => ({ value: String(route.id), label: route.name }))}
              onChange={(next) => void look(Number(next))}
              disabled={busy}
            />
          </div>
        )}
        {error !== null ? (
          <AreaError message={error} retryLabel={t("builder.retry", "Try again")} onRetry={() => target !== null && void look(target)} />
        ) : preview === null ? (
          target !== null && <p className="text-sm text-muted-foreground">{t("moveRoute.loading", "Working out what would move")}</p>
        ) : (
          <div className="space-y-4" aria-live="polite">
            {preview.items.length === 0 && <p className="text-sm text-muted-foreground">{t("moveRoute.none", "No response is open.")}</p>}
            {moves.length > 0 && (
              <section className="space-y-2">
                <h3 className="text-sm font-medium">{t("moveRoute.moves", "Would move: {count}", { count: moves.length })}</h3>
                <ul className="divide-y divide-border rounded-control border border-border">
                  {moves.map((item) => (
                    <li key={item.submission_id} className="px-3 py-2 text-sm">
                      <p className="font-mono" dir="ltr">
                        <bdi>{nameOf(item)}</bdi>
                      </p>
                      <p className="text-muted-foreground">
                        {item.waits_for_sender
                          ? t("moveRoute.waits", "Still waiting for changes from the person who sent it. Then it starts the new route.")
                          : t("moveRoute.to", "Now with {from}. Goes to {to}, people: {people}.", {
                              from: item.from_step ?? t("moveRoute.unnamed", "an unnamed stage"),
                              to: item.to_step ?? t("moveRoute.unnamed", "an unnamed stage"),
                              people: item.people,
                            })}
                      </p>
                    </li>
                  ))}
                </ul>
              </section>
            )}
            {stays.length > 0 && (
              <section className="space-y-2">
                <h3 className="text-sm font-medium">{t("moveRoute.stays", "Would stay: {count}", { count: stays.length })}</h3>
                <ul className="divide-y divide-border rounded-control border border-border">
                  {stays.map((item) => (
                    <li key={item.submission_id} className="px-3 py-2 text-sm">
                      <p className="font-mono" dir="ltr">
                        <bdi>{nameOf(item)}</bdi>
                      </p>
                      <p className="text-muted-foreground">{reason(item)}</p>
                    </li>
                  ))}
                </ul>
              </section>
            )}
            {preview.left > 0 && (
              <p className="text-sm text-muted-foreground">
                {t("moveRoute.left", "Only the first 100 are shown. Move these, then open this again for the other {count}.", { count: preview.left })}
              </p>
            )}
          </div>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            {t("builder.cancel", "Cancel")}
          </Button>
          <Button onClick={() => void move()} disabled={busy || moves.length === 0}>
            {moves.length > 0 ? t("moveRoute.move", "Move {count}", { count: moves.length }) : t("moveRoute.moveNone", "Move")}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
