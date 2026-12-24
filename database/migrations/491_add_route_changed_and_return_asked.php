<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use RuntimeException;
use Whity\Database\Database;

/**
 * Changing what was sent on, and asking for it back (WHIT-1856).
 *
 * Whoever passed an item on may change their own part of it (the note and the
 * values their stage asked for) while nobody in the next stage has acted, and
 * may ask whoever has it to return it once somebody has. Each is an entry of its
 * own: a note would not say that the sender's part is now another one. So the
 * trail's verbs gain `changed` and `return_asked`, the way migration 487 added
 * `taken_back`.
 *
 * No row is rewritten: PostgreSQL adds the wider CHECK NOT VALID and then reads
 * the table to validate it; SQLite edits the stored definition, which is its
 * documented way to loosen a CHECK.
 *
 * Idempotent and reversible. down() refuses while the trail holds either verb.
 */
final class AddRouteChangedAndReturnAsked
{
    private const NARROW = "CHECK (action IN ('issued', 'forwarded', 'acknowledged', 'returned', 'noted', "
        . "'sent_back', 'resubmitted', 'signed', 'stamped', 'declined', 'taken_back'))";

    private const WIDE = "CHECK (action IN ('issued', 'forwarded', 'acknowledged', 'returned', 'noted', "
        . "'sent_back', 'resubmitted', 'signed', 'stamped', 'declined', 'taken_back', 'changed', 'return_asked'))";

    public static function up(Database $db): void
    {
        self::replaceActionCheck($db, self::NARROW, self::WIDE);
    }

    public static function down(Database $db): void
    {
        $stmt = $db->getPdo()->query("SELECT COUNT(*) FROM document_route_events WHERE action IN ('changed', 'return_asked')");
        $used = $stmt === false ? 0 : (int) $stmt->fetchColumn();
        // Closed before any DDL: an open read cursor locks the table on SQLite.
        if ($stmt !== false) {
            $stmt->closeCursor();
        }
        if ($used > 0) {
            throw new RuntimeException(
                'Cannot roll back migration 491: the routing trail already says that something was changed or asked back, '
                . 'and the trail is never rewritten.'
            );
        }
        self::replaceActionCheck($db, self::WIDE, self::NARROW);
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
            throw new RuntimeException("Migration 491 does not know how to widen a CHECK on '{$driver}'.");
        }

        $stmt = $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'document_route_events'");
        $sql = $stmt === false ? false : $stmt->fetchColumn();
        if ($stmt !== false) {
            $stmt->closeCursor();
        }
        if (!is_string($sql)) {
            throw new RuntimeException('Migration 491: document_route_events does not exist.');
        }
        if (str_contains($sql, $to)) {
            return;
        }
        if (substr_count($sql, $from) !== 1) {
            throw new RuntimeException(
                'Migration 491: the action CHECK on document_route_events is not the one migration 487 wrote, '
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
            throw new RuntimeException('Migration 491: SQLite integrity check failed after widening the action CHECK.');
        }
    }
}
