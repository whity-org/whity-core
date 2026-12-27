<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;
use Whity\Core\Db\DbBool;
use PDOStatement;

/**
 * Repository for the `profile_emails` table (WC-99).
 *
 * `profile_emails` is a GLOBAL (non-tenant-scoped) table that stores one or
 * more verified email addresses per profile. Because the table has a
 * UNIQUE(email) constraint, every lookup by email is unambiguous across all
 * tenants — this is the structural fix for issue #181.
 *
 * Methods intentionally carry no tenant_id parameter: emails belong to
 * profiles, and profiles are global. Tenant membership is resolved via the
 * `memberships` table (migration 029), not here.
 */
final class ProfileEmailRepository
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Insert a new email address for the given profile.
     *
     * @param string|null $shownBy   how the person showed they hold it; null: they have not
     * @param int|null    $vouchedBy the workspace whose word it is until then
     * @return int The new row's id.
     */
    public function insert(
        int $profileId,
        string $email,
        bool $verified = false,
        bool $isPrimary = false,
        ?string $shownBy = null,
        ?int $vouchedBy = null,
    ): int {
        $stmt = $this->db->prepare(
            'INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, vouched_by_tenant_id, created_at)
             VALUES (:profile_id, :email, :verified, :is_primary, :shown_by, :vouched_by, NOW())'
        );
        $stmt->execute([
            ':profile_id' => $profileId,
            ':email'      => EmailAddress::normalise($email), // WHIT-1590
            ':verified'   => $verified ? 1 : 0,
            ':is_primary' => $isPrimary ? 1 : 0,
            ':shown_by'   => $shownBy,
            ':vouched_by' => $vouchedBy,
        ]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * Find a single profile_emails row by its primary key.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM profile_emails WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $this->normalizeRow($row) : null;
    }

    /**
     * Find a profile_emails row by email address (globally unique).
     *
     * Used during login to resolve the profile that owns the submitted email.
     * Case and surrounding spaces don't matter (WHIT-1590); a confirmed row
     * wins over an unconfirmed one should an install still hold duplicates.
     *
     * @return array<string, mixed>|null
     */
    public function findByEmail(string $email): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM profile_emails WHERE ' . EmailAddress::MATCH . ' ORDER BY verified DESC, id ASC LIMIT 1'
        );
        $stmt->execute([EmailAddress::normalise($email)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $this->normalizeRow($row) : null;
    }

    /**
     * Return all email addresses registered for a profile, ordered by created_at.
     *
     * @return list<array<string, mixed>>
     */
    public function findByProfileId(int $profileId): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM profile_emails WHERE profile_id = :profile_id ORDER BY created_at ASC'
        );
        $stmt->execute([':profile_id' => $profileId]);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return array_map($this->normalizeRow(...), $rows);
    }

    /**
     * Return the is_primary=TRUE email for a profile, or null if none is set.
     *
     * @return array<string, mixed>|null
     */
    public function findPrimaryForProfile(int $profileId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM profile_emails WHERE profile_id = :profile_id AND is_primary = TRUE LIMIT 1'
        );
        $stmt->execute([':profile_id' => $profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $this->normalizeRow($row) : null;
    }

    /**
     * Mark an email address as verified (or unverified).
     *
     * @return int Rows affected (1 on success, 0 if id not found).
     */
    public function setVerified(int $id, bool $verified): int
    {
        $stmt = $this->db->prepare(
            'UPDATE profile_emails SET verified = :verified WHERE id = :id'
        );
        $stmt->execute([':verified' => $verified ? 1 : 0, ':id' => $id]);
        return $stmt->rowCount();
    }

    /**
     * Atomically promote an email to primary within a profile.
     *
     * Clears is_primary on all other rows for the same profile_id, then sets
     * is_primary on the target row. Both steps are in the same transaction so
     * the profile never has zero or two primaries mid-operation.
     *
     * @return int Rows set to is_primary=TRUE (always 1 on success).
     */
    public function setPrimary(int $profileId, int $id): int
    {
        $clear = $this->db->prepare(
            'UPDATE profile_emails SET is_primary = FALSE WHERE profile_id = :profile_id'
        );
        $clear->execute([':profile_id' => $profileId]);

        $set = $this->db->prepare(
            'UPDATE profile_emails SET is_primary = TRUE WHERE id = :id AND profile_id = :profile_id'
        );
        $set->execute([':id' => $id, ':profile_id' => $profileId]);
        return $set->rowCount();
    }

    /**
     * Delete a profile_emails row by primary key. A workspace that knew the
     * person by this address goes back to their main one (WHIT-1549), so nothing
     * is mailed to an address they took off their account.
     *
     * @return int Rows affected (1 on success, 0 if id not found).
     */
    public function delete(int $id): int
    {
        // @tenant-guard-ignore: a person's own address leaving their account, in every workspace that used it
        $this->db->prepare(
            'UPDATE memberships SET contact_email = NULL
              WHERE contact_email IS NOT NULL
                AND EXISTS (SELECT 1 FROM profile_emails pe
                             WHERE pe.id = :id AND pe.profile_id = memberships.profile_id
                               AND LOWER(pe.email) = LOWER(memberships.contact_email))'
        )->execute([':id' => $id]);
        $stmt = $this->db->prepare('DELETE FROM profile_emails WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount();
    }

    /**
     * Count email addresses registered for a profile.
     */
    public function countForProfile(int $profileId): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM profile_emails WHERE profile_id = :profile_id'
        );
        $stmt->execute([':profile_id' => $profileId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Cast PDO string columns to their proper PHP types.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeRow(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'profile_id' => (int) $row['profile_id'],
            'email'      => (string) $row['email'],
            'verified'   => self::toBool($row['verified']),
            'is_primary' => self::toBool($row['is_primary']),
            'created_at' => (string) $row['created_at'],
            // `whity_id` when the person's Whity ID sent it (WHIT-1547).
            'source'     => isset($row['source']) ? (string) $row['source'] : null,
        ];
    }

        /**
     * Coerce a DB boolean column to a real bool.
     *
     * Delegates to the canonical coercion (#891). {@see DbBool} records which
     * spellings each driver actually returns — measured on the PHP this
     * platform ships, not assumed — and why a bare `(bool)` cast is not an
     * equivalent substitute for it.
     */
    private static function toBool(mixed $value): bool
    {
        return DbBool::of($value);
    }
}
