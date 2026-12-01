<?php

declare(strict_types=1);

namespace Whity\Sdk\Crm;

/**
 * Deals in the sales pipeline, for a plugin (SDK 1.179, WHIT-1451, design
 * section 42 §11.1).
 *
 * A host service, resolved from the container:
 *
 *     $deals = \Whity\app(\Whity\Sdk\Crm\Deals::class);
 *     $deal = $deals?->create($profileId, ['title' => 'Wedding catering', 'value_minor' => 480000, 'contact_id' => $contactId]);
 *
 * THE WORKSPACE is the one the call runs in, never an argument.
 *
 * READS are not permission-checked: the plugin is trusted with the
 * workspace's deals. Show a person only what their own permissions allow.
 *
 * WRITES act as `$actingProfileId` and go through exactly what the routes
 * under `/api/crm/deals` do: the same validation, the same hooks
 * (`crm.deal.stage_changing`, `crm.deal.closing`) and events, and the person
 * must be in the workspace and hold `deals:write`. With the workspace's
 * "own deals only" switch on, a person without `deals:manage` changes only
 * deals they own.
 *
 * The fields of `create()` and `update()` are the API's `CrmDealRequest`:
 * `title`, `pipeline_id`, `stage_id`, `value_minor`, `currency`,
 * `probability`, `expected_close_on`, `owner_profile_id`, `contact_id`,
 * `company_id`, `people`, and, on create, `external_ref` (making the call
 * safe to repeat) and `source`.
 *
 * ERRORS. Anything a caller can fix throws {@see CrmRejected} with a stable
 * reason.
 *
 * Absent (null from the container) on a host older than 1.179.
 */
interface Deals
{
    /** The most `list()` returns at once. */
    public const MAX_LIMIT = 500;

    /**
     * @param array{pipeline_id?: int, stage_id?: int, status?: string, owner_profile_id?: int, contact_id?: int, company_id?: int, q?: string} $filter
     * @return list<Deal>
     * @throws CrmRejected
     */
    public function list(array $filter = [], int $limit = 50, int $offset = 0): array;

    /** @throws CrmRejected `not_found` */
    public function get(int $dealId): Deal;

    /**
     * @param array<string, mixed> $data
     * @throws CrmRejected
     */
    public function create(int $actingProfileId, array $data): Deal;

    /**
     * @param array<string, mixed> $changes
     * @throws CrmRejected
     */
    public function update(int $actingProfileId, int $dealId, array $changes): Deal;

    /** Moves an open deal to another open stage (of its pipeline, or of `$pipelineId`). @throws CrmRejected */
    public function move(int $actingProfileId, int $dealId, int $stageId, ?int $pipelineId = null): Deal;

    /** Marks an open deal won, with its final value when it changed. @throws CrmRejected */
    public function win(int $actingProfileId, int $dealId, ?int $valueMinor = null): Deal;

    /** Marks an open deal lost, with one of {@see Pipelines::lostReasons()}. @throws CrmRejected */
    public function lose(int $actingProfileId, int $dealId, int $lostReasonId, string $note = ''): Deal;

    /** Opens a won or lost deal again. @throws CrmRejected */
    public function reopen(int $actingProfileId, int $dealId): Deal;
}
