<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

/**
 * The Whity side of one record type a connector can sync (WHIT-1583,
 * docs/design/46-connector-framework.md §5). Core's own: a connector never
 * writes a core table, it hands fields to one of these.
 *
 * A record's `version` is its change mark (its `updated_at`), so the engine can
 * tell a change Whity made from one a connection made.
 *
 * Writes throw {@see RecordRefused} with a sentence for the sync log when the
 * fields can't be saved (a bad email, a missing name).
 */
interface WhityRecordType
{
    /** The SDK's name for it, as `SyncJob::CONTACT`. */
    public function key(): string;

    /** @return array{fields: array<string, mixed>, version: string}|null null when it is gone or archived */
    public function find(int $tenantId, int $id): ?array;

    /**
     * A record with the same value in the first of `$matchFields` that has one.
     *
     * @param array<string, mixed> $fields
     * @param list<string> $matchFields
     */
    public function match(int $tenantId, array $fields, array $matchFields): ?int;

    /**
     * @param array<string, mixed> $fields
     * @return array{id: int, version: string}
     */
    public function create(int $tenantId, array $fields, int $actor): array;

    /**
     * @param array<string, mixed> $fields only these change
     * @return string the version after the change
     */
    public function update(int $tenantId, int $id, array $fields, int $actor): string;

    /**
     * Records changed after `$cursor`, oldest change first. Each carries the
     * cursor that resumes right after it, so a run stopped half way (out of
     * calls) goes on from the last record sent.
     *
     * @return array{records: list<array{id: int, version: string, cursor: string, fields: array<string, mixed>}>, more: bool}
     */
    public function changedSince(int $tenantId, ?string $cursor, int $limit): array;

    /** How many there are, for the first-sync preview of an outgoing job. */
    public function count(int $tenantId): int;
}
