<?php

declare(strict_types=1);

namespace Whity\Sdk\Proposals;

/**
 * Proposals, for a plugin (SDK 1.187, WHIT-1479, design section 44 §5, §10):
 * draft one from the option catalog, pick options, read what it costs and
 * send it. Core works out every price; a plugin never sets one.
 *
 * A host service, resolved from the container:
 *
 *     $proposals = \Whity\app(\Whity\Sdk\Proposals\Proposals::class);
 *     $draft = $proposals?->createDraft($personId, ['template_id' => 3, 'contact_id' => 41], 'my-ref-1');
 *
 * THE WORKSPACE is the one the call runs in, never an argument. WRITES act as
 * a person of it who holds `proposals:write`. Texts are `{en, ar}` arrays;
 * money is in the proposal currency's smallest unit; time is whole minutes.
 * Refusals throw {@see ProposalsRejected}.
 *
 * Absent (null from the container) on a host older than 1.187.
 */
interface Proposals
{
    /**
     * Newest first: `id`, `number`, `title`, `status`, `contact_id`,
     * `deal_id`, `currency`, `total_minor`, `valid_until`, `phase_count`,
     * `accepted_count`.
     *
     * @param array<string, mixed> $filter `status`, `contact_id`, `deal_id`, `q` (title, number or customer)
     * @return array{data: list<array<string, mixed>>, total: int}
     * @throws ProposalsRejected
     */
    public function list(array $filter = [], int $limit = 50, int $offset = 0): array;

    /**
     * One proposal with its `items` (each with its option `version`, hours and
     * price), `contracts` (one per phase, with the quote it was sent as),
     * `totals`, `running_costs`, and for a draft `problems` (what stops it
     * from going out) and `outdated`. `setup` is the questions it was started
     * from with their answers, or null (since SDK 1.190).
     *
     * @return array<string, mixed>
     * @throws ProposalsRejected `not_found`
     */
    public function get(int $proposalId): array;

    /**
     * Starts a draft from a template, an earlier proposal or a catalog.
     *
     * @param array<string, mixed> $data one of `template_id`, `from_proposal_id` or `catalog_id`; `contact_id` or `deal_id`; `title`, `language` (en, ar, both), `valid_until`; with a `template_id`, `answers` to its questions (question key => the keys of the chosen answers; since SDK 1.190)
     * @param string|null $externalRef your own reference: the same one answers the same draft
     * @return array<string, mixed> the proposal
     * @throws ProposalsRejected
     */
    public function createDraft(int $actingProfileId, array $data, ?string $externalRef = null): array;

    /**
     * Picks options in a draft, with what they need.
     *
     * @param list<array<string, mixed>> $items each `option_id`, and `minutes` with an `adjust_reason` when not the usual hours
     * @return array<string, mixed> the proposal
     * @throws ProposalsRejected
     */
    public function addItems(int $actingProfileId, int $proposalId, array $items): array;

    /**
     * What a draft or a sent proposal costs: `built_alone_minor`,
     * `reuse_minor`, `credit_minor`, `build_minor`, `care_minor`,
     * `net_minor`, `tax_minor`, `total_minor` and `currency`.
     *
     * @return array<string, int|string>
     * @throws ProposalsRejected `not_found`
     */
    public function price(int $proposalId): array;

    /**
     * Sends a draft, as one quote per phase, with its PDF and an email to the
     * customer. Where the workspace approves its
     * quotes first, it goes on that route and `sent` is false. `conflict` when
     * provider prices are older than 90 days and `$confirmStale` is false.
     *
     * @return array{proposal: array<string, mixed>, sent: bool, link: ?string} the customer's link, answered once
     * @throws ProposalsRejected
     */
    public function send(int $actingProfileId, int $proposalId, bool $confirmStale = false): array;
}
