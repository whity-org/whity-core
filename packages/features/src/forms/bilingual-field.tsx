"use client"

import { Badge } from "@whity/ui/badge"
import { Input } from "@whity/ui/input"
import { TextLimitNote } from "@whity/ui/text-limit"
import { Textarea } from "@whity/ui/textarea"

import { useTranslation } from "../i18n"
import { useTextLimit } from "../i18n/use-text-limit"
import { useFormLanguages, type FormLanguage } from "./form-languages"

export interface BilingualValue {
  ar?: string
  en?: string
  [key: string]: string | undefined
}

/**
 * Text in the languages this form is written in, one input under another with
 * the language named on each, so it is always clear which one you are typing in.
 * Which languages show follows the language selector for the whole screen.
 */
export function BilingualField({
  id,
  label,
  description,
  value,
  onChange,
  disabled,
  className,
  rows,
  maxLength,
  limit,
}: {
  id: string
  label?: string
  description?: string
  value: BilingualValue
  onChange: (next: BilingualValue) => void
  disabled?: boolean
  className?: string
  /** A box of this many lines, for a text of several sentences. One line when absent. */
  rows?: number
  /** Stops typing there. Where a screen saves by itself, use `limit`. */
  maxLength?: number
  /** The most the server keeps: more can be typed, and the field says it isn't saved (WHIT-2315). */
  limit?: number
}) {
  const t = useTranslation("forms")
  const textLimit = useTextLimit()
  const { shown } = useFormLanguages()
  const names: Record<FormLanguage, string> = { en: t("builder.lang.en", "English"), ar: t("builder.lang.ar", "Arabic") }

  return (
    <div className={className}>
      {label !== undefined && <div className="text-sm font-medium">{label}</div>}
      {description !== undefined && <p className="text-xs text-muted-foreground">{description}</p>}
      <div className="mt-2 space-y-3">
        {shown.map((language) => {
          const text = value[language] ?? ""
          const tooLong = limit === undefined ? null : textLimit(text, limit)
          const invalid = tooLong === null ? {} : { "aria-invalid": true, "aria-describedby": `${id}-${language}-limit` }
          return (
            <div key={language} className="space-y-1">
              <div className="flex items-center justify-between gap-2">
                <label htmlFor={`${id}-${language}`} className="flex items-center gap-2 text-xs text-muted-foreground">
                  <Badge variant="outline" className="font-mono uppercase">
                    {language}
                  </Badge>
                  {names[language]}
                </label>
                {text.trim() === "" && <span className="text-xs text-muted-foreground">{t("builder.lang.empty", "Empty")}</span>}
              </div>
              {rows === undefined ? (
                <Input
                  id={`${id}-${language}`}
                  dir={language === "ar" ? "rtl" : "ltr"}
                  lang={language}
                  disabled={disabled}
                  maxLength={maxLength}
                  {...invalid}
                  value={text}
                  onChange={(event) => onChange({ ...value, [language]: event.target.value })}
                />
              ) : (
                <Textarea
                  id={`${id}-${language}`}
                  dir={language === "ar" ? "rtl" : "ltr"}
                  lang={language}
                  rows={rows}
                  disabled={disabled}
                  maxLength={maxLength}
                  {...invalid}
                  value={text}
                  onChange={(event) => onChange({ ...value, [language]: event.target.value })}
                />
              )}
              {tooLong !== null && <TextLimitNote id={`${id}-${language}-limit`} words={tooLong} />}
            </div>
          )
        })}
      </div>
    </div>
  )
}
