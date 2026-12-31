import { cn } from "./utils"

/**
 * A row of headline numbers (docs/design/components/TplReports, TplImport;
 * `.wk-kpis`, `.wk-kpi` in bundle.css), for Reports, Import and Bank. Values
 * are mono and stay left to right; money comes already formatted in normal
 * units with the currency's decimals ("$31,880.00").
 */

export interface KpiItem {
  label: string
  value: string
  /** The comparison or what the number means ("+12% on September", "At cost"). */
  note?: string
  /** Colours the note: good green, bad red. Never the only signal: the note says it. */
  tone?: "good" | "bad"
}

function KpiStrip({ items, className }: { items: KpiItem[]; className?: string }) {
  return (
    <dl
      data-slot="kpi-strip"
      className={cn("m-0 grid grid-cols-[repeat(auto-fit,minmax(180px,1fr))] gap-3 in-data-[slot=tabs-card]:gap-0", className)}
    >
      {items.map((item) => (
        <div key={item.label} data-slot="kpi" className="grid gap-1 rounded-card border border-border bg-card px-4 py-3.5 in-data-[slot=tabs-card]:rounded-none in-data-[slot=tabs-card]:border-0">
          <dt data-slot="kpi-label" className="text-xs text-muted-foreground">{item.label}</dt>
          {/* SDK 1.257: a skin's ring holds three characters (100); longer ones (1,250 or 84.8%) make it a pill. */}
          <dd
            data-slot="kpi-value"
            data-long={item.value.length > 3 || undefined}
            className="m-0 font-mono text-[1.375rem] font-medium tabular-nums"
          >
            <bdi dir="ltr">{item.value}</bdi>
          </dd>
          {item.note && (
            <dd
              data-slot="kpi-note"
              className={cn(
                "m-0 text-xs",
                item.tone === "good" ? "text-success-text" : item.tone === "bad" ? "text-destructive" : "text-muted-foreground"
              )}
            >
              {item.note}
            </dd>
          )}
        </div>
      ))}
    </dl>
  )
}

export { KpiStrip }
