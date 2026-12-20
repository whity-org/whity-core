<?php

declare(strict_types=1);

namespace Whity\Sdk\Metrics;

use Whity\Sdk\PluginInterface;

/**
 * The workspace's own period calendars, for KPIs counted by term, semester or
 * fiscal year (SDK 1.224, #2863). A host service:
 *
 *     \Whity\app(PeriodCalendars::class)?->for($this)->sync('terms', ['en' => 'Terms', 'ar' => 'الفصول'], [
 *         new CalendarPeriod('2026_27_t1', ['en' => '2026/27 Term 1', 'ar' => 'الفصل الأول 2026/27'], '2026-09-01', '2026-12-20'),
 *     ]);
 *
 * People make calendars in the settings; a plugin with its own table of terms
 * keeps one in step with it here. A plugin's calendar is its own: its key goes
 * under the plugin's namespace (`terms` becomes `acme_school.terms`), people
 * can't change it in the settings, and no plugin reaches another's.
 *
 * The workspace is the one in context (a request, a job, a command run for a
 * workspace). Periods in one calendar never overlap. A KPI made with the
 * {@see Metric::PERIOD} cadence is counted for each period of its calendar;
 * a period removed later keeps the numbers already counted for its days.
 *
 * Absent (null from the container) on a host older than this SDK minor.
 */
interface PeriodCalendars
{
    /** The calendars of the calling plugin, in the workspace in context. */
    public function for(PluginInterface $plugin): PluginPeriodCalendars;
}
