"use client"

import * as React from "react"

/** The lines an inline element takes. Mixed scripts give several boxes on one line, so boxes are counted by height. */
export function countLines(boxes: Iterable<{ top: number; bottom: number }>): number {
  return linesOf(boxes).length
}

function linesOf<Box extends { top: number; bottom: number }>(boxes: Iterable<Box>): Box[][] {
  const lines: Box[][] = []
  let end = -Infinity
  for (const box of [...boxes].sort((a, b) => a.top - b.top)) {
    if (box.bottom <= box.top) continue
    if ((box.top + box.bottom) / 2 > end) {
      lines.push([])
      end = box.bottom
    }
    lines[lines.length - 1]?.push(box)
  }
  return lines
}

/**
 * The words of a page's title (SDK 1.257). A skin can put a highlighter on
 * them, which is for a few words: a title that takes more than two lines at
 * the width it has gets `data-long`, so it stands smaller and without one.
 * `page-title-end` stands on the last line's own baseline, whatever the font,
 * and `--title-line` is that line's width: a skin draws a line under it.
 */
export function PageTitle({ children }: { children?: React.ReactNode }) {
  const ref = React.useRef<HTMLSpanElement>(null)

  React.useEffect(() => {
    const title = ref.current
    const heading = title?.parentElement
    if (!title || !heading || typeof ResizeObserver === "undefined") return
    // Always measured at its full size: measured small it could fit, grow, and not fit again.
    const measure = () => {
      title.removeAttribute("data-long")
      title.toggleAttribute("data-long", countLines(title.getClientRects()) > 2)
      const last = linesOf(title.getClientRects()).at(-1) ?? []
      const width = Math.max(0, ...last.map((box) => box.right)) - Math.min(...last.map((box) => box.left))
      title.style.setProperty("--title-line", `${last.length ? Math.round(width) : 0}px`)
    }
    let width = -1
    const observer = new ResizeObserver(() => {
      if (heading.clientWidth === width) return
      width = heading.clientWidth
      measure()
    })
    observer.observe(heading)
    // A font that arrives later, such as the heavy one of a title, changes the lines and not the width.
    document.fonts?.addEventListener?.("loadingdone", measure)
    return () => {
      document.fonts?.removeEventListener?.("loadingdone", measure)
      observer.disconnect()
    }
  }, [children])

  return (
    <span ref={ref} data-slot="page-title">
      {children}
      <span aria-hidden="true" data-slot="page-title-end" className="relative inline-block size-0" />
    </span>
  )
}
