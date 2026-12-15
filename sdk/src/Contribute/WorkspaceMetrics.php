<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Metrics\Metric;

/**
 * Numbers a plugin offers for the workspace's KPIs (SDK 1.221, WHIT-1511,
 * design section 48 §4).
 *
 * ```php
 * public function getWorkspaceMetrics(): array
 * {
 *     return [new PointsGiven($this->pdo)];
 * }
 * ```
 *
 * Each {@see Metric} is in the list a manager chooses from when making a KPI,
 * in a workspace where the plugin is on, for a person who holds its
 * permission. Turning the plugin off keeps the values counted so far.
 *
 * Checked when the plugin loads: a metric with a bad key, unit, direction or
 * cadence, no words in English and Arabic, a permission that is neither the
 * plugin's own nor a core one, or a key used twice, is left out with a logged
 * reason, and the plugin keeps loading. Core counts in web requests and in the
 * queue worker: build metrics from {@see \Whity\app()} services, and read
 * nothing while loading.
 */
interface WorkspaceMetrics
{
    /** @return list<Metric> */
    public function getWorkspaceMetrics(): array;
}
