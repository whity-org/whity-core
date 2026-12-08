<?php

declare(strict_types=1);

namespace Whity\Sdk\Crm;

/**
 * Activities on deals and contacts, for a plugin (SDK 1.180, WHIT-1455,
 * design section 42 §8, §11.1). A WhatsApp plugin logs a conversation on the
 * customer's deal; a phone plugin logs a call.
 *
 * A host service, resolved from the container:
 *
 *     $activities = \Whity\app(\Whity\Sdk\Crm\Activities::class);
 *     $activities?->log($profileId, ['kind' => 'call', 'deal_id' => $dealId, 'subject' => 'Called about the tasting', 'outcome' => 'reached', 'direction' => 'out']);
 *
 * THE WORKSPACE is the one the call runs in, never an argument. WRITES act as
 * `$actingProfileId` through exactly what `POST /api/crm/activities` does:
 * the person must be in the workspace, hold `deals:write`, and see the deal.
 * A `due_at` makes a planned activity (a next step) for `assignee_profile_id`
 * (the acting person by default). Refusals throw {@see CrmRejected}.
 *
 * Absent (null from the container) on a host older than 1.180.
 */
interface Activities
{
    /**
     * Logs a done activity, or plans one when `due_at` is given.
     *
     * @param array<string, mixed> $data `kind`, `deal_id` and/or `contact_id`, `subject`, `body`, `outcome`, `direction`, `duration_minutes`, `occurred_at`, `due_at`, `assignee_profile_id`
     * @throws CrmRejected
     */
    public function log(int $actingProfileId, array $data): Activity;

    /** Marks a planned activity done, with its outcome. @throws CrmRejected */
    public function complete(int $actingProfileId, int $activityId, string $outcome = ''): Activity;

    /** @throws CrmRejected `not_found` */
    public function get(int $activityId): Activity;

    /**
     * A deal's activities, planned first (soonest due), then done (newest first).
     *
     * @return list<Activity>
     * @throws CrmRejected
     */
    public function forDeal(int $dealId): array;
}
