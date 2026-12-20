<?php

declare(strict_types=1);

namespace Whity\Sdk\Metrics;

/**
 * A {@see Metric} that can be counted for an organisational unit and every
 * unit beneath it (SDK 1.224, #2863): a faculty with its departments, a
 * region with its branches.
 *
 * Optional, so that metrics written for SDK 1.221 keep working unchanged: a
 * metric that doesn't implement it is never asked for a unit's tree.
 *
 * When {@see self::byOu()} is true, a KPI can be made for a unit, and
 * {@see MetricRequest::$ouId} names the unit chosen while
 * {@see MetricRequest::$ouIds} lists it with every unit beneath it, already
 * walked by core inside the workspace. Count what belongs to any of them;
 * `branchId` is then null. A KPI for the whole workspace still has both empty.
 */
interface CountsByOu extends Metric
{
    /** Whether it can be counted for a unit and the units beneath it. */
    public function byOu(): bool;
}
