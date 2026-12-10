<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;
use Whity\Core\Db\DbBool;

/**
 * Addresses held more than once in `profile_emails` when spelling case and
 * surrounding spaces are ignored (WHIT-1590).
 *
 * Releases before 0.2.35 compared addresses case-sensitively, so an install
 * could end up with `Foo@x.test` on one account and `foo@x.test` on another.
 * Migration 432 lower-cases every address that is not shared and adds a
 * unique index on LOWER(email), but it never merges or deletes accounts: rows
 * that share an address are flagged `email_conflict` (which keeps them out of
 * that index), left exactly as they are, and listed here for the operator,
 * through `whity-cli identity:duplicate-emails`.
 *
 * Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2).
 */
final class DuplicateProfileEmails
{
    /** How the shared address is compared, in SQL. Matches the migration. */
    private const KEY = 'LOWER(TRIM(email))';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Every address held by more than one row, with its rows (oldest first).
     *
     * @return list<array{address: string, rows: list<array{id: int, profile_id: int, email: string, verified: bool, is_primary: bool, created_at: string}>}>
     */
    public function groups(): array
    {
        $keys = $this->db->query(
            'SELECT ' . self::KEY . ' AS address FROM profile_emails
              GROUP BY ' . self::KEY . ' HAVING COUNT(*) > 1 ORDER BY 1'
        );
        if ($keys === false) {
            return [];
        }

        $rows = $this->db->prepare(
            'SELECT id, profile_id, email, verified, is_primary, created_at FROM profile_emails
              WHERE ' . self::KEY . ' = ? ORDER BY created_at ASC, id ASC'
        );

        $groups = [];
        foreach ($keys->fetchAll(PDO::FETCH_COLUMN) as $address) {
            $rows->execute([(string) $address]);
            $groups[] = [
                'address' => (string) $address,
                'rows' => array_values(array_map(static fn (array $row): array => [
                    'id' => (int) $row['id'],
                    'profile_id' => (int) $row['profile_id'],
                    'email' => (string) $row['email'],
                    'verified' => DbBool::of($row['verified']),
                    'is_primary' => DbBool::of($row['is_primary']),
                    'created_at' => (string) $row['created_at'],
                ], $rows->fetchAll(PDO::FETCH_ASSOC))),
            ];
        }

        return $groups;
    }

    /**
     * Flag every row of every shared address, so the unique index can be
     * built around them. Changes nothing else. Safe to run again.
     *
     * @return list<array{address: string, rows: list<array{id: int, profile_id: int, email: string, verified: bool, is_primary: bool, created_at: string}>}>
     *         The groups found, for the caller to report.
     */
    public function flag(): array
    {
        $groups = $this->groups();
        $mark = $this->db->prepare('UPDATE profile_emails SET email_conflict = TRUE WHERE id = ? AND email_conflict = FALSE');
        foreach ($groups as $group) {
            foreach ($group['rows'] as $row) {
                $mark->execute([$row['id']]);
            }
        }

        return $groups;
    }

    /**
     * After the operator resolved some duplicates: a flagged row whose address
     * is no longer shared is lower-cased and goes back under the unique index.
     * Rows still shared stay flagged and untouched.
     *
     * @return int Rows released.
     */
    public function release(): int
    {
        $stmt = $this->db->query(
            'SELECT id FROM profile_emails pe
              WHERE pe.email_conflict = TRUE
                AND (SELECT COUNT(*) FROM profile_emails other
                      WHERE LOWER(TRIM(other.email)) = LOWER(TRIM(pe.email))) = 1
              ORDER BY pe.id'
        );
        if ($stmt === false) {
            return 0;
        }

        $release = $this->db->prepare(
            'UPDATE profile_emails SET email = LOWER(TRIM(email)), email_conflict = FALSE WHERE id = ? AND email_conflict = TRUE'
        );
        $released = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $release->execute([(int) $id]);
            $released += $release->rowCount();
        }

        return $released;
    }
}
