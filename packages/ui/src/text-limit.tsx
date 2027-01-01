import * as React from "react"

/**
 * A text the server keeps only up to a number of characters, in a screen that
 * saves by itself (WHIT-2315). Nothing typed is cut: the text stays in its field,
 * the field says what is wrong, and everything else goes on saving.
 */

/** Characters as the server counts them (`mb_strlen`): an emoji is one, where `.length` says two. */
function characterCount(text: string): number {
  let count = 0
  for (const _character of text) count += 1
  return count
}

/** How many characters have to go before the server keeps the text; 0 when it fits. */
function charactersOver(text: string, max: number): number {
  // `.length` is never the smaller of the two, so most texts need no counting.
  return text.length <= max ? 0 : Math.max(0, characterCount(text) - max)
}

/** What a field with a text that is too long says. */
export interface TextLimitWords {
  /** What is wrong, and the limit. Read out once, when it appears. */
  why: string
  /** How many characters have to go. Changes with every letter, so it isn't read out by itself. */
  over: string
}

/** Stands under the field. Give the field `aria-invalid` and `aria-describedby={id}`. */
function TextLimitNote({ id, words, className }: { id: string; words: TextLimitWords; className?: string }) {
  return (
    <p id={id} dir="auto" data-slot="text-limit" className={className ?? "m-0 text-sm text-error-text"}>
      <span role="alert">{words.why}</span> <span>{words.over}</span>
    </p>
  )
}

export { characterCount, charactersOver, TextLimitNote }
