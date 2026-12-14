<?php

declare(strict_types=1);

namespace Whity\Sdk\Metrics;

/**
 * One number a plugin can count, for the workspace's KPIs (SDK 1.221,
 * WHIT-1511, design section 48 §4.1).
 *
 * A manager chooses the metric when making a KPI. Core keeps the values, the
 * targets and the history, counts each night after the workspace's day ends
 * and again when a person presses Count now, and decides who sees the number.
 * The metric only answers: how much was it in this period?
 *
 * It runs its own query for the workspace in the {@see MetricRequest}, with a
 * literal `tenant_id` predicate and every value bound, and returns a number,
 * never SQL. Build it on the query behind your own report, so that a KPI and
 * the report can never disagree.
 */
interface Metric
{
    public const UP = 'up';
    public const DOWN = 'down';

    public const WEEK = 'week';
    public const MONTH = 'month';
    public const QUARTER = 'quarter';

    /** Lowercase letters, digits and underscores (`points_given`), up to 60. Core puts it under the plugin's namespace. Stable: KPIs refer to it. */
    public function key(): string;

    /** @return array{en: string, ar: string} */
    public function label(): array;

    /**
     * One sentence on what is counted, shown when choosing.
     *
     * @return array{en: string, ar: string}
     */
    public function description(): array;

    /** {@see MetricValue::MONEY}, {@see MetricValue::PERCENT} or {@see MetricValue::NUMBER}. */
    public function unit(): string;

    /** {@see self::UP} when more is better, {@see self::DOWN} when less is. */
    public function direction(): string;

    /**
     * The permission that governs the same data on its own screen: one of the
     * plugin's, or a core one such as `invoices:read`. A person without it
     * sees the KPI's name and verdict and never its number.
     */
    public function permission(): string;

    /** @return list<string> of {@see self::WEEK}, {@see self::MONTH}, {@see self::QUARTER} */
    public function cadences(): array;

    /** Whether it can be counted for one branch; when false, `branchId` is always null. */
    public function byBranch(): bool;

    /**
     * Whether a period that is over can still be counted. False for what is
     * only known now, such as the value of open deals: core then asks only
     * for the running period, up to the night it ends.
     */
    public function countsPast(): bool;

    /**
     * The number for the period, or null when there is nothing to count (a
     * rate with no cases). Throw when it can't be counted right now: the last
     * value stays, with its date, and core tries again the next night.
     */
    public function value(MetricRequest $request): ?MetricValue;
}
