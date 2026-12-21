"use client"

import type { ReactNode } from "react"
import { Alert, AlertDescription } from "@whity/ui/alert"
import { Button } from "@whity/ui/button"
import { Checkbox } from "@whity/ui/checkbox"
import { IconButton } from "@whity/ui/icon-button"
import { Input } from "@whity/ui/input"
import { localizedText } from "@whity/ui/localized-text"
import { Switch } from "@whity/ui/switch"

import { useTranslation } from "../i18n"
import { BilingualField } from "./bilingual-field"
import { canControl, conditionOperator } from "./builder-model"
import { ChoiceSelect } from "./choice-select"
import { useCurrentLanguage } from "./language"
import { copyableInto, hiddenBySuggestions, sourceOf, sourcesFor, SUGGESTABLE_KINDS, type SuggestionSource } from "./suggestions-model"
import { asMap } from "./text"
import type { FieldCondition, FieldDraft, FieldSuggestions, QuickAnswerDef, SuggestedDateDef, SuggestionRuleDef } from "./types"

const ALWAYS = "__always__"
const RULES_MAX = 10
const QUICK_MAX = 8

function Item({ title, removeLabel, onRemove, children }: { title: string; removeLabel: string; onRemove?: () => void; children: ReactNode }) {
  return (
    <div className="space-y-3 rounded-card border border-border bg-muted/40 p-3">
      <div className="flex items-center justify-between">
        <span className="text-xs font-semibold">{title}</span>
        {onRemove !== undefined && <IconButton icon="delete" size="sm" label={removeLabel} onClick={onRemove} />}
      </div>
      {children}
    </div>
  )
}

/**
 * One question's suggested and quick answers for the guided way (WHIT-1710). The
 * person filling the form in sees a suggestion marked as one, and may change it.
 */
export function SuggestionsPanel({
  field,
  fields,
  readOnly,
  onChange,
}: {
  field: FieldDraft
  fields: readonly FieldDraft[]
  readOnly: boolean
  onChange: (next: FieldSuggestions | null) => void
}) {
  const t = useTranslation("forms")
  const { currentLanguage } = useCurrentLanguage()
  const nameOf = (one: FieldDraft) => localizedText(one.label, currentLanguage) || one.field_key
  const choicesOf = (one: FieldDraft) =>
    one.field_type === "checkbox"
      ? [
          { value: "true", label: t("builder.panel.yes", "Yes") },
          { value: "false", label: t("builder.panel.no", "No") },
        ]
      : one.options.map((option) => ({ value: option.value, label: localizedText(option.label, currentLanguage) || option.value }))

  if (!SUGGESTABLE_KINDS.includes(field.field_type)) {
    return (
      <p className="text-sm text-muted-foreground">
        {t("builder.suggest.never", "This type of question is never suggested an answer. The person answers it themselves.")}
      </p>
    )
  }

  const set = field.suggestions ?? {}
  const suggest = set.suggest ?? []
  const quick = set.quick ?? []
  const others = fields.filter((one) => one.field_key !== field.field_key)
  const dates = others.filter((one) => one.field_type === "date")
  const copyable = copyableInto(fields, field)
  const hides = hiddenBySuggestions(fields, field)
  const sourceNames: Record<SuggestionSource, string> = {
    value: t("builder.suggest.source.value", "This answer"),
    date: t("builder.suggest.source.date", "A date counted from another"),
    account: t("builder.suggest.source.account", "From their account"),
    answer: t("builder.suggest.source.answer", "Same as another question"),
    last_submission: t("builder.suggest.source.last", "What they answered last time"),
  }
  const sources = sourcesFor(field.field_type).filter((source) => source !== "answer" || copyable.length > 0)

  const setRule = (at: number, next: SuggestionRuleDef) => onChange({ ...set, suggest: suggest.map((one, i) => (i === at ? next : one)) })
  const setQuick = (at: number, patch: QuickAnswerDef) => onChange({ ...set, quick: quick.map((one, i) => (i === at ? { ...one, ...patch } : one)) })

  /** A rule starting from another source, keeping when it applies. */
  function started(source: SuggestionSource, when?: FieldCondition[]): SuggestionRuleDef {
    const kept = when === undefined ? {} : { when }
    if (source === "date") return { ...kept, date: { from: "today" } }
    if (source === "account") return { ...kept, account: "profile.display_name" }
    if (source === "answer") return { ...kept, answer: copyable[0]?.field_key ?? "" }
    if (source === "last_submission") return { ...kept, last_submission: true }
    if (field.field_type === "multiselect") return { ...kept, value: [] }
    return { ...kept, value: field.field_type === "select" ? (field.options[0]?.value ?? "") : "" }
  }

  function dateInputs(id: string, date: SuggestedDateDef, change: (next: SuggestedDateDef) => void) {
    const units = [
      ["years", t("builder.suggest.date.years", "Years after")],
      ["months", t("builder.suggest.date.months", "Months after")],
      ["days", t("builder.suggest.date.days", "Days after")],
    ] as const
    return (
      <div className="space-y-3">
        <ChoiceSelect
          label={t("builder.suggest.date.from", "Counted from")}
          value={date.from}
          disabled={readOnly}
          options={[
            { value: "today", label: t("builder.suggest.date.today", "The day they fill it in") },
            ...dates.map((one) => ({ value: one.field_key, label: nameOf(one) })),
          ]}
          onChange={(from) => change({ ...date, from })}
        />
        <div className="grid grid-cols-3 gap-2">
          {units.map(([unit, label]) => (
            <div key={unit} className="space-y-1">
              <label className="text-xs text-muted-foreground" htmlFor={`${id}-${unit}`}>
                {label}
              </label>
              <Input
                id={`${id}-${unit}`}
                type="number"
                step={1}
                disabled={readOnly}
                value={date[unit] ?? ""}
                onChange={(event) => change({ ...date, [unit]: event.target.value === "" ? undefined : Math.trunc(Number(event.target.value)) })}
              />
            </div>
          ))}
        </div>
      </div>
    )
  }

  function valueInput(rule: SuggestionRuleDef, at: number) {
    const id = `q-suggest-${at}-value`
    const label = t("builder.suggest.value", "Suggested answer")
    if (field.field_type === "select") {
      return (
        <ChoiceSelect id={id} label={label} value={String(rule.value ?? "")} disabled={readOnly} options={choicesOf(field)} onChange={(value) => setRule(at, { ...rule, value })} />
      )
    }
    if (field.field_type === "multiselect") {
      const chosen = Array.isArray(rule.value) ? rule.value : []
      return (
        <div role="group" aria-label={label} className="space-y-2">
          {choicesOf(field).map((choice, i) => (
            <div key={choice.value} className="flex items-center gap-2">
              <Checkbox
                id={`${id}-${i}`}
                checked={chosen.includes(choice.value)}
                disabled={readOnly}
                onCheckedChange={(on) => setRule(at, { ...rule, value: on === true ? [...chosen, choice.value] : chosen.filter((one) => one !== choice.value) })}
              />
              <label htmlFor={`${id}-${i}`} className="text-sm">
                {choice.label}
              </label>
            </div>
          ))}
        </div>
      )
    }
    return (
      <Input
        id={id}
        aria-label={label}
        dir="auto"
        type={field.field_type === "number" || field.field_type === "date" ? field.field_type : "text"}
        disabled={readOnly}
        value={Array.isArray(rule.value) ? "" : (rule.value ?? "")}
        onChange={(event) => setRule(at, { ...rule, value: event.target.value })}
      />
    )
  }

  function whenInputs(rule: SuggestionRuleDef, at: number) {
    const [first, ...more] = rule.when ?? []
    const source = others.find((one) => one.field_key === first?.field)
    const operator = first === undefined ? "equals" : conditionOperator(first)
    const answers = source === undefined ? [] : choicesOf(source)
    const answer = String(first?.equals ?? first?.notEquals ?? first?.in?.[0] ?? answers[0]?.value ?? "")

    function setWhen(key: string, nextOperator: string, value: string) {
      const rest = { ...rule }
      delete rest.when
      if (key === ALWAYS) return setRule(at, rest)
      const asked = others.find((one) => one.field_key === key)
      const typed = asked?.field_type === "checkbox" ? value !== "false" : value
      const condition: FieldCondition =
        asked === undefined || !canControl(asked) || nextOperator === "answered"
          ? { field: key, answered: true }
          : nextOperator === "notEquals"
            ? { field: key, notEquals: typed }
            : { field: key, equals: typed }
      setRule(at, { ...rest, when: [condition, ...more] })
    }

    return (
      <div className="space-y-2">
        <label htmlFor={`q-suggest-${at}-when`} className="text-xs text-muted-foreground">
          {t("builder.suggest.when", "When to suggest it")}
        </label>
        <ChoiceSelect
          id={`q-suggest-${at}-when`}
          value={first?.field ?? ALWAYS}
          disabled={readOnly || others.length === 0}
          options={[
            { value: ALWAYS, label: t("builder.panel.show.always", "Always") },
            ...others.map((one) => ({ value: one.field_key, label: t("builder.panel.show.onlyIf", "Only if: {question}", { question: nameOf(one) }) })),
          ]}
          onChange={(key) => {
            const asked = others.find((one) => one.field_key === key)
            setWhen(key, "equals", asked === undefined ? "" : (choicesOf(asked)[0]?.value ?? ""))
          }}
        />
        {first !== undefined && source !== undefined && canControl(source) && (
          <div className="grid grid-cols-2 gap-2">
            <ChoiceSelect
              label={t("builder.panel.show.operator", "Condition")}
              value={operator}
              disabled={readOnly}
              options={[
                { value: "equals", label: t("builder.panel.show.op.equals", "is") },
                { value: "notEquals", label: t("builder.panel.show.op.notEquals", "is not") },
                { value: "answered", label: t("builder.panel.show.op.answered", "is answered") },
              ]}
              onChange={(next) => setWhen(first.field, next, answer)}
            />
            {operator !== "answered" && (
              <ChoiceSelect
                label={t("builder.panel.show.answer", "Answer")}
                value={answer}
                disabled={readOnly}
                options={answers}
                onChange={(next) => setWhen(first.field, operator, next)}
              />
            )}
          </div>
        )}
        {more.length > 0 && (
          <p className="text-xs text-muted-foreground">
            {t("builder.suggest.more", "It also depends on more answers ({count}), set up from a file.", { count: more.length })}
          </p>
        )}
      </div>
    )
  }

  return (
    <div className="space-y-4" data-testid="suggestions-panel">
      <p className="text-sm text-muted-foreground">
        {t(
          "builder.suggest.intro",
          "Used in the guided way (beta). A suggestion is filled in and marked, and the person can change it. A quick answer is only put in when they tap it."
        )}
      </p>
      <div className="flex items-center gap-3">
        <Switch
          id="q-own-answer"
          checked={set.own_answer === true}
          disabled={readOnly}
          onCheckedChange={(on) => {
            const rest = { ...set }
            delete rest.own_answer
            onChange(on ? { ...rest, own_answer: true } : rest)
          }}
        />
        <label htmlFor="q-own-answer" className="text-sm font-medium">
          {t("builder.suggest.own", "The person must answer this themselves")}
        </label>
      </div>

      {set.own_answer !== true && (
        <>
          {suggest.map((rule, at) => (
            <Item
              key={at}
              title={t("builder.suggest.number", "Suggestion {number}", { number: at + 1 })}
              removeLabel={t("builder.suggest.remove", "Remove this suggestion")}
              onRemove={readOnly ? undefined : () => onChange({ ...set, suggest: suggest.filter((_, i) => i !== at) })}
            >
              <ChoiceSelect
                label={t("builder.suggest.source", "Where the suggestion comes from")}
                value={sourceOf(rule)}
                disabled={readOnly}
                options={sources.map((source) => ({ value: source, label: sourceNames[source] }))}
                onChange={(source) => setRule(at, started(source as SuggestionSource, rule.when))}
              />
              {sourceOf(rule) === "value" && valueInput(rule, at)}
              {rule.date !== undefined && dateInputs(`q-suggest-${at}`, rule.date, (date) => setRule(at, { ...rule, date }))}
              {rule.account !== undefined && (
                <ChoiceSelect
                  label={t("builder.suggest.detail", "Detail")}
                  value={rule.account}
                  disabled={readOnly}
                  options={[
                    { value: "profile.display_name", label: t("builder.suggest.detail.name", "Name") },
                    { value: "profile.email", label: t("builder.suggest.detail.email", "Email") },
                    { value: "profile.ou", label: t("builder.suggest.detail.unit", "Department") },
                    { value: "profile.ou_id", label: t("builder.suggest.detail.unitNumber", "Department number") },
                  ]}
                  onChange={(account) => setRule(at, { ...rule, account })}
                />
              )}
              {rule.answer !== undefined && (
                <ChoiceSelect
                  label={t("builder.suggest.sameAs", "Question to copy from")}
                  value={rule.answer}
                  disabled={readOnly}
                  options={copyable.map((one) => ({ value: one.field_key, label: nameOf(one) }))}
                  onChange={(answer) => setRule(at, { ...rule, answer })}
                />
              )}
              {whenInputs(rule, at)}
            </Item>
          ))}
          {suggest.length > 1 && (
            <p className="text-xs text-muted-foreground">{t("builder.suggest.first", "The first one that applies is used.")}</p>
          )}
          {!readOnly && suggest.length < RULES_MAX && (
            <Button variant="outline" onClick={() => onChange({ ...set, suggest: [...suggest, started(field.field_type === "date" ? "date" : "value")] })}>
              {t("builder.suggest.add", "Suggest an answer")}
            </Button>
          )}
          {hides.length > 0 && (
            <Alert variant="warning" data-testid="suggestion-hides">
              <AlertDescription>
                {t(
                  "builder.suggest.hides",
                  "If a suggestion here is left as it is, these required questions may never be asked: {questions}. Check that this is what you want.",
                  { questions: hides.map(nameOf).join(currentLanguage === "ar" ? "، " : ", ") }
                )}
              </AlertDescription>
            </Alert>
          )}

          {["text", "textarea", "date"].includes(field.field_type) && (
            <>
              {quick.map((one, at) => (
                <Item
                  key={at}
                  title={t("builder.quick.number", "Quick answer {number}", { number: at + 1 })}
                  removeLabel={t("builder.quick.remove", "Remove this quick answer")}
                  onRemove={readOnly ? undefined : () => onChange({ ...set, quick: quick.filter((_, i) => i !== at) })}
                >
                  {one.date !== undefined ? (
                    dateInputs(`q-quick-${at}`, one.date, (date) => setQuick(at, { date }))
                  ) : (
                    <BilingualField
                      id={`q-quick-${at}-text`}
                      label={t("builder.quick.text", "Text it puts in")}
                      description={t("builder.quick.blank", "Leave a blank with ___ for the person to fill in. The form can't be sent until they do.")}
                      value={asMap(one.text)}
                      onChange={(text) => setQuick(at, { text })}
                      disabled={readOnly}
                    />
                  )}
                  {/* A date's button names itself: "6 months". */}
                  {(one.date === undefined || one.label !== undefined) && (
                    <BilingualField
                      id={`q-quick-${at}-label`}
                      label={t("builder.quick.label", "Short name on the button (optional)")}
                      value={asMap(one.label)}
                      onChange={(label) => setQuick(at, { label })}
                      disabled={readOnly}
                    />
                  )}
                </Item>
              ))}
              {!readOnly && quick.length < QUICK_MAX && (
                <Button
                  variant="outline"
                  onClick={() =>
                    onChange({ ...set, quick: [...quick, field.field_type === "date" ? { date: { from: dates[0]?.field_key ?? "today" } } : { text: {} }] })
                  }
                >
                  {t("builder.quick.add", "Add a quick answer")}
                </Button>
              )}
            </>
          )}
        </>
      )}
    </div>
  )
}
