import { charactersOver } from "@whity/ui/text-limit"
import type { FormSettings } from "./form-settings-tab"
import type { LocalizedMap } from "./types"

/** The longest the server keeps of each text of a form, in each language (`FormsApiHandler`). The name has no limit. */
export const FORM_TEXT_MAX = { title: 200, submit_label: 200, description: 10000 } as const

/** `text`, with what was saved before in place of a language that is too long. The same object when all of it fits. */
function keepable(text: LocalizedMap, saved: LocalizedMap | undefined, max: number): LocalizedMap {
  const long = Object.keys(text).filter((language) => charactersOver(text[language] ?? "", max) > 0)
  if (long.length === 0) return text
  const kept = { ...text }
  for (const language of long) {
    if (saved?.[language] === undefined) delete kept[language]
    else kept[language] = saved[language]
  }
  return kept
}

/**
 * The settings a save can send (WHIT-2315): a text that is too long would have the
 * server refuse all of them, and the questions after them. The same object when
 * every text fits.
 */
export function keepableSettings(now: FormSettings, saved: FormSettings): FormSettings {
  const next: FormSettings = {
    ...now,
    title: keepable(now.title, saved.title, FORM_TEXT_MAX.title),
    submit_label: keepable(now.submit_label, saved.submit_label, FORM_TEXT_MAX.submit_label),
    description: keepable(now.description, saved.description, FORM_TEXT_MAX.description),
    sections: now.sections.map((section) => {
      const before = saved.sections.find((one) => one.key === section.key)
      const title = keepable(section.title, before?.title, FORM_TEXT_MAX.title)
      const description = keepable(section.description, before?.description, FORM_TEXT_MAX.description)
      return title === section.title && description === section.description ? section : { ...section, title, description }
    }),
  }
  const same =
    next.title === now.title &&
    next.submit_label === now.submit_label &&
    next.description === now.description &&
    next.sections.every((section, i) => section === now.sections[i])
  return same ? now : next
}
