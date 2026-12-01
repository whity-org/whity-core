<?php

declare(strict_types=1);

namespace Whity\Sdk\Crm;

/**
 * Leads, for a plugin (SDK 1.181, WHIT-1457, design section 42 §5, §11.1). A
 * website-form or chat plugin captures the people who ask; a list import
 * adds many. Converting makes the contact, the company and the deal.
 *
 * A host service, resolved from the container:
 *
 *     $leads = \Whity\app(\Whity\Sdk\Crm\Leads::class);
 *     $lead = $leads?->capture($profileId, ['name' => 'Emad Nasser', 'email' => 'emad@example.com', 'interest' => 'Weekly pastries'], 'my-plugin', 'chat:812');
 *
 * THE WORKSPACE is the one the call runs in, never an argument. WRITES act as
 * `$actingProfileId` through exactly what `/api/crm/leads` does: the person
 * must be in the workspace and hold `leads:write` (and `deals:write` to
 * convert with a deal). `capture()` with an `$externalRef` is idempotent: the
 * same reference returns the lead it made before. Possible duplicates are
 * shown on the lead, never merged. Refusals throw {@see CrmRejected}.
 *
 * Absent (null from the container) on a host older than 1.181.
 */
interface Leads
{
    /**
     * @param array<string, mixed> $data `name` (needed), `company_name`, `email`, `mobile`, `phone`, `interest`, `estimated_value_minor`, `currency`, `owner_profile_id`
     * @param string $source a short key for where it came from (your plugin's name, `form`, `import`)
     * @param string|null $sourceRef what it came from (`chat:812`, a submission's id)
     * @throws CrmRejected
     */
    public function capture(int $actingProfileId, array $data, string $source, ?string $sourceRef = null, ?string $externalRef = null): Lead;

    /** @throws CrmRejected `not_found` */
    public function get(int $leadId): Lead;

    /**
     * Open leads (new and contacted), newest first, or those with `status`.
     *
     * @param array<string, mixed> $filter `status`, `source`, `owner_profile_id`, `q`
     * @return list<Lead>
     * @throws CrmRejected
     */
    public function list(array $filter = [], int $limit = 50, int $offset = 0): array;

    /**
     * Converts a lead: the person (`contact_id`, or a match by email or
     * mobile, or a new one), the company (`company_id`, or one by the lead's
     * company name, or a new one) and a deal unless `create_deal` is false.
     *
     * @param array<string, mixed> $choices `contact_id`, `company_id`, `create_deal`, `deal` (`title`, `pipeline_id`, `stage_id`, `value_minor`, `currency`, `expected_close_on`, `owner_profile_id`)
     * @return array{lead: Lead, contact_id: int, company_id: ?int, deal_id: ?int}
     * @throws CrmRejected `conflict` when it is already converted or not a fit, or a plugin refused
     */
    public function convert(int $actingProfileId, int $leadId, array $choices = []): array;

    /** Marks a lead not a fit, with a short reason. @throws CrmRejected */
    public function disqualify(int $actingProfileId, int $leadId, string $reason): Lead;
}
