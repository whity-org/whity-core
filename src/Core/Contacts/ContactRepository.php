<?php

declare(strict_types=1);

namespace Whity\Core\Contacts;

use PDO;
use Whity\Core\Connectors\SendingRecords;
use Whity\Core\Db\DbBool;

/**
 * Data access for `contacts` (WHIT-953, migration 261).
 *
 * TENANT-OWNED: every statement binds `tenant_id`, so an id from another
 * workspace finds nothing. Validation lives in {@see ContactService}; this
 * class only reads and writes rows.
 */
final class ContactRepository
{
    /** The text columns a caller may write, with their length limits. */
    public const TEXT_FIELDS = [
        'name' => 200,
        'contact_person' => 200,
        'email' => 320,
        'mobile' => 40,
        'phone' => 40,
        'tax_number' => 64,
        'payment_terms' => 200,
        'address' => 1000,
        'notes' => 4000,
        'job_title' => 150,
        'website' => 300,
    ];

    /** What a contact is (migration 375, design section 42 §4.3): a person or a company. */
    public const KINDS = ['person', 'company'];

    /** The keys an import or a lookup may match an existing contact on. */
    public const MATCH_KEYS = ['tax_number', 'mobile', 'email', 'name'];

    private const COLUMNS = 'id, tenant_id, is_customer, is_supplier, name, contact_person, email, mobile, phone,
        tax_number, payment_terms, address, notes, profile_id, created_by_profile_id, archived_at, created_at, updated_at,
        kind, company_id, job_title, website, owner_profile_id, link_waits_since';

    /** The advisory lock space of {@see oneAtATime()}; the numbers in use are each their own class's. */
    private const HOLD = 1293;

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @param array<string, mixed> $fields validated fields
     */
    public function insert(int $tenantId, array $fields, ?int $actor): int
    {
        $columns = ['tenant_id', 'created_by_profile_id', 'created_at', 'updated_at'];
        $values = [':tenant_id', ':actor', 'CURRENT_TIMESTAMP', 'CURRENT_TIMESTAMP'];
        $params = [':tenant_id' => $tenantId, ':actor' => $actor];
        foreach ($this->writable($fields) as $column => $value) {
            $columns[] = $column;
            $values[] = ':' . $column;
            $params[':' . $column] = $value;
        }
        $stmt = $this->db->prepare(
            'INSERT INTO contacts (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ') RETURNING id'
        );
        $this->bind($stmt, $params);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /**
     * A new address is somebody else's until shown otherwise: a person linked
     * by the old one is unlinked, and when the contact has papers the new one
     * waits for a colleague who may read them. An import comes here too.
     *
     * @param array<string, mixed> $fields validated fields
     * @param bool $mayReadAll whether whoever asks may read all a link opens ({@see ContactLinks})
     */
    public function update(int $tenantId, int $id, array $fields, bool $mayReadAll = false): bool
    {
        $sets = [];
        $params = [':tenant_id' => $tenantId, ':id' => $id];
        $row = array_key_exists('email', $fields) ? $this->find($tenantId, $id) : null;
        if ($row !== null && strcasecmp(trim((string) $row['email']), trim((string) $fields['email'])) !== 0) {
            if ($row['profile_id'] !== null && !array_key_exists('profile_id', $fields)
                && $this->profileHasEmail((int) $row['profile_id'], (string) $row['email'])
                && !$this->profileHasEmail((int) $row['profile_id'], (string) $fields['email'])) {
                $fields['profile_id'] = null;
            }
            if (!$mayReadAll && (new ContactLinks($this->db))->hasPapers($tenantId, $id)) {
                $sets[] = 'link_waits_since = CURRENT_TIMESTAMP';
            }
        }
        if ($mayReadAll && (($fields['link_confirmed'] ?? false) === true || ($fields['profile_id'] ?? null) !== null)) {
            $sets[] = 'link_waits_since = NULL';
        }
        foreach ($this->writable($fields) as $column => $value) {
            $sets[] = $column . ' = :' . $column;
            $params[':' . $column] = $value;
        }
        if ($sets === []) {
            return $this->find($tenantId, $id) !== null;
        }
        $sets[] = 'updated_at = CURRENT_TIMESTAMP';
        $stmt = $this->db->prepare('UPDATE contacts SET ' . implode(', ', $sets) . ' WHERE tenant_id = :tenant_id AND id = :id');
        $this->bind($stmt, $params);
        $stmt->execute();
        if (array_key_exists(':name', $params) || array_key_exists(':email', $params)) {
            SendingRecords::contactChanged($this->db, $tenantId, $id);
        }

        return $stmt->rowCount() > 0;
    }

    /** @return array<string, mixed>|null */
    public function find(int $tenantId, int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM contacts WHERE tenant_id = :tenant_id AND id = :id');
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * The first contact (not archived) whose `$key` equals `$value`, ignoring
     * case for name and email. Null when none, or when the value is empty.
     *
     * @return array<string, mixed>|null
     */
    public function findBy(int $tenantId, string $key, string $value): ?array
    {
        if (!in_array($key, self::MATCH_KEYS, true) || trim($value) === '') {
            return null;
        }
        $predicate = in_array($key, ['name', 'email'], true) ? 'LOWER(' . $key . ') = LOWER(:value)' : $key . ' = :value';
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM contacts
              WHERE tenant_id = :tenant_id AND archived_at IS NULL AND ' . $predicate . '
              ORDER BY id LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':value' => trim($value)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * The archived contacts with the same email, tax number or phone (either
     * of a contact's two) as these fields, or the same name when asked.
     *
     * @param array<string, mixed> $fields
     * @return list<array<string, mixed>>
     */
    public function archivedLike(int $tenantId, array $fields, bool $byName): array
    {
        $text = static fn (string $field): string => trim((string) ($fields[$field] ?? ''));
        $any = [];
        $params = [':tenant_id' => $tenantId];
        foreach (['email' => true, 'tax_number' => true, 'name' => $byName] as $field => $use) {
            if ($use && $text($field) !== '') {
                $any[] = $field === 'tax_number' ? 'tax_number = :tax_number' : 'LOWER(' . $field . ') = LOWER(:' . $field . ')';
                $params[':' . $field] = $text($field);
            }
        }
        foreach (['mobile', 'phone'] as $field) {
            if ($text($field) !== '') {
                $any[] = 'mobile = :' . $field . '1 OR phone = :' . $field . '2';
                $params[':' . $field . '1'] = $params[':' . $field . '2'] = $text($field);
            }
        }
        if ($any === []) {
            return [];
        }
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM contacts
              WHERE tenant_id = :tenant_id AND archived_at IS NOT NULL AND (' . implode(' OR ', $any) . ')
              ORDER BY id LIMIT 100'
        );
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array{kind?: ?string, tag_id?: ?int, q?: ?string, archived?: bool, ids?: ?list<int>, extra?: list<array{0: string, 1: array<string, mixed>}>} $filter
     * @return list<array<string, mixed>>
     */
    public function list(int $tenantId, array $filter, int $limit, int $offset): array
    {
        [$where, $params] = $this->where($tenantId, $filter);
        // @tenant-guard-ignore: where() always starts with c.tenant_id = :tenant_id
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM contacts c WHERE ' . $where . ' ORDER BY LOWER(c.name), c.id LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset)
        );
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The lowest id matching the filter, or null (WHIT-1209: a plugin finds
     * "the contact for supplier code X").
     *
     * @param array{kind?: ?string, tag_id?: ?int, q?: ?string, archived?: bool, ids?: ?list<int>, extra?: list<array{0: string, 1: array<string, mixed>}>} $filter
     */
    public function firstId(int $tenantId, array $filter): ?int
    {
        [$where, $params] = $this->where($tenantId, $filter);
        // @tenant-guard-ignore: where() always starts with c.tenant_id = :tenant_id
        $stmt = $this->db->prepare('SELECT c.id FROM contacts c WHERE ' . $where . ' ORDER BY c.id LIMIT 1');
        $stmt->execute($params);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * @param array{kind?: ?string, tag_id?: ?int, q?: ?string, archived?: bool, ids?: ?list<int>, extra?: list<array{0: string, 1: array<string, mixed>}>} $filter
     */
    public function count(int $tenantId, array $filter): int
    {
        [$where, $params] = $this->where($tenantId, $filter);
        // @tenant-guard-ignore: where() always starts with c.tenant_id = :tenant_id
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM contacts c WHERE ' . $where);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    public function setArchived(int $tenantId, int $id, bool $archived): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE contacts SET archived_at = ' . ($archived ? 'CURRENT_TIMESTAMP' : 'NULL') . ', updated_at = CURRENT_TIMESTAMP
              WHERE tenant_id = :tenant_id AND id = :id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $id]);
        if ($archived) {
            SendingRecords::contactArchived($this->db, $tenantId, $id);
        }

        return $stmt->rowCount() > 0;
    }

    /** Removes a contact for good. Only an import's undo does this. */
    public function delete(int $tenantId, int $id): bool
    {
        $values = $this->db->prepare("DELETE FROM custom_field_values WHERE tenant_id = :tenant_id AND record_type = 'contact' AND record_id = :id");
        $values->execute([':tenant_id' => $tenantId, ':id' => $id]);
        $tags = $this->db->prepare("DELETE FROM entity_tags WHERE tenant_id = :tenant_id AND entity_type = 'contact' AND entity_id = :id");
        $tags->execute([':tenant_id' => $tenantId, ':id' => $id]);
        $stmt = $this->db->prepare('DELETE FROM contacts WHERE tenant_id = :tenant_id AND id = :id');
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $id]);
        if ($stmt->rowCount() === 0) {
            return false;
        }
        SendingRecords::contactDeleted($this->db, $tenantId, $id);
        // The data feed answers it as deleted for 90 days (WHIT-1469).
        \Whity\Core\Report\Feed\FeedDeletions::record($this->db, $tenantId, \Whity\Core\Report\Feed\FeedDeletions::CONTACTS, [$id]);

        return true;
    }

    /**
     * The tags on each of these contacts, keyed by contact id.
     *
     * @param list<int> $ids
     * @return array<int, list<array{id: int, name: string}>>
     */
    public function tagsFor(int $tenantId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = [];
        $params = [':tenant_id' => $tenantId];
        foreach ($ids as $i => $id) {
            $placeholders[] = ':id' . $i;
            $params[':id' . $i] = $id;
        }
        $stmt = $this->db->prepare(
            "SELECT et.entity_id, t.id, t.name
               FROM entity_tags et
               JOIN tags t ON t.id = et.tag_id AND t.tenant_id = et.tenant_id
              WHERE et.tenant_id = :tenant_id AND et.entity_type = 'contact'
                AND et.entity_id IN (" . implode(', ', $placeholders) . ')
              ORDER BY t.name'
        );
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['entity_id']][] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }

        return $out;
    }

    /**
     * A profile with this verified email that belongs to the workspace, or
     * null. One another workspace typed counts once its owner has shown it. Used to link a new contact to the person it already is.
     */
    public function memberProfileByEmail(int $tenantId, string $email): ?int
    {
        if (trim($email) === '') {
            return null;
        }
        $stmt = $this->db->prepare(
            "SELECT pe.profile_id
               FROM profile_emails pe
               JOIN memberships m ON m.profile_id = pe.profile_id AND m.tenant_id = :tenant_id
              WHERE LOWER(pe.email) = LOWER(:email) AND pe.verified = TRUE
                AND (pe.shown_by IS NOT NULL OR pe.vouched_by_tenant_id = m.tenant_id)
                AND NOT EXISTS (SELECT 1 FROM memberships s WHERE s.profile_id = pe.profile_id AND s.tenant_id = m.tenant_id
                                 AND s.kind = 'member' AND s.status <> 'invited')
              ORDER BY pe.profile_id LIMIT 1"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':email' => trim($email)]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public function hasPapers(int $tenantId, int $contactId): bool
    {
        return (new ContactLinks($this->db))->hasPapers($tenantId, $contactId);
    }

    /** Whether the address is one of the person's own. */
    public function profileHasEmail(int $profileId, string $email): bool
    {
        // profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $stmt = $this->db->prepare('SELECT 1 FROM profile_emails WHERE profile_id = :profile_id AND LOWER(email) = LOWER(:email)');
        $stmt->execute([':profile_id' => $profileId, ':email' => trim($email)]);

        return $stmt->fetchColumn() !== false;
    }

    public function isMemberProfile(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id');
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Runs the work in a transaction, or inside the caller's when one is open.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        if ($this->db->inTransaction()) {
            return $work();
        }
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Runs `$work` while no other request runs it for the same name. In a
     * transaction the name is held until that ends, or another request would
     * look before it can see what this one wrote. SQLite has one writer.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function oneAtATime(string $name, callable $work): mixed
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return $work();
        }
        // Two names with one number only wait for each other.
        $key = [':ns' => self::HOLD, ':id' => crc32($name) - 2 ** 31];
        if ($this->db->inTransaction()) {
            $this->db->prepare('SELECT pg_advisory_xact_lock(:ns, :id)')->execute($key);

            return $work();
        }
        $this->db->prepare('SELECT pg_advisory_lock(:ns, :id)')->execute($key);
        try {
            return $work();
        } finally {
            try {
                $this->db->prepare('SELECT pg_advisory_unlock(:ns, :id)')->execute($key);
            } catch (\PDOException $e) {
                // The connection is gone, and the lock with it.
                \Whity\Core\Log\ScrubbedErrorLog::failure('[ContactRepository] letting go of a held name failed', $e);
            }
        }
    }

    /** The display name of a linked profile, for the record page. */
    public function profileName(int $profileId): ?string
    {
        $stmt = $this->db->prepare('SELECT display_name FROM profiles WHERE id = :id');
        $stmt->execute([':id' => $profileId]);
        $name = $stmt->fetchColumn();

        return $name === false ? null : (string) $name;
    }

    /**
     * @param array{kind?: ?string, company_id?: ?int, tag_id?: ?int, q?: ?string, archived?: bool, ids?: ?list<int>, extra?: list<array{0: string, 1: array<string, mixed>}>} $filter
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function where(int $tenantId, array $filter): array
    {
        $where = ['c.tenant_id = :tenant_id'];
        $params = [':tenant_id' => $tenantId];
        $where[] = ($filter['archived'] ?? false) ? 'c.archived_at IS NOT NULL' : 'c.archived_at IS NULL';
        $kind = $filter['kind'] ?? null;
        if ($kind === 'customer') {
            $where[] = 'c.is_customer = TRUE';
        } elseif ($kind === 'supplier') {
            $where[] = 'c.is_supplier = TRUE';
        } elseif ($kind === 'person' || $kind === 'company') {
            $where[] = 'c.kind = :contact_kind';
            $params[':contact_kind'] = $kind;
        }
        $companyId = $filter['company_id'] ?? null;
        if (is_int($companyId) && $companyId > 0) {
            $where[] = 'c.company_id = :company_id';
            $params[':company_id'] = $companyId;
        }
        $tagId = $filter['tag_id'] ?? null;
        if (is_int($tagId) && $tagId > 0) {
            $where[] = "EXISTS (SELECT 1 FROM entity_tags et WHERE et.tenant_id = c.tenant_id AND et.entity_type = 'contact'
                        AND et.entity_id = c.id AND et.tag_id = :tag_id)";
            $params[':tag_id'] = $tagId;
        }
        $q = trim((string) ($filter['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(LOWER(c.name) LIKE :q OR LOWER(c.contact_person) LIKE :q2 OR LOWER(c.email) LIKE :q3 OR c.mobile LIKE :q4 OR c.tax_number LIKE :q5)';
            // Wildcards are dropped rather than escaped: the two engines escape differently.
            $like = '%' . mb_strtolower(str_replace(['%', '_', '\\'], '', $q)) . '%';
            $params[':q'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
        }
        foreach ($filter['extra'] ?? [] as [$predicate, $extraParams]) {
            $where[] = $predicate;
            $params += $extraParams;
        }
        $ids = $filter['ids'] ?? null;
        if (is_array($ids)) {
            if ($ids === []) {
                $where[] = '1 = 0';
            } else {
                $in = [];
                foreach ($ids as $i => $id) {
                    $in[] = ':cid' . $i;
                    $params[':cid' . $i] = $id;
                }
                $where[] = 'c.id IN (' . implode(', ', $in) . ')';
            }
        }

        return [implode(' AND ', $where), $params];
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function writable(array $fields): array
    {
        $out = [];
        foreach (array_keys(self::TEXT_FIELDS) as $column) {
            if (array_key_exists($column, $fields)) {
                $out[$column] = (string) $fields[$column];
            }
        }
        foreach (['is_customer', 'is_supplier'] as $column) {
            if (array_key_exists($column, $fields)) {
                $out[$column] = DbBool::of($fields[$column]);
            }
        }
        if (array_key_exists('profile_id', $fields)) {
            $out['profile_id'] = $fields['profile_id'] === null ? null : (int) $fields['profile_id'];
        }
        if (array_key_exists('kind', $fields)) {
            $out['kind'] = (string) $fields['kind'];
        }
        foreach (['company_id', 'owner_profile_id'] as $column) {
            if (array_key_exists($column, $fields)) {
                $out[$column] = $fields[$column] === null ? null : (int) $fields[$column];
            }
        }

        return $out;
    }

    /**
     * Names of contacts in this workspace, by id (for a company's name on its people).
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function namesFor(int $tenantId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $in = [];
        $params = [':tenant_id' => $tenantId];
        foreach ($ids as $i => $id) {
            $in[] = ':n' . $i;
            $params[':n' . $i] = $id;
        }
        $stmt = $this->db->prepare('SELECT id, name FROM contacts WHERE tenant_id = :tenant_id AND id IN (' . implode(', ', $in) . ')');
        $this->bind($stmt, $params);
        $stmt->execute();
        $names = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $names[(int) $row['id']] = (string) $row['name'];
        }

        return $names;
    }

    /**
     * The people who work at a company, by name.
     *
     * @return list<array{id: int, name: string, job_title: string, email: string, mobile: string}>
     */
    public function peopleAt(int $tenantId, int $companyId, int $limit = 200): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, name, job_title, email, mobile FROM contacts
              WHERE tenant_id = :tenant_id AND company_id = :company_id AND archived_at IS NULL
              ORDER BY LOWER(name), id LIMIT ' . max(1, min(500, $limit))
        );
        $this->bind($stmt, [':tenant_id' => $tenantId, ':company_id' => $companyId]);
        $stmt->execute();

        return array_values(array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'name' => (string) $r['name'], 'job_title' => (string) $r['job_title'],
            'email' => (string) $r['email'], 'mobile' => (string) $r['mobile'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** How many contacts say they work at this company. */
    public function countPeopleAt(int $tenantId, int $companyId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM contacts WHERE tenant_id = :tenant_id AND company_id = :company_id');
        $this->bind($stmt, [':tenant_id' => $tenantId, ':company_id' => $companyId]);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /** @param array<string, mixed> $params */
    private function bind(\PDOStatement $stmt, array $params): void
    {
        foreach ($params as $name => $value) {
            $type = match (true) {
                is_bool($value) => PDO::PARAM_BOOL,
                is_int($value) => PDO::PARAM_INT,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($name, $value, $type);
        }
    }
}
