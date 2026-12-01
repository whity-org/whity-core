<?php

declare(strict_types=1);

namespace Whity\Sdk\Crm;

/**
 * The pipeline's figures, for a plugin (SDK 1.182, WHIT-1459, design section
 * 42 §9, §11.1): what Sales › Reports shows, as plain arrays. A dashboard or
 * a weekly digest plugin reads them; nothing here writes.
 *
 * A host service, resolved from the container:
 *
 *     $reports = \Whity\app(\Whity\Sdk\Crm\PipelineReports::class);
 *     $stages = $reports?->byStage();
 *
 * THE WORKSPACE is the one the call runs in, never an argument. The figures
 * are everyone's unless `$ownerProfileId` names one person. Money is never
 * added across currencies: every amount is a list of lines, one per
 * currency, in the currency's smallest unit. Refusals throw
 * {@see CrmRejected} (`no_workspace`, `not_found`, `invalid`).
 *
 * Absent (null from the container) on a host older than 1.182.
 */
interface PipelineReports
{
    /** The periods {@see winRate()} accepts, in the workspace's time zone. */
    public const PERIODS = ['this_month', 'last_month', 'last_3_months', 'last_6_months', 'last_12_months'];

    /**
     * Open deals per stage of a pipeline (the default one without an id):
     * `rows` of `{key, label, count, probability, money: [{currency, count,
     * value_minor, weighted_minor}]}`, and `totals`.
     *
     * @return array<string, mixed>
     * @throws CrmRejected
     */
    public function byStage(?int $pipelineId = null, ?int $ownerProfileId = null): array;

    /**
     * Open deals by expected close month, this month and the five after:
     * `rows` of `{key: 'YYYY-MM', count, money: [{currency, count,
     * value_minor, weighted_minor, won_minor}]}`, `overdue` and `totals`.
     *
     * @return array<string, mixed>
     * @throws CrmRejected
     */
    public function forecast(?int $pipelineId = null, ?int $ownerProfileId = null): array;

    /**
     * Won against lost among deals closed in a period: `totals` and
     * `previous` (`{won, lost, rate, money}`), and `rows` by `$by` (`owner`,
     * `pipeline` or `source`).
     *
     * @return array<string, mixed>
     * @throws CrmRejected
     */
    public function winRate(string $period = 'this_month', string $by = 'owner', ?int $ownerProfileId = null): array;
}
