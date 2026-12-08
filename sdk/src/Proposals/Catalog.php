<?php

declare(strict_types=1);

namespace Whity\Sdk\Proposals;

/**
 * The proposal option catalog, for a plugin (SDK 1.186, WHIT-1472, design
 * section 44 §4). Read only: a plugin that prices its own work, shows a
 * catalog on a website or checks a proposal reads what the business offers.
 *
 * A host service, resolved from the container:
 *
 *     $catalog = \Whity\app(\Whity\Sdk\Proposals\Catalog::class);
 *     foreach ($catalog?->catalogs() ?? [] as $c) { ... }
 *
 * THE WORKSPACE is the one the call runs in, never an argument. Texts are
 * `{en, ar}` arrays. Minutes are whole minutes; money is in the catalog's
 * currency's smallest unit. Refusals throw {@see ProposalsRejected}.
 *
 * Absent (null from the container) on a host older than 1.186.
 */
interface Catalog
{
    /**
     * The workspace's catalogs: `id`, `name`, `names`, `currency`,
     * `round_to_minor`, `reuse_share_bp`, `credit_cap_bp`, `care_bp`,
     * `option_count`.
     *
     * @return list<array<string, mixed>>
     * @throws ProposalsRejected
     */
    public function catalogs(): array;

    /**
     * One catalog with `groups`, `options` (each with its `current`
     * published version, or null) and `templates`.
     *
     * @return array<string, mixed>
     * @throws ProposalsRejected `not_found`
     */
    public function catalog(int $catalogId): array;

    /**
     * One option version, published or not: `name(s)`, `summary`,
     * `includes`, `excludes`, `limits`, `pricing`, `default_minutes`,
     * `fixed_price_minor`, `feature_key`, `requires`, `replaces`, `costs`,
     * `published_at`.
     *
     * @return array<string, mixed>
     * @throws ProposalsRejected `not_found`
     */
    public function version(int $versionId): array;
}
