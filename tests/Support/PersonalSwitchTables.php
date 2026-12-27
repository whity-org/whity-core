<?php

declare(strict_types=1);

namespace Tests\Support;

/** The tables that removing a plugin for good clears, for tests that build only the tables they need. */
final class PersonalSwitchTables
{
    public static function create(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE plugin_document_readers (tenant_id INTEGER, profile_id INTEGER, plugin VARCHAR(100))');
        $pdo->exec('CREATE TABLE print_printer_plugins (tenant_id INTEGER, printer_id INTEGER, plugin VARCHAR(100))');
        $pdo->exec('CREATE TABLE calendar_outside_syncs (tenant_id INTEGER, profile_id INTEGER, plugin VARCHAR(100))');
        $pdo->exec('CREATE TABLE calendar_events (id INTEGER PRIMARY KEY, kind VARCHAR(20), status VARCHAR(20), external_ref VARCHAR(255), updated_at TIMESTAMP)');
    }
}
