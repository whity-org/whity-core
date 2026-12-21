import type { FieldCondition, FieldDraft, FieldSuggestions, LocalizedMap, QuickAnswerDef, SuggestedDateDef, SuggestionRuleDef } from "./types"

/**
 * What the builder knows about suggested answers (WHIT-1710). The server decides:
 * this mirrors `AnswerSuggestions` closely enough that a half-written suggestion waits
 * quietly on the page instead of being sent and refused.
 */

/** Questions that may be suggested an answer. Files, signatures and tick boxes never. */
export const SUGGESTABLE_KINDS: readonly string[] = ["text", "textarea", "number", "date", "select", "multiselect"]

const TEXT_KINDS: readonly string[] = ["text", "textarea"]

/** Where a suggestion can come from. */
export type SuggestionSource = "value" | "date" | "account" | "answer" | "last_submission"

export function sourcesFor(kind: string): SuggestionSource[] {
  return ["value", ...(kind === "date" ? (["date"] as const) : []), ...(TEXT_KINDS.includes(kind) ? (["account"] as const) : []), "answer", "last_submission"]
}

export function sourceOf(rule: SuggestionRuleDef): SuggestionSource {
  if (rule.date !== undefined) return "date"
  if (rule.account !== undefined) return "account"
  if (rule.answer !== undefined) return "answer"
  return rule.last_submission === true ? "last_submission" : "value"
}

/** Other questions whose answer could be copied into this one. */
export function copyableInto(fields: readonly FieldDraft[], field: FieldDraft): FieldDraft[] {
  const from: Record<string, readonly string[]> = { text: ["text", "number", "date"], textarea: ["textarea", "text", "number", "date"] }
  return fields.filter((one) => one.field_key !== field.field_key && (from[field.field_type] ?? [field.field_type]).includes(one.field_type))
}

function cleanDate(date: SuggestedDateDef): SuggestedDateDef {
  const clean: SuggestedDateDef = { from: date.from }
  for (const unit of ["years", "months", "days"] as const) if (date[unit]) clean[unit] = date[unit]
  return clean
}

function cleanWords(map: LocalizedMap | undefined): LocalizedMap {
  const clean: LocalizedMap = {}
  for (const [language, words] of Object.entries(map ?? {})) {
    if (words !== undefined && words.trim() !== "") clean[language] = words.trim()
  }
  return clean
}

function cleanRule(rule: SuggestionRuleDef, field: FieldDraft): SuggestionRuleDef | null {
  const source = sourceOf(rule)
  if (!sourcesFor(field.field_type).includes(source)) return null
  const when = rule.when === undefined || rule.when.length === 0 ? {} : { when: rule.when }
  if (source === "date" && rule.date !== undefined) return { ...when, date: cleanDate(rule.date) }
  if (source === "account") return { ...when, account: rule.account }
  if (source === "answer") return rule.answer === "" ? null : { ...when, answer: rule.answer }
  if (source === "last_submission") return { ...when, last_submission: true }
  const offered = field.options.map((option) => option.value)
  if (field.field_type === "multiselect") {
    const chosen = (Array.isArray(rule.value) ? rule.value : []).filter((one) => offered.includes(one))
    return chosen.length > 0 ? { ...when, value: chosen } : null
  }
  const value = typeof rule.value === "string" ? rule.value.trim() : rule.value
  if (value === undefined || value === "" || Array.isArray(value)) return null
  if (field.field_type === "select" && !offered.includes(String(value))) return null
  if (field.field_type === "number") return Number.isNaN(Number(value)) ? null : { ...when, value: Number(value) }
  return { ...when, value }
}

function cleanQuick(quick: QuickAnswerDef, field: FieldDraft): QuickAnswerDef | null {
  const label = cleanWords(quick.label)
  const named = Object.keys(label).length > 0 ? { label } : {}
  if (quick.date !== undefined) return field.field_type === "date" ? { ...named, date: cleanDate(quick.date) } : null
  const text = cleanWords(quick.text)
  return TEXT_KINDS.includes(field.field_type) && Object.keys(text).length > 0 ? { ...named, text } : null
}

/** One question's suggestions as the server stores them; null when there are none worth sending. */
export function cleanSuggestions(field: FieldDraft): FieldSuggestions | null {
  const set = field.suggestions
  if (set === null || set === undefined) return null
  if (set.own_answer === true) return { own_answer: true }
  if (!SUGGESTABLE_KINDS.includes(field.field_type)) return null
  const suggest = (set.suggest ?? []).map((rule) => cleanRule(rule, field)).filter((rule) => rule !== null)
  const quick = (set.quick ?? []).map((one) => cleanQuick(one, field)).filter((one) => one !== null)
  const clean = { ...(suggest.length > 0 ? { suggest } : {}), ...(quick.length > 0 ? { quick } : {}) }
  return Object.keys(clean).length > 0 ? clean : null
}

/**
 * Suggestions after a question they read changed key, or (`to` null) was removed.
 * What can't work without it goes with it.
 */
export function followKey(set: FieldSuggestions, from: string, to: string | null): FieldSuggestions {
  const reads = (one: SuggestionRuleDef) => one.date?.from === from || one.answer === from || (one.when ?? []).some((condition) => condition.field === from)
  const moved = (one: SuggestionRuleDef, key: string): SuggestionRuleDef => ({
    ...one,
    ...(one.date?.from === from ? { date: { ...one.date, from: key } } : {}),
    ...(one.answer === from ? { answer: key } : {}),
    ...(one.when !== undefined ? { when: one.when.map((condition) => (condition.field === from ? ({ ...condition, field: key } as FieldCondition) : condition)) } : {}),
  })
  const next: FieldSuggestions = { ...set }
  if (set.suggest !== undefined) next.suggest = set.suggest.flatMap((one) => (!reads(one) ? [one] : to === null ? [] : [moved(one, to)]))
  if (set.quick !== undefined) {
    next.quick = set.quick.flatMap((one) => (one.date?.from !== from ? [one] : to === null ? [] : [{ ...one, date: { ...one.date, from: to } }]))
  }
  return next
}

function holds(condition: FieldCondition, value: string | number | string[]): boolean {
  const is = (one: unknown) => (Array.isArray(value) ? value.includes(String(one)) : String(value) === String(one))
  if (condition.answered === true) return true
  if (condition.equals !== undefined) return is(condition.equals)
  if (condition.notEquals !== undefined) return !is(condition.notEquals)
  return (condition.in ?? []).some(is)
}

/** Required questions nobody would be asked, or might not be, if this question's suggestions were left as they are. */
export function hiddenBySuggestions(fields: readonly FieldDraft[], field: FieldDraft): FieldDraft[] {
  const hidden = new Set<string>()
  for (const rule of cleanSuggestions(field)?.suggest ?? []) {
    const here = new Set<string>()
    for (let before = -1; before < here.size; ) {
      before = here.size
      for (const other of fields) {
        const condition = other.visible_when
        if (condition === null) continue
        const byAnswer = condition.field === field.field_key && condition.answered !== true && (rule.value === undefined || !holds(condition, rule.value))
        if (byAnswer || here.has(condition.field)) here.add(other.field_key)
      }
    }
    here.forEach((key) => hidden.add(key))
  }
  return fields.filter((one) => hidden.has(one.field_key) && one.is_required)
}
