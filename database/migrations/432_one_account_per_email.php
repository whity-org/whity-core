<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\Identity\DuplicateProfileEmails;
use Whity\Database\Database;
use Whity\Database\Migration\Backfill;
use Whity\Database\Migration\SafeIndex;

/**
 * One account per email address, in any case (WHIT-1590).
 *
 * `profile_emails` has had UNIQUE (email) since migration 029, but that check
 * is case-sensitive, and some writers stored the address as it was typed. So
 * `Foo@x.test` and `foo@x.test` could belong to two accounts. The code now
 * stores and looks up every address trimmed and lower-cased; this migration
 * brings the stored rows in line and adds the database guarantee.
 *
 * 1. `email_conflict` (constant default: instant) flags rows that share an
 *    address with another row once case and spaces are ignored.
 * 2. Every such row is flagged and LEFT AS IT IS. Two accounts with one
 *    address are never merged or deleted automatically: which one is the
 *    person's, and what happens to the other's memberships, is the operator's
 *    decision. Each group is reported here (ids only) and listed in full by
 *    `whity-cli identity:duplicate-emails`, which also releases a row once its
 *    address is no longer shared.
 * 3. Every other row is trimmed and lower-cased, in batches.
 * 4. A unique index on LOWER(email) for every row not flagged, and a plain one
 *    for lookups (they must also find flagged rows, so they can't use the
 *    partial unique index).
 *
 * Idempotent: a re-run flags the same rows, finds nothing left to lower-case,
 * and SafeIndex rebuilds an index a failed concurrent build left invalid.
 * Works on PostgreSQL and SQLite (expression and partial indexes on both).
 */
final class OneAccountPerEmail
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE profile_emails ADD COLUMN IF NOT EXISTS email_conflict BOOLEAN NOT NULL DEFAULT FALSE');

        $groups = (new DuplicateProfileEmails($db->getPdo()))->flag();
        foreach ($groups as $group) {
            self::report(sprintf(
                'WHIT-1590: one address is held by %d rows (profile_emails ids %s; accounts %s). Left unchanged; '
                . 'resolve with `whity-cli identity:duplicate-emails`.',
                count($group['rows']),
                implode(', ', array_map(static fn (array $row): string => (string) $row['id'], $group['rows'])),
                implode(', ', array_values(array_unique(array_map(static fn (array $row): string => (string) $row['profile_id'], $group['rows'])))),
            ));
        }

        Backfill::inBatches(
            $db,
            table: 'profile_emails',
            set: 'email = LOWER(TRIM(email))',
            where: 'email_conflict = FALSE AND email <> LOWER(TRIM(email))',
        );

        SafeIndex::create($db, 'uq_profile_emails_email_lower', 'profile_emails', 'LOWER(email)', unique: true, where: 'email_conflict = FALSE');
        SafeIndex::create($db, 'idx_profile_emails_email_lower', 'profile_emails', 'LOWER(email)');
    }

    public static function down(Database $db): void
    {
        SafeIndex::drop($db, 'idx_profile_emails_email_lower');
        SafeIndex::drop($db, 'uq_profile_emails_email_lower');
        $db->exec('ALTER TABLE profile_emails DROP COLUMN IF EXISTS email_conflict');
    }

    private static function report(string $message): void
    {
        echo '[migration 432] ' . $message . "\n";
        error_log('[migration 432] ' . $message);
    }
}
