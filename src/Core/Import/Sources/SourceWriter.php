<?php

declare(strict_types=1);

namespace Whity\Core\Import\Sources;

use Whity\Core\Import\ImportUndo;

/**
 * What one kind of record does with the rows of a "Bring in from…" import
 * (WHIT-1585): contacts, deals, items, accounts or invoices.
 *
 * {@see plan()} works a row out and changes nothing. It answers `create`
 * with the record's `data`, `update` when the record is already in Whity
 * (found by email, SKU, number or name: the row is linked to it and fills
 * only what it lacks) or `skip` with a reason. `key` names what the row is
 * in Whity's own terms (an email, a SKU), so two rows of one file never
 * make the same record. `$memory` lasts one plan, for what earlier rows hold.
 *
 * {@see apply()} writes a planned row and answers the record's id and, for
 * an update, its values before and as written. {@see undo()} puts that back
 * where nobody changed it since.
 */
interface SourceWriter
{
    /** The `import_job_changes.entity_type`: `contact`, `crm.deal`, … */
    public function entityType(): string;

    /**
     * @param array<string, string> $cells target => the trimmed cell
     * @param array<string, mixed> $options the import's choices (`dates`, `country_code`, `tax`), `external_id`: the row's number in the tool, and `bills`: whether the person may enter supplier bills
     * @param array<string, mixed> $memory
     * @return array{action: string, name: string, reason?: string, entity_id?: int, data?: array<string, mixed>, changes?: list<string>, key?: string, archived?: array{contact: array<string, mixed>, result: string}, bring_back?: bool}
     *         `archived`: an archived contact the row is about; `bring_back`: this update brings it back
     */
    public function plan(int $tenantId, SourceFile $file, array $cells, array $options, array &$memory): array;

    /** Whether the record a link points at is still there. */
    public function exists(int $tenantId, int $id): bool;

    /**
     * @param array<string, mixed> $row a planned `create` or `update`
     * @return array{entity_id: int, before: ?array<string, mixed>, written?: array<string, mixed>}
     */
    public function apply(int $tenantId, ?int $actor, SourceFile $file, array $row): array;

    /**
     * @param string $action `created`, `linked` or `restored` (an archived contact it brought back)
     * @param array<string, mixed>|null $before
     * @param array<mixed>|null $written the same fields as the import left them; null when it didn't say
     * @param ImportUndo $undo what every undo keeps to; tell it what stays
     * @throws SourceImportRejectedException when the record has moved on and can't be undone
     */
    public function undo(int $tenantId, string $action, int $entityId, ?array $before, ?array $written, ImportUndo $undo): void;
}
