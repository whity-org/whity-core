"use client";

import { useEffect, useState } from "react";
import { NoAccess } from "@/components/no-access";
import { humanizeCode } from "@/lib/plain-words";
import { AdminHeader } from "@/components/admin/admin-header";
import { SetupChecks } from "@/components/admin/setup-checks";
import { StoppedJobs } from "@/components/admin/stopped-jobs";
import {
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
} from "@whity/ui/card";
import { api } from "@/lib/api/client";
import {
  IconUsers,
  IconUserShield,
  IconBuildingCommunity,
  IconLock,
  IconDatabase,
  IconServer,
  IconCpu,
  IconRocket,
} from "@tabler/icons-react";
import { Badge } from "@whity/ui/badge";

import { StatsChart } from "@/components/admin/stats-chart";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@whity/ui/tabs";
import { Alert, AlertTitle, AlertDescription, AlertAction } from "@whity/ui/alert";
import { Button } from "@whity/ui/button";
import { useTranslation } from "@whity/features/i18n";
import { useDateDisplay } from "@whity/features/datetime";

interface StatsData {
  totals: {
    users: number;
    tenants: number;
    roles: number;
    permissions: number;
  };
  breakdown: {
    users_per_role: Array<{ name: string; count: number }>;
  };
  growth: {
    users: Array<{ date: string; count: number }>;
    tenants: Array<{ date: string; count: number }>;
  };
  maintenance: {
    migrations_executed: number;
    migrations_total: number;
    pending_migrations: number;
  };
  database: {
    size: string;
    version: string;
  };
  system: {
    php_version: string;
    memory_usage: string;
    peak_memory: string;
    os: string;
    server: string;
  };
}

/**
 * What this deployment is running, from `GET /api/v1/platform/version`.
 *
 * `php_version` is declared because the endpoint sends it, but it is NOT read
 * here: the System card already shows a PHP version, sourced from
 * `/api/v1/admin/stats`, which every viewer of this page can read. Switching
 * that row to this narrower source would make it disappear for people who see
 * it today — a regression dressed as a consolidation.
 */
interface PlatformVersion {
  core_version: string;
  sdk_version: string;
  php_version: string;
}

/**
 * The document renderer's state, from `GET /api/v1/platform/renderer`
 * (WHIT-1001). Same gate and same silent-on-failure story as the versions.
 * `message` and `fix` are the server's own sentences: the fix names env
 * variables and image tags, which are the operator's words for it.
 */
interface PlatformRenderer {
  state:
    | "ready"
    | "not_configured"
    | "secret_missing"
    | "unreachable"
    | "secret_mismatch"
    | "version_mismatch";
  ready: boolean;
  app_version: string;
  render_version: string | null;
  message: string;
  fix: string;
  switched_on: boolean;
  printing: boolean;
}

/**
 * The latest-release verdict, from `GET /api/v1/platform/version/latest`
 * (WHIT-587). Same gate as the versions above. `check_failed` arrives as a
 * 200: the server could not tell, which must never read as "up to date".
 */
interface LatestRelease {
  status: "up_to_date" | "update_available" | "ahead" | "no_releases" | "check_failed";
  update_available: boolean;
  repository: string;
  current_version: string;
  latest_version: string | null;
  release_url: string | null;
  published_at: string | null;
  failure_reason: string | null;
  detail: string | null;
}

/**
 * What the Latest release card shows: nothing yet (or refused), the verdict,
 * or "could not check" for a request that failed for any other reason.
 */
type LatestReleaseState =
  | { kind: "hidden" }
  | { kind: "loaded"; release: LatestRelease }
  | { kind: "failed" };

// The stats query aggregates several COUNT/GROUP BY queries server-side with
// no request-level timeout of its own (see AdminApiHandler::stats()) — if the
// backend is unhealthy (DB lock contention, connection exhaustion during a
// crash-loop recovery, etc.) the fetch can otherwise hang indefinitely and
// this page would show its loading skeletons forever with no way out. Bound
// it client-side so a stuck backend degrades to a retryable error instead.
const STATS_FETCH_TIMEOUT_MS = 15_000;

// The version endpoint reads local constants only — no database, no network
// call to a release stream (that is the separate /latest route) — so it is
// expected to answer immediately. The bound exists so a wedged backend leaves
// no request dangling behind an unmounted page, not because a slow answer is
// anticipated.
const PLATFORM_FETCH_TIMEOUT_MS = 10_000;

// The latest-release check DOES call out to the release stream from the
// server, so it gets a longer bound than the local version snapshot.
const LATEST_RELEASE_FETCH_TIMEOUT_MS = 15_000;

export default function AdminStats() {
  const t = useTranslation("admin");
  const dates = useDateDisplay();

  /**
   * The first and last labels under a growth chart, or undefined for no axis.
   *
   * #1068: the chart component is a published registry item and cannot reach
   * either the reader's language or this tenant's preference, so the formatting
   * happens here and the strip simply does not render when dates are hidden.
   * A trend still reads as a trend without a scale under it.
   */
  const axisLabelsFor = (
    points: { date: string }[]
  ): { start: string; end: string } | undefined => {
    if (points.length === 0) return undefined;
    const start = dates.date(points[0].date);
    const end = dates.date(points[points.length - 1].date);

    return start === null || end === null ? undefined : { start, end };
  };

  const [stats, setStats] = useState<StatsData | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(false);
  // The request was refused: no access, which is not the same as a failed or slow one.
  const [denied, setDenied] = useState(false);
  const [retryKey, setRetryKey] = useState(0);
  // Null means "not shown", and it is reached by every failure path — a 403, a
  // timeout, a network error, a malformed body. See the effect below for why
  // that collapse is deliberate rather than lazy.
  const [platform, setPlatform] = useState<PlatformVersion | null>(null);
  const [renderer, setRenderer] = useState<PlatformRenderer | null>(null);
  const [latestRelease, setLatestRelease] = useState<LatestReleaseState>({ kind: "hidden" });

  useEffect(() => {
    let cancelled = false;
    const controller = new AbortController();
    // Plain setTimeout+abort rather than AbortSignal.timeout(), which is
    // unsupported in the jsdom test environment this page is exercised under.
    const hangGuard = setTimeout(() => controller.abort(), STATS_FETCH_TIMEOUT_MS);

    async function fetchStats() {
      setLoading(true);
      setError(false);
      try {
        const { data, response } = await api.GET("/api/v1/admin/stats", {
          signal: controller.signal,
        });
        if (cancelled) return;
        if (response.ok) {
          if (!cancelled) setStats((data as unknown as { stats: StatsData }).stats);
        } else if (response.status === 403) {
          setDenied(true);
        } else {
          setError(true);
        }
      } catch (err) {
        console.error("Failed to fetch stats:", err);
        if (!cancelled) setError(true);
      } finally {
        clearTimeout(hangGuard);
        if (!cancelled) setLoading(false);
      }
    }

    fetchStats();
    return () => {
      cancelled = true;
      clearTimeout(hangGuard);
      controller.abort();
    };
  }, [retryKey]);

  /**
   * Platform versions — a SEPARATE request, and a separate failure story.
   *
   * WHY NOT FOLDED INTO THE STATS FETCH. The two answer to different gates.
   * This page's data needs the `admin` role; `GET /api/v1/platform/version`
   * needs `settings:manage` AND the system tenant, because it describes the
   * whole DEPLOYMENT rather than a tenant's slice of it. Merging them would
   * have forced one of the two to move: either the dashboard narrows to the
   * operator gate, or deployment state widens to every tenant admin. Two
   * requests keep both gates exactly where their owners put them.
   *
   * WHY EVERY FAILURE IS SILENCE. A 403 here is the endpoint working
   * correctly, and it is the EXPECTED outcome for a tenant admin on a shared
   * install — not an incident. So there is no alert, no toast, and
   * deliberately no `console.error`: a dashboard that logs an error on every
   * ordinary render teaches people that the console is noise, which costs more
   * than the diagnostic is worth. Timeouts and network errors collapse to the
   * same absence, because the distinction has no action attached to it — a
   * version readout is context, not the thing this page exists to show, and
   * the page already has one honest error surface for the data that is.
   *
   * WHAT THE VIEWER SEES. The System card renders without the two version
   * rows and is otherwise complete. Nothing is greyed out, nothing says
   * "unavailable", nothing hints at a permission they do not have.
   */
  useEffect(() => {
    let cancelled = false;
    const controller = new AbortController();
    const hangGuard = setTimeout(() => controller.abort(), PLATFORM_FETCH_TIMEOUT_MS);

    async function fetchPlatformVersion() {
      try {
        const { data, response } = await api.GET("/api/v1/platform/version", {
          signal: controller.signal,
        });
        if (cancelled || !response.ok) return;
        if (!cancelled) setPlatform(data as unknown as PlatformVersion);
      } catch {
        // Intentionally empty: absence IS the degraded rendering.
      } finally {
        clearTimeout(hangGuard);
      }
    }

    // The renderer line (WHIT-1001): same gate, same silence on refusal.
    async function fetchRenderer() {
      try {
        const { data: body, response } = await api.GET("/api/v1/platform/renderer", {
          signal: controller.signal,
        });
        if (cancelled || !response.ok) return;
        const data = (body ?? null) as Partial<PlatformRenderer> | null;
        // Shown only when it is the answer this line expects.
        if (!cancelled && data && typeof data.state === 'string' && typeof data.ready === 'boolean') {
          setRenderer(data as PlatformRenderer);
        }
      } catch {
        // Intentionally empty, as above.
      }
    }

    fetchPlatformVersion();
    fetchRenderer();
    return () => {
      cancelled = true;
      clearTimeout(hangGuard);
      controller.abort();
    };
  }, [retryKey]);

  /**
   * Latest release (WHIT-587) — its own request, because it waits on the
   * release stream and must not hold up the instant version readout above.
   *
   * A 403 is silence, exactly as for the versions: the card is for operators
   * and says nothing to anyone else. Every OTHER failure (timeout, network,
   * 5xx, an answer of the wrong shape) is shown as a short "could not check"
   * line inside the card, because for an operator "no card" would be
   * indistinguishable from "nothing to report".
   */
  useEffect(() => {
    let cancelled = false;
    const controller = new AbortController();
    const hangGuard = setTimeout(() => controller.abort(), LATEST_RELEASE_FETCH_TIMEOUT_MS);

    async function fetchLatestRelease() {
      setLatestRelease({ kind: "hidden" });
      try {
        const { data: body, response } = await api.GET("/api/v1/platform/version/latest", {
          signal: controller.signal,
        });
        if (cancelled) return;
        if (response.status === 401 || response.status === 403) return;
        const data = (response.ok ? body ?? null : null) as Partial<LatestRelease> | null;
        if (data && typeof data.status === "string" && typeof data.current_version === "string") {
          setLatestRelease({ kind: "loaded", release: data as LatestRelease });
        } else {
          setLatestRelease({ kind: "failed" });
        }
      } catch {
        if (!cancelled) setLatestRelease({ kind: "failed" });
      } finally {
        clearTimeout(hangGuard);
      }
    }

    fetchLatestRelease();
    return () => {
      cancelled = true;
      clearTimeout(hangGuard);
      controller.abort();
    };
  }, [retryKey]);

  const statCards = [
    {
      title: t("stats.card.users.title", "Total users"),
      value: stats?.totals.users ?? "--",
      description: t("stats.card.users.description", "Registered accounts"),
      icon: IconUsers,
      color: "text-primary",
    },
    {
      title: t("stats.card.roles.title", "Active roles"),
      value: stats?.totals.roles ?? "--",
      description: t("stats.card.roles.description", "Configured permissions"),
      icon: IconUserShield,
      color: "text-primary",
    },
    {
      title: t("stats.card.tenants.title", "Total tenants"),
      value: stats?.totals.tenants ?? "--",
      description: t("stats.card.tenants.description", "Organizations"),
      icon: IconBuildingCommunity,
      color: "text-primary",
    },
    {
      title: t("stats.card.permissions.title", "Permissions"),
      value: stats?.totals.permissions ?? "--",
      description: t("stats.card.permissions.description", "Available actions"),
      icon: IconLock,
      color: "text-primary",
    },
  ];

  if (denied) {
    return <NoAccess area={t("stats.access.area", "system statistics")} permission="admin" />;
  }

  return (
    <div className="space-y-8">
      {/* Header */}
      <AdminHeader
        title={t("stats.title", "System statistics")}
        description={t("stats.description", "Real-time overview of system-wide metrics")}
      />

      {error && (
        <Alert variant="destructive" data-testid="stats-fetch-error">
          <AlertTitle>{t("stats.error.title", "Couldn’t load system statistics")}</AlertTitle>
          <AlertDescription>
            {t(
              "stats.error.description",
              "The request failed or timed out. This page’s data comes from several " +
                "database queries with no bound of their own — a slow/unhealthy " +
                "backend can take a while to respond."
            )}
          </AlertDescription>
          <AlertAction>
            <Button size="xs" variant="outline" onClick={() => setRetryKey((k) => k + 1)}>
              {t("stats.error.retry", "Retry")}
            </Button>
          </AlertAction>
        </Alert>
      )}

      <SetupChecks />
      <StoppedJobs />

      {/* Stats Cards */}
      <div className="grid gap-6 md:grid-cols-2 lg:grid-cols-4">
        {statCards.map((stat, i) => (
          <Card key={i}>
            <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
              <CardTitle className="text-sm font-medium">
                {stat.title}
              </CardTitle>
              <stat.icon className={`h-4 w-4 ${stat.color}`} />
            </CardHeader>
            <CardContent>
              <div className="text-2xl font-semibold">
                {loading ? (
                  <div className="h-8 w-12 animate-pulse bg-muted rounded" />
                ) : (
                  stat.value
                )}
              </div>
              <p className="text-xs text-muted-foreground">
                {stat.description}
              </p>
            </CardContent>
          </Card>
        ))}
      </div>

      <div className="grid gap-6 md:grid-cols-2 lg:grid-cols-3">
        {/* Role Breakdown */}
        <Card className="lg:col-span-1">
          <CardHeader>
            <CardTitle>{t("stats.roles.title", "Users per role")}</CardTitle>
            <CardDescription>
              {t("stats.roles.description", "Distribution of users across system roles")}
            </CardDescription>
          </CardHeader>
          <CardContent>
            {loading ? (
              <div className="space-y-4">
                {[1, 2, 3].map((i) => (
                  <div
                    key={i}
                    className="h-4 w-full animate-pulse bg-muted rounded"
                  />
                ))}
              </div>
            ) : (
              <div className="space-y-4">
                {stats?.breakdown.users_per_role.map((role) => {
                  const percentage =
                    (stats.totals.users ?? 0) > 0
                      ? (role.count / stats.totals.users) * 100
                      : 0;
                  return (
                    <div key={role.name} className="space-y-1">
                      <div className="flex items-center justify-between text-sm">
                        <span className="font-medium capitalize">
                          {humanizeCode(role.name)}
                        </span>
                        <span className="text-muted-foreground">
                          {t("stats.roles.userCount", "{count} users", {
                            count: role.count,
                          })}
                        </span>
                      </div>
                      <div className="h-2 w-full bg-secondary rounded-full overflow-hidden">
                        <div
                          className="h-full bg-primary rounded-full"
                          style={{ width: `${percentage}%` }}
                        />
                      </div>
                    </div>
                  );
                })}
              </div>
            )}
          </CardContent>
        </Card>

        {/* Growth Charts */}
        <Card className="lg:col-span-2">
          <CardHeader>
            <CardTitle>{t("stats.growth.title", "Growth trends")}</CardTitle>
            <CardDescription>
              {t("stats.growth.description", "Last 7 days registration activity")}
            </CardDescription>
          </CardHeader>
          <CardContent>
            <Tabs defaultValue="users" className="w-full">
              <TabsList className="grid w-full grid-cols-2 mb-4">
                <TabsTrigger value="users">{t("stats.growth.tab.users", "Users")}</TabsTrigger>
                <TabsTrigger value="tenants">
                  {t("stats.growth.tab.tenants", "Tenants")}
                </TabsTrigger>
              </TabsList>
              <TabsContent value="users" className="h-[200px] mt-0">
                {loading ? (
                  <div className="h-full w-full animate-pulse bg-muted rounded" />
                ) : (
                  <StatsChart
                    data={stats?.growth.users ?? []}
                    tooltipLabel={(count, term) =>
                      t("stats.growth.tooltip", "{count} {term}", { count, term })
                    }
                    label={t("stats.growth.users.label", "new users")}
                    color="var(--primary)"
                    axisLabels={axisLabelsFor(stats?.growth.users ?? [])}
                  />
                )}
              </TabsContent>
              <TabsContent value="tenants" className="h-[200px] mt-0">
                {loading ? (
                  <div className="h-full w-full animate-pulse bg-muted rounded" />
                ) : (
                  <StatsChart
                    data={stats?.growth.tenants ?? []}
                    tooltipLabel={(count, term) =>
                      t("stats.growth.tooltip", "{count} {term}", { count, term })
                    }
                    label={t("stats.growth.tenants.label", "new tenants")}
                    color="var(--chart-2)"
                    axisLabels={axisLabelsFor(stats?.growth.tenants ?? [])}
                  />
                )}
              </TabsContent>
            </Tabs>
          </CardContent>
        </Card>
      </div>

      <div className="grid gap-6 md:grid-cols-2 xl:grid-cols-4">
        {/* Database Info */}
        <Card>
          <CardHeader className="flex flex-row items-center gap-4">
            <div className="p-2 bg-info/15 rounded-lg">
              <IconDatabase className="h-5 w-5 text-info" />
            </div>
            <div>
              <CardTitle>{t("stats.database.title", "Database")}</CardTitle>
              <CardDescription>{t("stats.database.subtitle", "PostgreSQL status")}</CardDescription>
            </div>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="flex justify-between items-center text-sm">
              <span className="text-muted-foreground">{t("stats.database.size", "Size")}</span>
              <span className="font-medium">
                {stats?.database.size ?? "--"}
              </span>
            </div>
            <div className="flex justify-between items-center text-sm">
              <span className="text-muted-foreground">{t("stats.database.version", "Version")}</span>
              <span className="font-medium truncate max-w-[150px]">
                {stats?.database.version ?? "--"}
              </span>
            </div>
            <div className="pt-2 border-t">
              <div className="flex justify-between items-center text-sm mb-1">
                <span className="text-muted-foreground">
                  {t("stats.database.migrations", "Migrations")}
                </span>
                <span className="text-xs">
                  {stats?.maintenance.migrations_executed} /{" "}
                  {stats?.maintenance.migrations_total}
                </span>
              </div>
              <div className="h-2 w-full bg-secondary rounded-full overflow-hidden">
                <div
                  className="h-full bg-primary rounded-full"
                  style={{
                    width: `${((stats?.maintenance.migrations_executed ?? 0) / (stats?.maintenance.migrations_total ?? 1)) * 100}%`,
                  }}
                />
              </div>
            </div>
          </CardContent>
        </Card>

        {/* System Resources */}
        <Card>
          <CardHeader className="flex flex-row items-center gap-4">
            <div className="p-2 bg-success/15 rounded-lg">
              <IconCpu className="h-5 w-5 text-success" />
            </div>
            <div>
              <CardTitle>{t("stats.system.title", "System")}</CardTitle>
              <CardDescription>{t("stats.system.subtitle", "Versions and resource usage")}</CardDescription>
            </div>
          </CardHeader>
          <CardContent className="space-y-4">
            {/*
              Rendered only once resolved, with no "--" placeholder and no
              skeleton. The two states that must not be confused are "still
              loading" and "you may not read this", and a placeholder makes them
              look identical until one of them vanishes. Appearing once on the
              permitted path is a better transition than collapsing once on the
              denied path: content arriving is expected, content disappearing
              reads as a fault. Versions are values, never translated — only the
              labels beside them are.
            */}
            {platform && (
              <>
                <div className="flex justify-between items-center text-sm">
                  <span className="text-muted-foreground">
                    {t("stats.system.coreVersion", "Core version")}
                  </span>
                  <span className="font-medium">{platform.core_version}</span>
                </div>
                <div className="flex justify-between items-center text-sm">
                  <span className="text-muted-foreground">
                    {t("stats.system.sdkVersion", "Plugin SDK")}
                  </span>
                  <span className="font-medium">{platform.sdk_version}</span>
                </div>
              </>
            )}
            {renderer && <RendererStatus renderer={renderer} />}
            <div className="flex justify-between items-center text-sm">
              <span className="text-muted-foreground">
                {t("stats.system.phpVersion", "PHP version")}
              </span>
              <span className="font-medium">
                {stats?.system.php_version ?? "--"}
              </span>
            </div>
            <div className="flex justify-between items-center text-sm">
              <span className="text-muted-foreground">
                {t("stats.system.memoryUsage", "Memory usage")}
              </span>
              <span className="font-medium">
                {stats?.system.memory_usage ?? "--"}
              </span>
            </div>
            <div className="flex justify-between items-center text-sm">
              <span className="text-muted-foreground">
                {t("stats.system.peakMemory", "Peak memory")}
              </span>
              <span className="font-medium">
                {stats?.system.peak_memory ?? "--"}
              </span>
            </div>
          </CardContent>
        </Card>

        {/* Environment Info */}
        <Card>
          <CardHeader className="flex flex-row items-center gap-4">
            <div className="p-2 bg-warning/15 rounded-lg">
              <IconServer className="h-5 w-5 text-warning" />
            </div>
            <div>
              <CardTitle>{t("stats.environment.title", "Environment")}</CardTitle>
              <CardDescription>
                {t("stats.environment.subtitle", "Server details")}
              </CardDescription>
            </div>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="flex justify-between items-center text-sm">
              <span className="text-muted-foreground">{t("stats.environment.os", "OS")}</span>
              <span className="font-medium">{stats?.system.os ?? "--"}</span>
            </div>
            <div className="flex justify-between items-center text-sm">
              <span className="text-muted-foreground">
                {t("stats.environment.server", "Server software")}
              </span>
              <span className="font-medium truncate max-w-[150px]">
                {stats?.system.server ?? "--"}
              </span>
            </div>
            <div className="flex justify-between items-center text-sm">
              <span className="text-muted-foreground">
                {t("stats.environment.timezone", "Timezone")}
              </span>
              <span className="font-medium">
                {/*
                  @date-display-ignore: this reads the browser's time ZONE NAME
                  ("Europe/Berlin"), which is a label for a place, not a date or
                  a time. Nothing here is formatted from an instant, so
                  `ui.hide_dates` has nothing to hide — and blanking it would
                  remove a diagnostic an operator uses to explain why two
                  machines disagree about what "today" is.
                */}
                {Intl.DateTimeFormat().resolvedOptions().timeZone}
              </span>
            </div>
          </CardContent>
        </Card>

        {/* Latest release (WHIT-587): absent for anyone the endpoint refuses */}
        {latestRelease.kind !== "hidden" && <LatestReleaseCard state={latestRelease} />}
      </div>
    </div>
  );
}

/** Only an http(s) page is offered as a link; anything else is not shown. */
function safeReleaseUrl(url: string | null): string | null {
  if (!url) return null;
  try {
    const parsed = new URL(url);
    return parsed.protocol === "https:" || parsed.protocol === "http:" ? parsed.toString() : null;
  } catch {
    return null;
  }
}

/**
 * The Latest release card (WHIT-587): the running version, the newest
 * published one, whether an update is available, and the release notes.
 * Versions are values and are never translated; only the labels are.
 */
function LatestReleaseCard({
  state,
}: {
  state: Exclude<LatestReleaseState, { kind: "hidden" }>;
}) {
  const t = useTranslation("admin");
  const release = state.kind === "loaded" ? state.release : null;
  const checkFailed = release === null || release.status === "check_failed";
  const releaseUrl = release && !checkFailed ? safeReleaseUrl(release.release_url) : null;

  const verdict = (() => {
    if (checkFailed) return null;
    switch (release.status) {
      case "update_available":
        return { variant: "warning" as const, label: t("stats.release.updateAvailable", "Update available") };
      case "up_to_date":
        return { variant: "success" as const, label: t("stats.release.upToDate", "Up to date") };
      case "ahead":
        return { variant: "info" as const, label: t("stats.release.ahead", "Newer than the latest release") };
      case "no_releases":
        return { variant: "outline" as const, label: t("stats.release.noReleases", "No releases yet") };
      default:
        return null;
    }
  })();

  return (
    <Card data-testid="latest-release">
      <CardHeader className="flex flex-row items-center gap-4">
        <div className="p-2 bg-primary/15 rounded-lg">
          <IconRocket className="h-5 w-5 text-primary" />
        </div>
        <div>
          <CardTitle>{t("stats.release.title", "Latest release")}</CardTitle>
          <CardDescription>
            {t("stats.release.subtitle", "Updates for this installation")}
          </CardDescription>
        </div>
      </CardHeader>
      <CardContent className="space-y-4">
        {release && (
          <div className="flex justify-between items-center text-sm">
            <span className="text-muted-foreground">
              {t("stats.release.running", "Running version")}
            </span>
            <span className="font-medium">{release.current_version}</span>
          </div>
        )}
        {checkFailed ? (
          <p className="text-sm text-muted-foreground" data-testid="latest-release-failed">
            {t(
              "stats.release.checkFailed",
              "Couldn’t check for a newer release right now. The rest of this page is not affected."
            )}
          </p>
        ) : (
          <>
            <div className="flex justify-between items-center text-sm">
              <span className="text-muted-foreground">
                {t("stats.release.latest", "Latest version")}
              </span>
              <span className="font-medium">{release.latest_version ?? "--"}</span>
            </div>
            {verdict && (
              <div className="flex justify-between items-center text-sm">
                <span className="text-muted-foreground">
                  {t("stats.release.status", "Status")}
                </span>
                <Badge variant={verdict.variant}>{verdict.label}</Badge>
              </div>
            )}
            {releaseUrl && (
              <a
                href={releaseUrl}
                target="_blank"
                rel="noopener noreferrer"
                className="inline-block text-sm text-link underline"
              >
                {t("stats.release.notes", "Release notes")}
              </a>
            )}
            {release.status === "update_available" && release.latest_version && (
              <UpdatePreflightSection target={release.latest_version} />
            )}
          </>
        )}
      </CardContent>
    </Card>
  );
}

/**
 * One plugin in the pre-flight, from `GET /api/v1/platform/version/preflight`
 * (WHIT-587). `cause` and `depends_on` say why as data, so the sentence is
 * written here in the reader's language rather than taken from the server.
 */
interface PreflightPlugin {
  name: string;
  version: string;
  core_constraint: string;
  currently_loaded: boolean;
  verdict: "quarantined" | "unaffected";
  cause: "core_constraint" | "unparseable" | "dependency" | null;
  depends_on: string | null;
  reason: string | null;
}

interface UpdatePreflight {
  status: "ready" | "no_target" | "not_an_upgrade";
  target_version?: string;
  deployment?: "image" | "source" | "unknown";
  plugins?: PreflightPlugin[];
  quarantine_count?: number;
}

/**
 * Before you update (WHIT-587): which plugins the new version would stop,
 * and what the update involves on this installation. Read-only: there is no
 * apply button, and this is what one would need in front of it.
 *
 * It asks for the version the card already shows, so the server does not
 * reach the release stream a second time. Anything but a usable answer
 * (refused, failed, the wrong shape) shows nothing: the card above already
 * says an update exists, and a guess here would be worse than silence.
 */
function UpdatePreflightSection({ target }: { target: string }) {
  const t = useTranslation("admin");
  const [preflight, setPreflight] = useState<UpdatePreflight | null>(null);

  useEffect(() => {
    let cancelled = false;
    const controller = new AbortController();
    const hangGuard = setTimeout(() => controller.abort(), PLATFORM_FETCH_TIMEOUT_MS);

    (async () => {
      try {
        const { data, response } = await api.GET("/api/v1/platform/version/preflight", {
          params: { query: { target } },
          signal: controller.signal,
        });
        if (cancelled || !response.ok) return;
        const body = (data ?? null) as UpdatePreflight | null;
        if (body && body.status === "ready" && Array.isArray(body.plugins)) {
          setPreflight(body);
        }
      } catch {
        // Silence, as the docblock says.
      } finally {
        clearTimeout(hangGuard);
      }
    })();

    return () => {
      cancelled = true;
      clearTimeout(hangGuard);
      controller.abort();
    };
  }, [target]);

  if (!preflight) return null;

  const stopping = (preflight.plugins ?? []).filter(
    (p) => p.currently_loaded && p.verdict === "quarantined"
  );

  const why = (p: PreflightPlugin): string => {
    switch (p.cause) {
      case "dependency":
        return t("stats.preflight.cause.dependency", "Needs {plugin}, which will also stop", {
          plugin: p.depends_on ?? "",
        });
      case "unparseable":
        return t("stats.preflight.cause.unparseable", "Its version requirement can’t be read");
      default:
        return t("stats.preflight.cause.core", "Works with core {constraint} only", {
          constraint: p.core_constraint,
        });
    }
  };

  const steps = (() => {
    switch (preflight.deployment) {
      case "image":
        return t(
          "stats.preflight.steps.image",
          "This installation runs the published images. The update backs up the database, pulls the new images and runs the migrations. The site is unavailable while it restarts."
        );
      case "source":
        return t(
          "stats.preflight.steps.source",
          "This installation runs from a source checkout. Back up the database, then check out the new version, run the migrations and rebuild the web app. The site is unavailable while the web app rebuilds, which takes a few minutes."
        );
      default:
        return t(
          "stats.preflight.steps.unknown",
          "Back up the database first, then follow the update guide for your installation."
        );
    }
  })();

  return (
    <div className="space-y-3 border-t pt-4" data-testid="update-preflight">
      <p className="text-sm font-medium">{t("stats.preflight.title", "Before you update")}</p>
      {stopping.length > 0 ? (
        <div className="space-y-2" data-testid="update-preflight-plugins">
          <p className="text-sm">
            {t(
              "stats.preflight.willStop",
              "Version {version} will stop these plugins from loading:",
              { version: preflight.target_version ?? target }
            )}
          </p>
          <ul className="space-y-1 text-sm">
            {stopping.map((p) => (
              <li key={p.name}>
                <span className="font-medium">{p.name}</span>
                <span className="text-muted-foreground"> · {why(p)}</span>
              </li>
            ))}
          </ul>
        </div>
      ) : (
        <p className="text-sm" data-testid="update-preflight-clear">
          {t("stats.preflight.noneStop", "No installed plugin will stop loading.")}
        </p>
      )}
      <p className="text-sm text-muted-foreground">
        {t(
          "stats.preflight.sdkNote",
          "Changes to the plugin toolkit can only be checked once the new version is installed."
        )}
      </p>
      <p className="text-sm text-muted-foreground">{steps}</p>
    </div>
  );
}

/**
 * One line for the document renderer (WHIT-1001): connected, switched off, or
 * what is wrong and the exact fix. Printing failed silently or with a bare
 * 503 before, and the fix was three separate settings an operator had to
 * know about.
 */
function RendererStatus({ renderer }: { renderer: PlatformRenderer }) {
  const t = useTranslation("admin");

  const label = renderer.printing
    ? t("stats.system.renderer.connected", "Connected")
    : !renderer.ready
      ? renderer.state === "version_mismatch"
        ? t("stats.system.renderer.versionMismatch", "Version mismatch")
        : renderer.state === "secret_mismatch"
          ? t("stats.system.renderer.secretMismatch", "Key mismatch")
          : renderer.state === "unreachable"
            ? t("stats.system.renderer.unreachable", "Not reachable")
            : t("stats.system.renderer.notSetUp", "Not set up")
      : t("stats.system.renderer.switchedOff", "Switched off");
  // The same as the server's own `message` and `fix`, in the reader's language.
  const notSetUp = t(
    "stats.system.renderer.notSetUpHelp",
    "Set RENDER_SERVICE_URL on this app, and the same RENDER_SHARED_SECRET of at least 32 characters on this app and the render service. Then restart both."
  );
  const help: Record<string, string> = {
    not_configured: notSetUp,
    secret_missing: notSetUp,
    unreachable: t(
      "stats.system.renderer.unreachableHelp",
      "Nothing answers at RENDER_SERVICE_URL. Start the render service (add render to COMPOSE_PROFILES), and check that this app can reach that address."
    ),
    version_mismatch: t(
      "stats.system.renderer.versionMismatchHelp",
      "This renderer does not print for this app's version, {version}, so printing is paused. Point RENDER_SERVICE_URL at a renderer that does: render:v{version} always does. To try another one before switching to it, run render:check --url=<its address> on this app.",
      { version: renderer.app_version }
    ),
    secret_mismatch: t(
      "stats.system.renderer.secretMismatchHelp",
      "The render service refused this app's secret. Set the same RENDER_SHARED_SECRET on both and restart both. If several apps share the renderer, check this app's entry in its RENDER_SHARED_SECRETS."
    ),
  };
  const tone = renderer.printing
    ? "text-success"
    : renderer.ready
      ? "text-muted-foreground"
      : "text-destructive";

  return (
    <div className="space-y-1 text-sm" data-testid="renderer-status">
      <div className="flex justify-between items-center">
        <span className="text-muted-foreground">
          {t("stats.system.renderer.title", "Document renderer")}
        </span>
        <span className={`font-medium ${tone}`}>
          {label}
          {renderer.render_version ? ` · ${renderer.render_version}` : ""}
        </span>
      </div>
      {!renderer.ready && (
        <p className="text-muted-foreground">
          {help[renderer.state] ?? `${renderer.message}. ${renderer.fix}`}
        </p>
      )}
      {renderer.ready && !renderer.switched_on && (
        <p className="text-muted-foreground">
          {t(
            "stats.system.renderer.switchedOffHint",
            "The renderer is ready, but printing is switched off. Turn on Render Enabled in Settings, Feature flags."
          )}
        </p>
      )}
    </div>
  );
}
