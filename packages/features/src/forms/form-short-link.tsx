"use client"

import { useState } from "react"

import { Button } from "@whity/ui/button"
import { Input } from "@whity/ui/input"

import { useTranslation } from "../i18n"

const SHAPE = /^(?=.{3,40}$)[a-z0-9]+(?:-[a-z0-9]+)*$/

/** The short, readable address of a form's public link (WHIT-1618). */
export function FormShortLink({
  url,
  alias,
  disabled,
  onChange,
}: {
  url: string
  alias: string | null
  disabled: boolean
  onChange: (change: { alias: string | null } | { generate: true }) => Promise<string | null>
}) {
  const t = useTranslation("forms")
  const [value, setValue] = useState(alias ?? "")
  const [error, setError] = useState<string | null>(null)
  const prefix = url.slice(0, url.lastIndexOf("/") + 1).replace(/^https?:\/\//, "")
  const ending = value.trim().toLowerCase()

  async function change(next: { alias: string | null } | { generate: true }) {
    setError(null)
    setError(await onChange(next))
  }

  return (
    <form
      className="space-y-1.5 pt-2"
      onSubmit={(e) => {
        e.preventDefault()
        if (!SHAPE.test(ending)) {
          setError(t("builder.settings.short.shape", "Use 3 to 40 English letters, digits and hyphens, such as ethics-2027."))
          return
        }
        void change({ alias: ending })
      }}
    >
      <label htmlFor="form-short-link" className="text-sm font-medium">
        {t("builder.settings.short", "Short link")}
      </label>
      <div className="flex flex-wrap items-center gap-2">
        <div dir="ltr" className="flex min-w-0 flex-1 items-center gap-2">
          <span className="shrink-0 text-sm text-muted-foreground">{prefix}</span>
          <Input
            id="form-short-link"
            className="min-w-32"
            value={value}
            maxLength={40}
            placeholder="ethics-2027"
            autoComplete="off"
            spellCheck={false}
            disabled={disabled}
            aria-invalid={error !== null}
            aria-describedby="form-short-link-hint"
            onChange={(e) => {
              setValue(e.target.value)
              setError(null)
            }}
          />
        </div>
        <Button type="submit" variant="outline" disabled={disabled || ending === "" || ending === alias}>
          {t("builder.settings.short.save", "Save short link")}
        </Button>
        {alias === null ? (
          <Button type="button" variant="outline" disabled={disabled} onClick={() => void change({ generate: true })}>
            {t("builder.settings.short.make", "Make one for me")}
          </Button>
        ) : (
          <Button type="button" variant="outline" disabled={disabled} onClick={() => void change({ alias: null })}>
            {t("builder.settings.short.remove", "Remove")}
          </Button>
        )}
      </div>
      {error !== null && (
        <p role="alert" className="text-sm text-destructive">
          {error}
        </p>
      )}
      <p id="form-short-link-hint" className="text-xs text-muted-foreground">
        {alias === null
          ? t("builder.settings.short.hint", "Easy to read out, type and print. Anyone can guess it and open the form. The long link keeps working.")
          : t("builder.settings.short.hintSet", "If you change or remove it, the old short link stops working. The long link keeps working.")}
      </p>
    </form>
  )
}
