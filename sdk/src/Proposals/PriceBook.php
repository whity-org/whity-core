<?php

declare(strict_types=1);

namespace Whity\Sdk\Proposals;

/**
 * The provider price book, for a plugin (SDK 1.186, WHIT-1472, design
 * section 44 §9). Read only. Each entry carries where its price came from
 * (`source_url`, `checked_on`), whether it is `stale` (checked more than 90
 * days ago, or never) and whether the price is still missing
 * (`missing_price`: a person fills it in, never a guess).
 *
 * A host service, resolved from the container:
 *
 *     $book = \Whity\app(\Whity\Sdk\Proposals\PriceBook::class);
 *
 * THE WORKSPACE is the one the call runs in. Refusals throw
 * {@see ProposalsRejected}. Absent on a host older than 1.186.
 */
interface PriceBook
{
    /**
     * Entries ordered by provider and item.
     *
     * @param array<string, mixed> $filter `q` (provider or item), `stale` (true: only stale or missing)
     * @return list<array<string, mixed>>
     * @throws ProposalsRejected
     */
    public function entries(array $filter = []): array;

    /**
     * @return array<string, mixed>
     * @throws ProposalsRejected `not_found`
     */
    public function entry(int $entryId): array;
}
