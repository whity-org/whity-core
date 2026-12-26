<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use RuntimeException;
use Whity\Database\Database;

/**
 * A step nobody could answer, handed to somebody who can (WHIT-2118).
 *
 * When everybody a step waits for has lost their access, the step's own rule is
 * asked again, or an administrator chooses somebody. The trail says so with an
 * entry of its own, so its verbs gain `handed_on`, the way migration 491 added
 * `changed`.
 *
 * The new people's items belong to the same send as the old ones, so what was
 * already decided there still counts. `asked_by_event_id` names the entry that
 * asked them, and is empty for whoever the step reached in the ordinary way.
 *
 * No row is rewritten: PostgreSQL adds the wider CHECK NOT VALID and then reads
 * the table to validate it; SQLite edits the stored definition, which is its
 * documented way to loosen a CHECK.
 *
 * Idempotent and reversible. down() refuses while the trail holds the verb, so
 * it never loses anything: with no such entry, `asked_by_event_id` is empty for
 * every item, and going back drops an empty column.
 */
final class AddRouteHandedOn
{
    private const NARROW = "CHECK (action IN ('issued', 'forwarded', 'acknowledged', 'returned', 'noted', "
        . "'sent_back', 'resubmitted', 'signed', 'stamped', 'declined', 'taken_back', 'changed', 'return_asked'))";

    private const WIDE = "CHECK (action IN ('issued', 'forwarded', 'acknowledged', 'returned', 'noted', "
        . "'sent_back', 'resubmitted', 'signed', 'stamped', 'declined', 'taken_back', 'changed', 'return_asked', 'handed_on'))";

    public static function up(Database $db): void
    {
        self::replaceActionCheck($db, self::NARROW, self::WIDE);
        if (!self::hasColumn($db)) {
            $db->getPdo()->exec('ALTER TABLE document_route_recipients ADD COLUMN asked_by_event_id INTEGER NULL');
        }
    }

    public static function down(Database $db): void
    {
        $stmt = $db->getPdo()->query("SELECT COUNT(*) FROM document_route_events WHERE action = 'handed_on'");
        $used = $stmt === false ? 0 : (int) $stmt->fetchColumn();
        // Closed before any DDL: an open read cursor locks the table on SQLite.
        if ($stmt !== false) {
            $stmt->closeCursor();
        }
        if ($used > 0) {
            throw new RuntimeException(
                'Cannot roll back migration 512: the routing trail already says that a step was handed to somebody else, '
                . 'and the trail is never rewritten.'
            );
        }
        if (self::hasColumn($db)) {
            $db->getPdo()->exec('ALTER TABLE document_route_recipients DROP COLUMN asked_by_event_id');
        }
        self::replaceActionCheck($db, self::WIDE, self::NARROW);
    }

    private static function hasColumn(Database $db): bool
    {
        $pdo = $db->getPdo();
        $stmt = $pdo->query($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
            ? "SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = 'document_route_recipients' AND column_name = 'asked_by_event_id'"
            : "SELECT 1 FROM pragma_table_info('document_route_recipients') WHERE name = 'asked_by_event_id'");
        $found = $stmt !== false && $stmt->fetchColumn() !== false;
        if ($stmt !== false) {
            $stmt->closeCursor();
        }

        return $found;
    }

    private static function replaceActionCheck(Database $db, string $from, string $to): void
    {
        $pdo = $db->getPdo();
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'pgsql') {
            $stmt = $pdo->query(
                "SELECT conname, pg_get_constraintdef(oid) AS def
                   FROM pg_constraint
                  WHERE conrelid = 'document_route_events'::regclass AND contype = 'c'"
            );
            $checks = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($stmt !== false) {
                $stmt->closeCursor();
            }
            foreach ($checks as $check) {
                $def = (string) $check['def'];
                // The one naming the column `action`; the others name their own columns.
                if (preg_match('/\(action\)/', $def) === 1 || preg_match('/\baction\b\s*(=|IN)/i', $def) === 1) {
                    $pdo->exec('ALTER TABLE document_route_events DROP CONSTRAINT "' . str_replace('"', '""', (string) $check['conname']) . '"');
                }
            }
            $pdo->exec("ALTER TABLE document_route_events ADD CONSTRAINT document_route_events_action_check {$to} NOT VALID");
            $pdo->exec('ALTER TABLE document_route_events VALIDATE CONSTRAINT document_route_events_action_check');

            return;
        }

        if ($driver !== 'sqlite') {
            throw new RuntimeException("Migration 512 does not know how to widen a CHECK on '{$driver}'.");
        }

        $stmt = $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'document_route_events'");
        $sql = $stmt === false ? false : $stmt->fetchColumn();
        if ($stmt !== false) {
            $stmt->closeCursor();
        }
        if (!is_string($sql)) {
            throw new RuntimeException('Migration 512: document_route_events does not exist.');
        }
        if (str_contains($sql, $to)) {
            return;
        }
        if (substr_count($sql, $from) !== 1) {
            throw new RuntimeException(
                'Migration 512: the action CHECK on document_route_events is not the one migration 491 wrote, '
                . 'so it is not edited automatically.'
            );
        }

        $version = $pdo->query('PRAGMA schema_version');
        $schemaVersion = $version === false ? 0 : (int) $version->fetchColumn();
        if ($version !== false) {
            $version->closeCursor();
        }

        $pdo->exec('PRAGMA writable_schema = ON');
        try {
            $update = $pdo->prepare(
                "UPDATE sqlite_master SET sql = :sql WHERE type = 'table' AND name = 'document_route_events'"
            );
            $update->execute([':sql' => str_replace($from, $to, $sql)]);
            // Tells every connection that the stored definition changed.
            $pdo->exec('PRAGMA schema_version = ' . ($schemaVersion + 1));
        } finally {
            $pdo->exec('PRAGMA writable_schema = OFF');
        }

        $check = $pdo->query('PRAGMA integrity_check');
        $result = $check === false ? null : $check->fetchColumn();
        if ($check !== false) {
            $check->closeCursor();
        }
        if ($result !== 'ok') {
            throw new RuntimeException('Migration 512: SQLite integrity check failed after widening the action CHECK.');
        }
    }
}
