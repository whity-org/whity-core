import * as React from "react"
import {
  Area,
  AreaChart,
  Bar,
  BarChart,
  CartesianGrid,
  Cell,
  LabelList,
  Legend,
  Line,
  LineChart,
  Pie,
  PieChart,
  ReferenceLine,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from "recharts"

import { cn } from "./utils"

/**
 * Minimal `--chart-1..5`-token-wired chart primitive built on recharts.
 *
 * Colors are NEVER passed as hex/rgb: each series picks one of the five
 * semantic chart tokens (`--chart-1` .. `--chart-5`, defined in
 * `globals.css`) via `var(--chart-N)`, so the same series set re-themes with
 * the rest of the design system (including dark mode) with zero recharts
 * config changes.
 *
 * This is intentionally small — one shared primitive for both the plugin
 * Blocks DSL `chart` block type and (future) first-party chart call sites
 * (e.g. `StatsChart`) to build on, so a second, divergent recharts wrapper
 * never needs to exist.
 */

export type ChartColor = 1 | 2 | 3 | 4 | 5

export interface ChartSeries {
  /** Key into each row of `data`. */
  key: string
  /** Legend / tooltip label. */
  label: string
  /** One of the five semantic chart tokens. */
  color: ChartColor
}

export type ChartType = "bar" | "line" | "area" | "pie" | "bullet"

/** A horizontal target line on a bar, line or area chart (register 2.7c, proposed). */
export interface ChartReferenceLine {
  value: number
  label: string
}

export interface ChartProps extends React.ComponentProps<"div"> {
  type: ChartType
  data: Record<string, string | number>[]
  series: ChartSeries[]
  /** Category key for the x-axis; ignored for `type="pie"`. */
  xKey?: string
  /** Fixed render height in pixels (the width always fills the container). */
  height?: number
  /** Show the legend. Defaults to on; a single series rarely needs one. */
  legend?: boolean
  /** For `bar`: the index of the one bar whose value is printed above it (BarChart card). */
  highlight?: number
  /** Formats the highlighted value. */
  formatValue?: (value: number) => string
  /** Formats the values in the tooltip; as they are when left out. */
  formatTooltip?: (value: number) => string
  /** For `bar` and `area`: one mark per category, its series on top of each other (a period still running beside full ones). */
  stacked?: boolean
  /** For `bar`, `line` and `area`: up to three target lines (register 2.7c, proposed). */
  referenceLines?: ChartReferenceLine[]
  /** For `bullet`: the key of each row's target, drawn as a tick (register 2.7b, proposed). */
  targetKey?: string
  /** For `bullet`: the keys of each row's band thresholds, lowest first; drawn as neutral tints. */
  bandKeys?: string[]
  /** For `bullet`: the word for the target in the tooltip and row label. */
  targetLabel?: string
  /** For `pie`: draw a ring instead of a full disc. */
  donut?: boolean
}

/** The next round axis end at or above `value` (38.5 → 40, 5346 → 6000). */
function niceCeil(value: number): number {
  if (value <= 0) return 1
  const step = 10 ** Math.floor(Math.log10(value))
  const m = value / step
  return ([1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10].find((n) => m <= n) ?? 10) * step
}

function chartColorVar(color: ChartColor): string {
  return `var(--chart-${color})`
}

function ChartTooltipContent({
  active,
  payload,
  label,
  format,
}: {
  active?: boolean
  payload?: { name?: string; value?: string | number; color?: string }[]
  label?: string | number
  format?: (value: number) => string
}) {
  if (active !== true || !payload || payload.length === 0) return null
  return (
    <div className="rounded-lg border bg-popover px-3 py-2 text-xs text-popover-foreground shadow-sm">
      {label !== undefined && <div className="font-medium">{label}</div>}
      <div className="mt-1 space-y-0.5">
        {payload.map((entry, index) => (
          <div key={index} className="flex items-center gap-1.5">
            <span
              className="size-2 rounded-full"
              style={{ backgroundColor: entry.color }}
              aria-hidden
            />
            <span className="text-muted-foreground">{entry.name}</span>
            <span className="font-medium">{format !== undefined && entry.value !== undefined ? format(Number(entry.value)) : entry.value}</span>
          </div>
        ))}
      </div>
    </div>
  )
}

function Chart({
  type,
  data,
  series,
  xKey,
  height = 240,
  legend = true,
  highlight,
  formatValue = String,
  formatTooltip,
  stacked = false,
  referenceLines,
  targetKey,
  bandKeys,
  targetLabel = "Target",
  donut = false,
  className,
  ...props
}: ChartProps) {
  const targetLines = React.useMemo(
    () =>
      (referenceLines ?? []).map((line, index) => (
        <ReferenceLine
          key={`ref-${index}`}
          y={line.value}
          stroke="var(--muted-foreground)"
          strokeWidth={1}
          ifOverflow="extendDomain"
          label={{ value: line.label, position: "insideTopRight", className: "fill-muted-foreground text-xs" }}
        />
      )),
    [referenceLines]
  )
  const content = React.useMemo(() => {
    switch (type) {
      case "bar":
        return (
          <BarChart data={data}>
            <CartesianGrid vertical={false} stroke="var(--border)" />
            {xKey !== undefined && <XAxis dataKey={xKey} tickLine={false} axisLine={false} />}
            {/* Headroom above the tallest bar, so its printed value is not clipped. */}
            <YAxis tickLine={false} axisLine={false} domain={highlight !== undefined ? [0, (max: number) => niceCeil(max * 1.1)] : undefined} />
            <Tooltip content={<ChartTooltipContent format={formatTooltip} />} />
            {legend && <Legend />}
            {targetLines}
            {series.map((s, i) => (
              // At most 24px thick, rounded at the end and square on the baseline (BarChart card).
              <Bar key={s.key} dataKey={s.key} name={s.label} fill={chartColorVar(s.color)} radius={[4, 4, 0, 0]} maxBarSize={24} stackId={stacked ? "all" : undefined}>
                {i === 0 && highlight !== undefined && (
                  <LabelList
                    dataKey={s.key}
                    content={(p) => (p.index === highlight ? <text x={Number(p.x) + Number(p.width) / 2} y={Number(p.y) - 6} textAnchor="middle" className="fill-foreground text-xs font-semibold">{formatValue(Number(p.value))}</text> : null)}
                  />
                )}
              </Bar>
            ))}
          </BarChart>
        )
      case "line":
        return (
          <LineChart data={data}>
            <CartesianGrid vertical={false} stroke="var(--border)" />
            {xKey !== undefined && <XAxis dataKey={xKey} tickLine={false} axisLine={false} />}
            <YAxis tickLine={false} axisLine={false} />
            <Tooltip content={<ChartTooltipContent format={formatTooltip} />} />
            {legend && <Legend />}
            {targetLines}
            {series.map((s) => (
              <Line
                key={s.key}
                type="monotone"
                dataKey={s.key}
                name={s.label}
                stroke={chartColorVar(s.color)}
                strokeWidth={2}
                dot={false}
              />
            ))}
          </LineChart>
        )
      case "area":
        return (
          <AreaChart data={data}>
            <CartesianGrid vertical={false} stroke="var(--border)" />
            {xKey !== undefined && <XAxis dataKey={xKey} tickLine={false} axisLine={false} />}
            <YAxis tickLine={false} axisLine={false} />
            <Tooltip content={<ChartTooltipContent format={formatTooltip} />} />
            {legend && <Legend />}
            {targetLines}
            {series.map((s) => (
              <Area
                key={s.key}
                type="monotone"
                dataKey={s.key}
                name={s.label}
                stroke={chartColorVar(s.color)}
                fill={chartColorVar(s.color)}
                fillOpacity={0.2}
                stackId={stacked ? "all" : undefined}
              />
            ))}
          </AreaChart>
        )
      case "pie": {
        const first = series[0]
        if (first === undefined || xKey === undefined) return null
        return (
          <PieChart>
            <Tooltip content={<ChartTooltipContent format={formatTooltip} />} />
            {legend && <Legend />}
            <Pie data={data} dataKey={first.key} nameKey={xKey} label={!donut} innerRadius={donut ? "60%" : 0}>
              {data.map((_, index) => (
                <Cell
                  key={index}
                  // A ring of one series takes the palette in its fixed order, one colour per slice.
                  fill={chartColorVar(donut ? (((index % 5) + 1) as ChartColor) : (series[index % series.length]?.color ?? 1))}
                />
              ))}
            </Pie>
          </PieChart>
        )
      }
      case "bullet":
        // Drawn without recharts below: one row per item.
        return null
    }
  }, [type, data, series, xKey, legend, highlight, formatValue, formatTooltip, stacked, donut, targetLines])

  if (type === "bullet") {
    return (
      <BulletChart
        data={data}
        series={series}
        xKey={xKey}
        targetKey={targetKey}
        bandKeys={bandKeys}
        targetLabel={targetLabel}
        formatValue={formatTooltip ?? formatValue}
        className={className}
        {...props}
      />
    )
  }

  return (
    <div
      data-slot="chart"
      role="img"
      aria-label={series.map((s) => s.label).join(", ")}
      className={cn("w-full", className)}
      style={{ height }}
      {...props}
    >
      <ResponsiveContainer width="100%" height="100%">
        {content ?? <svg />}
      </ResponsiveContainer>
    </div>
  )
}

/** A number from a row, or null when it is missing or not a number. */
function numberAt(row: Record<string, string | number>, key: string | undefined): number | null {
  if (key === undefined) return null
  const raw = row[key]
  const value = typeof raw === "number" ? raw : Number(raw)
  return raw === undefined || raw === "" || !Number.isFinite(value) ? null : value
}

/** Band tints, darkest for the lowest band (register 2.7b, proposed): opacities of the muted foreground token. */
const BAND_OPACITY = [0.32, 0.2, 0.1] as const

/**
 * The bullet chart (register 2.7b, proposed): a value against its target and
 * bands, one horizontal row per item. The label follows the page direction;
 * the track and the number run left to right in both languages (2.1b). Every
 * row shares one scale so rows compare, and every row has a tooltip on hover
 * and keyboard focus.
 */
function BulletChart({
  data,
  series,
  xKey,
  targetKey,
  bandKeys = [],
  targetLabel,
  formatValue,
  className,
  ...props
}: Omit<React.ComponentProps<"div">, "children"> & {
  data: Record<string, string | number>[]
  series: ChartSeries[]
  xKey?: string
  targetKey?: string
  bandKeys?: string[]
  targetLabel: string
  formatValue: (value: number) => string
}) {
  const first = series[0]
  if (first === undefined) return null
  const rows = data.map((row) => ({
    label: xKey !== undefined ? String(row[xKey] ?? "") : "",
    value: numberAt(row, first.key),
    target: numberAt(row, targetKey),
    bands: bandKeys.map((k) => numberAt(row, k)),
  }))
  const max = niceCeil(
    Math.max(0, ...rows.flatMap((r) => [r.value ?? 0, r.target ?? 0, ...r.bands.map((b) => b ?? 0)]))
  )
  const pct = (v: number) => `${Math.min(100, Math.max(0, (v / max) * 100))}%`

  return (
    <div data-slot="chart" data-chart="bullet" role="list" aria-label={first.label} className={cn("w-full space-y-2", className)} {...props}>
      {rows.map((r, index) => {
        const words = [
          r.label,
          `${first.label} ${r.value !== null ? formatValue(r.value) : "–"}`,
          ...(r.target !== null ? [`${targetLabel} ${formatValue(r.target)}`] : []),
        ].join(" · ")
        let from = 0
        return (
          <div
            key={index}
            role="listitem"
            tabIndex={0}
            aria-label={words}
            className="group relative grid grid-cols-[minmax(0,8rem)_1fr_auto] items-center gap-3 rounded-sm outline-none focus-visible:ring-2 focus-visible:ring-ring"
          >
            <span className="truncate text-xs text-muted-foreground" dir="auto">{r.label}</span>
            <div dir="ltr" className="relative h-6 overflow-hidden rounded-sm bg-muted" aria-hidden>
              {r.bands.map((b, i) => {
                if (b === null) return null
                const start = from
                const end = Math.max(start, b)
                from = end
                return (
                  <div
                    key={i}
                    data-slot="bullet-band"
                    className="absolute inset-y-0"
                    style={{ insetInlineStart: pct(start), width: `calc(${pct(end)} - ${pct(start)})`, backgroundColor: "var(--muted-foreground)", opacity: BAND_OPACITY[i] ?? BAND_OPACITY[2] }}
                  />
                )
              })}
              {r.value !== null && (
                <div
                  data-slot="bullet-value"
                  className="absolute top-1/2 h-3 -translate-y-1/2"
                  style={{ insetInlineStart: 0, width: pct(r.value), backgroundColor: chartColorVar(first.color) }}
                />
              )}
              {r.target !== null && (
                <div
                  data-slot="bullet-target"
                  className="absolute inset-y-0 w-0.5 -translate-x-1/2 bg-foreground"
                  style={{ insetInlineStart: pct(r.target) }}
                />
              )}
            </div>
            <span dir="ltr" className="text-xs font-medium tabular-nums">{r.value !== null ? formatValue(r.value) : "–"}</span>
            {/* The tooltip every mark has (2.1), on hover and on keyboard focus. */}
            <div
              aria-hidden
              className="pointer-events-none absolute bottom-full z-10 mb-1 hidden rounded-lg border bg-popover px-3 py-2 text-xs text-popover-foreground shadow-sm group-hover:block group-focus-visible:block"
              style={{ insetInlineStart: "8rem" }}
            >
              <div className="font-medium" dir="auto">{r.label}</div>
              <div className="mt-1 flex items-center gap-1.5">
                <span className="size-2 rounded-full" style={{ backgroundColor: chartColorVar(first.color) }} aria-hidden />
                <span className="text-muted-foreground">{first.label}</span>
                <span className="font-medium" dir="ltr">{r.value !== null ? formatValue(r.value) : "–"}</span>
              </div>
              {r.target !== null && (
                <div className="mt-0.5 flex items-center gap-1.5">
                  <span className="h-2 w-0.5 bg-foreground" aria-hidden />
                  <span className="text-muted-foreground">{targetLabel}</span>
                  <span className="font-medium" dir="ltr">{formatValue(r.target)}</span>
                </div>
              )}
            </div>
          </div>
        )
      })}
    </div>
  )
}

export { Chart }
