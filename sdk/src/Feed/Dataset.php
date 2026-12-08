<?php

declare(strict_types=1);

namespace Whity\Sdk\Feed;

/**
 * One row-level dataset a plugin adds to the workspace's data feed, the OData
 * v4 feed Power BI, Excel and other BI tools read (SDK 1.202, WHIT-1554,
 * design section 43 §4.4, register DF.4).
 *
 * Core does the OData: the address, feed keys, `$metadata`, `$select`,
 * parsing `$filter`, the signed paging cursor, limits and the wire format. The
 * dataset answers rows, never SQL: it runs its own query for the workspace in
 * the {@see Request}, with a literal `tenant_id` predicate, and binds every
 * value as a parameter.
 *
 * Every row has:
 * - `id`: a whole number, unique and stable: the key tools join and page on.
 * - `updated_at`: when it last changed, UTC (`Y-m-d H:i:s`). Incremental
 *   refresh asks for rows changed since its last run, so change it whenever
 *   any field of the row changes.
 * - `deleted`: true for a row that was deleted. Keep a deleted row's `id` and
 *   `updated_at` for 90 days, so a refresh sees the delete; its other fields
 *   may be null. Voided or archived rows are not deleted: show their status.
 * - a value for each of {@see fields()}, typed as {@see Field} says.
 *
 * Core checks what comes back: rows outside the request's conditions or
 * cursor are dropped, the rest ordered and cut to the page, and fields that
 * were not declared are left out. A dataset that throws answers the tool 503
 * and is logged; the rest of the feed carries on.
 */
interface Dataset
{
    /**
     * The entity set's name in PascalCase (`Rewards`). Core puts it under the
     * plugin's namespace (`loyalty_plus_Rewards`). Stable: tools address it.
     */
    public function name(): string;

    /** @return array{en: string, ar: string} */
    public function label(): array;

    /**
     * The permission that governs the same rows on their own screen: one of
     * the plugin's own permissions, or a core one such as `contacts:read`.
     * Core lists the dataset only to people who hold it now.
     */
    public function permission(): string;

    /**
     * The fields after `id`, in order. Not `id`, `updated_at` or `deleted`:
     * core adds those.
     *
     * @return list<Field>
     */
    public function fields(): array;

    /**
     * One page of rows, as the request says.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(Request $request): array;

    /** How many rows meet the request's conditions (its cursor and limit ignored). */
    public function count(Request $request): int;
}
