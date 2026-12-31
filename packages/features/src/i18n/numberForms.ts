/**
 * Number forms: one translated string that changes with its number (#3481).
 *
 *     {days: one يوم واحد | two يومان | few # أيام | many # يومًا | other # يوم}
 *
 * English needs two words for a count and picks between two keys. Arabic needs
 * up to six and can't get them from keys written for English, so the TRANSLATION
 * carries them, in place of the plain `{days}`. `#` is the number as the caller
 * wrote it. The names are the ones `Intl.PluralRules` answers with; a missing one
 * reads `other`, which is the only one required.
 *
 * When the caller hands in no number, the hole reads its `other` form with the
 * plain `{days}` in it, which is what such a string was before it had forms. So
 * a caller that fills holes itself still finds one. The server does the same:
 * `Whity\Core\i18n\NumberForms`.
 */

/** A hole, plain (`{days}`) or with forms. The space after the colon keeps `{SEQ:4}` a pattern of its own. */
export const HOLE = /\{(\w+)(?:: ([^{}]*))?\}/g

const FORM = /^(zero|one|two|few|many|other)(?: |$)/

function readForms(text: string): Record<string, string> | null {
  const forms: Record<string, string> = {}
  for (const part of text.split('|')) {
    const form = part.trim()
    const name = FORM.exec(form)?.[1]
    if (name === undefined) return null
    forms[name] = form.slice(name.length + 1)
  }
  return forms.other === undefined ? null : forms
}

/** Which form a number takes. A number already written out (`1,234`) counts as itself. */
function ruleFor(value: string | number, language: string): string {
  const text = String(value).replace(/,/g, '').trim()
  const n = text === '' ? NaN : Number(text)
  if (Number.isNaN(n)) return 'other'
  try {
    return new Intl.PluralRules(language).select(n)
  } catch {
    return 'other'
  }
}

/** The text of one hole that has forms, or null when what is in it isn't forms. */
export function numberForm(name: string, text: string, value: string | number | undefined, language: string): string | null {
  const forms = readForms(text)
  if (forms === null) return null
  const form = value === undefined ? forms.other : (forms[ruleFor(value, language)] ?? forms.other)
  return form.split('#').join(value === undefined ? `{${name}}` : String(value))
}
