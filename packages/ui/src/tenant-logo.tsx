import { initials } from "./avatar"
import { cn } from "./utils"

/**
 * The slot where a tenant's own brand appears (docs/design/components/TenantLogo):
 * an uploaded logo in a framed square, or the initials on the tenant's main
 * colour (one letter below 32px, two from 32px). Corners are 29% of the size.
 * `showName={false}` keeps only the mark and moves the name to its label.
 * `shape="wide"` shows a wide logo (a wordmark) unframed at `size` high and
 * up to four times as wide; it carries the name, so the name moves to its label.
 *
 * WHIT-1553: `darkSrc` is the logo for dark mode, shown in its place there
 * (the light one when absent). `height="sign-in"` or `"app"` sizes a wide logo
 * by the size tokens `--logo-wide-h-sign-in` and `--logo-wide-h`, which follow
 * the workspace's logo size, instead of `size` in pixels.
 */
function TenantLogo({
  name,
  src,
  darkSrc,
  size = 24,
  height,
  showName = true,
  shape = "square",
  className,
}: {
  name: string
  src?: string | null
  darkSrc?: string | null
  size?: number
  height?: "app" | "sign-in"
  showName?: boolean
  shape?: "square" | "wide"
  className?: string
}) {
  // 29% of its size, and squarer or rounder with the theme's controls; never so round that it cuts a logo.
  const radius = `min(calc(var(--shape-radius-control, 10px) * ${Math.round(size * 0.29) / 10}), ${Math.round(size * 0.4)}px)`
  const dark = src && darkSrc && darkSrc !== src ? darkSrc : null
  // The light logo hides in dark mode only when there is a dark one to show.
  const lightClass = dark ? "dark:hidden" : undefined
  if (src && shape === "wide") {
    const tokenHeight =
      height === "sign-in"
        ? "h-(--logo-wide-h-sign-in) max-w-[calc(var(--logo-wide-h-sign-in)*5)]"
        : height === "app"
          ? "h-(--logo-wide-h) max-w-[calc(var(--logo-wide-h)*4)]"
          : undefined
    const style = tokenHeight ? undefined : { height: size, maxWidth: size * 4 }
    return (
      <span data-slot="tenant-logo" data-shape="wide" role="img" aria-label={name} className={cn("inline-flex min-w-0 items-center", className)}>
        <img src={src} alt="" className={cn("block w-auto object-contain", tokenHeight, lightClass)} style={style} />
        {dark && <img src={dark} alt="" data-logo-dark="" className={cn("hidden w-auto object-contain dark:block", tokenHeight)} style={style} />}
      </span>
    )
  }
  return (
    <span
      data-slot="tenant-logo"
      role={showName ? undefined : "img"}
      aria-label={showName ? undefined : name}
      className={cn("inline-flex min-w-0 items-center gap-2 text-sm font-semibold text-foreground", className)}
    >
      {src ? (
        <span
          className="grid shrink-0 place-items-center overflow-hidden bg-card shadow-[inset_0_0_0_1px_var(--border)]"
          style={{ width: size, height: size, borderRadius: radius }}
        >
          <img src={src} alt="" className={cn("size-full object-contain", lightClass)} />
          {dark && <img src={dark} alt="" data-logo-dark="" className="hidden size-full object-contain dark:block" />}
        </span>
      ) : (
        <span
          aria-hidden="true"
          className="grid shrink-0 place-items-center bg-primary leading-none font-semibold text-primary-foreground"
          style={{ width: size, height: size, borderRadius: radius, fontSize: Math.max(11, Math.round(size * 0.42)) }}
        >
          {initials(name).slice(0, size < 32 ? 1 : 2)}
        </span>
      )}
      {showName && <span className="min-w-0 truncate">{name}</span>}
    </span>
  )
}

export { TenantLogo }
