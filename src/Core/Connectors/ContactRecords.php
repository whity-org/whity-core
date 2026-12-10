<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use PDO;
use Whity\Core\Contacts\ContactRejectedException;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Contacts\ContactService;
use Whity\Sdk\Connectors\SyncJob;

/**
 * Contacts, as connectors sync them (WHIT-1583). Writes go through the contacts
 * service as the connection's person, so they are checked and announced
 * (`contact.created`, `contact.updated`) as any other.
 *
 * The fields a connection can set are the contact's text fields and `kind`.
 * Company links, tags, owners and the workspace's own fields are left alone.
 */
final class ContactRecords implements WhityRecordType
{
    public const FIELDS = ['kind', 'name', 'contact_person', 'email', 'mobile', 'phone', 'tax_number', 'payment_terms', 'address', 'notes', 'job_title', 'website'];

    public function __construct(private readonly PDO $db, private readonly ContactService $contacts)
    {
    }

    public function key(): string
    {
        return SyncJob::CONTACT;
    }

    public function find(int $tenantId, int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM contacts WHERE tenant_id = :tid AND id = :id AND archived_at IS NULL');
        $stmt->execute([':tid' => $tenantId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? ['fields' => self::fields($row), 'version' => self::version($row)] : null;
    }

    public function match(int $tenantId, array $fields, array $matchFields): ?int
    {
        foreach ($matchFields as $field) {
            $value = $fields[$field] ?? null;
            if (!in_array($field, ['email', 'mobile', 'phone', 'tax_number'], true) || !is_string($value) || trim($value) === '') {
                continue;
            }
            $column = $field;
            $stmt = $this->db->prepare(
                "SELECT id FROM contacts WHERE tenant_id = :tid AND archived_at IS NULL AND LOWER({$column}) = LOWER(:value) ORDER BY id LIMIT 1"
            );
            $stmt->execute([':tid' => $tenantId, ':value' => trim($value)]);
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                return (int) $id;
            }
        }

        return null;
    }

    public function create(int $tenantId, array $fields, int $actor): array
    {
        try {
            $made = $this->contacts->create($tenantId, self::only($fields), $actor);
        } catch (ContactRejectedException $e) {
            throw new RecordRefused($e->getMessage(), 0, $e);
        }
        $id = (int) $made['id'];

        return ['id' => $id, 'version' => $this->find($tenantId, $id)['version'] ?? ''];
    }

    public function update(int $tenantId, int $id, array $fields, int $actor): string
    {
        try {
            $this->contacts->update($tenantId, $id, self::only($fields), null, $actor);
        } catch (ContactRejectedException $e) {
            throw new RecordRefused($e->getMessage(), 0, $e);
        }

        return $this->find($tenantId, $id)['version'] ?? '';
    }

    public function changedSince(int $tenantId, ?string $cursor, int $limit): array
    {
        [$at, $after] = self::cursor($cursor);
        $stmt = $this->db->prepare(
            'SELECT * FROM contacts WHERE tenant_id = :tid AND archived_at IS NULL AND (updated_at > :at OR (updated_at = :at2 AND id > :after))
              ORDER BY updated_at, id LIMIT ' . (max(1, $limit) + 1)
        );
        $stmt->execute([':tid' => $tenantId, ':at' => $at, ':at2' => $at, ':after' => $after]);
        $rows = array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, max(1, $limit));

        return [
            'records' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'version' => self::version($r),
                'cursor' => self::version($r) . '|' . (int) $r['id'],
                'fields' => self::fields($r),
            ], $rows),
            'more' => $more,
        ];
    }

    public function count(int $tenantId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM contacts WHERE tenant_id = :tid AND archived_at IS NULL');
        $stmt->execute([':tid' => $tenantId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function only(array $fields): array
    {
        return array_intersect_key($fields, array_flip(self::FIELDS));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function fields(array $row): array
    {
        $fields = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $row)) {
                $fields[$field] = (string) $row[$field];
            }
        }

        return $fields;
    }

    /** @param array<string, mixed> $row */
    private static function version(array $row): string
    {
        return substr((string) $row['updated_at'], 0, 26);
    }

    /** @return array{0: string, 1: int} */
    private static function cursor(?string $cursor): array
    {
        if ($cursor === null || !str_contains($cursor, '|')) {
            return ['1970-01-01 00:00:00', 0];
        }
        [$at, $id] = explode('|', $cursor, 2);

        return [$at, (int) $id];
    }
}
