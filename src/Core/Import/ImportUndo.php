<?php

declare(strict_types=1);

namespace Whity\Core\Import;

use PDO;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Db\DbBool;
use Whity\Core\Tenant\Deletion\PurgeTables;

/**
 * What every import's undo keeps to, one of these for one undo:
 *
 * - a value goes back only where the record still holds what the import wrote;
 * - a contact the import made is archived, not deleted, once anything was
 *   added to it;
 * - what stays is counted and named ({@see kept()}), so the person who pressed
 *   Undo knows.
 *
 * An import keeps what it wrote in the change's extra under {@see WRITTEN}. One
 * that ran before it did so has none: then a value counts as changed when the
 * record was saved after the import.
 */
final class ImportUndo
{
    public const WRITTEN = 'written';
    private const MAX_NAMED = 200;

    private int $changed = 0;
    private int $archived = 0;

    /** @var list<array{name: string, result: string, reason: string}> */
    private array $named = [];

    /** @var list<int> */
    private array $archivedContacts = [];

    /** @var array<string, \PDOStatement> */
    private array $uses = [];

    public function __construct(
        private readonly PDO $db,
        private readonly int $tenantId,
        private readonly string $importedAt,
        /** Whether the person undoing may enter supplier bills. */
        public readonly bool $bills = false,
    ) {
    }

    /**
     * The values before that may go back, and remembers the record when one may not.
     *
     * @param string $name how a person knows the record
     * @param array<string, mixed> $before
     * @param array<mixed>|null $written what the import wrote, null when it isn't known
     * @param array<string, mixed> $now the same fields as the record has them; one that is gone is left out
     * @param bool $savedSince whether the record was saved after the import, for when `$written` isn't known
     * @return array<string, mixed>
     */
    public function restorable(string $name, array $before, ?array $written, array $now, bool $savedSince): array
    {
        $back = [];
        $stays = false;
        foreach ($before as $field => $value) {
            if (!array_key_exists($field, $now) || self::same($now[$field], $value)) {
                continue;
            }
            $wrote = $written !== null && array_key_exists($field, $written) ? [$written[$field]] : null;
            if ($wrote !== null && self::same($wrote[0], $value)) {
                continue; // the import left this one alone, so its undo does too
            }
            if ($wrote !== null ? self::same($wrote[0], $now[$field]) : !$savedSince) {
                $back[$field] = $value;
            } else {
                $stays = true;
            }
        }
        if ($stays) {
            $this->staysChanged($name);
        }

        return $back;
    }

    /** Remembers a record somebody changed since, which therefore stays. */
    public function staysChanged(string $name, string $reason = 'Changed after the import, so the newer values stay'): void
    {
        $this->changed++;
        $this->name($name, 'changed', $reason);
    }

    /** Whether a time the database wrote is later than the import. */
    public function since(?string $time): bool
    {
        return $time !== null && new \DateTimeImmutable($time) > new \DateTimeImmutable($this->importedAt);
    }

    /**
     * Whether a contact, or one of the workspace's own fields on it, was saved after the import.
     *
     * @param array<string, mixed> $contact the contact's row
     */
    public function contactSavedSince(array $contact): bool
    {
        if ($this->since((string) $contact['updated_at'])) {
            return true;
        }
        $stmt = $this->db->prepare(
            "SELECT 1 FROM custom_field_values WHERE tenant_id = :tenant_id AND record_type = 'contact' AND record_id = :id AND updated_at > :at LIMIT 1"
        );
        $stmt->execute([':tenant_id' => $this->tenantId, ':id' => (int) $contact['id'], ':at' => $this->importedAt]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Takes away a contact the import made: deleted when nothing was added to
     * it, archived when something was.
     *
     * @param array<string, mixed> $contact the contact's row
     * @return bool whether it is still there, archived
     */
    public function removeContact(ContactRepository $contacts, array $contact): bool
    {
        $id = (int) $contact['id'];
        if (!$this->contactSavedSince($contact) && !$this->isUsed('contacts', $id, 'contact_id')) {
            $contacts->delete($this->tenantId, $id);

            return false;
        }
        $this->archive($contacts, $contact);
        $this->archived++;
        $this->name((string) $contact['name'], 'archived', 'Something was added to it after the import, so it is archived, not deleted');

        return true;
    }

    /**
     * Archives a contact the import brought back, as it was before. It is
     * named when somebody saved it since.
     *
     * @param array<string, mixed> $contact the contact's row, as it was before this undo
     */
    public function archiveAgain(ContactRepository $contacts, array $contact): void
    {
        $this->archive($contacts, $contact);
        if ($this->contactSavedSince($contact)) {
            $this->archived++;
            $this->name((string) $contact['name'], 'archived', 'It was archived before the import, so it is archived again');
        }
    }

    /** @return list<int> the contacts this undo archived; one that somebody had archived already is not among them */
    public function archivedContacts(): array
    {
        return $this->archivedContacts;
    }

    /** @param array<string, mixed> $contact */
    private function archive(ContactRepository $contacts, array $contact): void
    {
        if ($contact['archived_at'] === null) {
            $contacts->setArchived($this->tenantId, (int) $contact['id'], true);
            $this->archivedContacts[] = (int) $contact['id'];
        }
    }

    /**
     * A contact's fields as an import compares them, the same on both engines.
     *
     * @param array<string, mixed> $row
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    public static function contactValues(array $row, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $row)) {
                continue;
            }
            $value = $row[$field];
            $out[$field] = match ($field) {
                'is_customer', 'is_supplier' => DbBool::of($value),
                'company_id' => $value === null ? null : (int) $value,
                default => (string) $value,
            };
        }

        return $out;
    }

    /**
     * What stays after the undo, or null when everything went back.
     *
     * @return array{changed: int, archived: int, rows: list<array{name: string, result: string, reason: string}>}|null
     */
    public function kept(): ?array
    {
        return $this->changed + $this->archived === 0 ? null : ['changed' => $this->changed, 'archived' => $this->archived, 'rows' => $this->named];
    }

    /**
     * Whether any row points at this one. The database itself says which
     * columns do, so a table added later counts too.
     *
     * @param string|null $named how columns that keep the number without a foreign key are called
     */
    public function isUsed(string $table, int $id, ?string $named = null): bool
    {
        if (!isset($this->uses[$table])) {
            $parts = [];
            foreach ((new PurgeTables($this->db))->pointingTo($table, $named) as [$from, $column]) {
                $parts[] = 'SELECT 1 FROM ' . PurgeTables::name($from) . ' WHERE tenant_id = :tenant_id AND ' . PurgeTables::name($column) . ' = :id';
            }
            if ($table === 'contacts') {
                $parts[] = "SELECT 1 FROM external_links WHERE tenant_id = :tenant_id AND record_type = 'contact' AND whity_id = :id";
                // The import may have added tags itself; only later ones count.
                $parts[] = "SELECT 1 FROM entity_tags WHERE tenant_id = :tenant_id AND entity_type = 'contact' AND entity_id = :id AND created_at > :at";
            }
            if ($parts === []) {
                return false;
            }
            $this->uses[$table] = $this->db->prepare(implode(' UNION ALL ', $parts) . ' LIMIT 1');
        }
        $uses = $this->uses[$table];
        $uses->execute([':tenant_id' => $this->tenantId, ':id' => $id] + ($table === 'contacts' ? [':at' => $this->importedAt] : []));
        $used = $uses->fetchColumn() !== false;
        $uses->closeCursor();

        return $used;
    }

    private function name(string $name, string $result, string $reason): void
    {
        if (count($this->named) < self::MAX_NAMED) {
            $this->named[] = ['name' => $name, 'result' => $result, 'reason' => $reason];
        }
    }

    private static function same(mixed $a, mixed $b): bool
    {
        return json_encode($a, JSON_THROW_ON_ERROR) === json_encode($b, JSON_THROW_ON_ERROR);
    }
}
