<?php

declare(strict_types=1);

namespace Whity\Sdk\Proposals;

/**
 * Estimated hours against logged ones, for a plugin (SDK 1.188, WHIT-1484,
 * design section 44 §8). Reads only: a person makes suggested hours an
 * option's default, on Calibration.
 *
 * A host service, resolved from the container:
 *
 *     $calibration = \Whity\app(\Whity\Sdk\Proposals\Calibration::class);
 *     foreach ($calibration?->options() ?? [] as $option) { … }
 *
 * THE WORKSPACE is the one the call runs in, never an argument. Names are
 * `{en, ar}` arrays; time is whole minutes; shares are basis points (2500 is
 * 25%). Refusals throw {@see ProposalsRejected}.
 *
 * Absent (null from the container) on a host older than 1.188.
 */
interface Calibration
{
    /**
     * The options with at least three finished items in the last twelve
     * months: `option_id`, `catalog_id`, `key`, `version_id`, `names`,
     * `default_minutes`, `finished_count`, `median_minutes`,
     * `lowest_minutes`, `highest_minutes`, `overrun_bp`, `suggested_minutes`
     * (null when the default holds) and the finished `items`.
     *
     * @return list<array<string, mixed>>
     * @throws ProposalsRejected
     */
    public function options(?int $catalogId = null): array;

    /**
     * One proposal's accepted options: `items` (each with `names`,
     * `time_code_id`, `estimated_minutes`, `logged_minutes`,
     * `difference_minutes`, `finished_at`, and `taskaat_task_ref`, its task in
     * Taskaat, since SDK 1.189), the two sums and `finished`.
     *
     * @return array<string, mixed>
     * @throws ProposalsRejected `not_found`
     */
    public function project(int $proposalId): array;
}
