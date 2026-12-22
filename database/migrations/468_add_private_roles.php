<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Private roles (WHIT-1735). `roles.private_set_by` is NULL for an ordinary
 * role, `plugin` when the plugin that made the role declares it private, and
 * `admin` when an administrator marked it. See
 * {@see \Whity\Core\Privacy\PrivatePeople} for what a private role means.
 *
 * Stored on the role, so it stays when the plugin is turned off. No backfill:
 * {@see \Whity\Core\PluginRoleSeeder} marks existing roles at the next start.
 *
 * Idempotent and reversible.
 */
final class AddPrivateRoles
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE roles ADD COLUMN IF NOT EXISTS private_set_by VARCHAR(16) NULL');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE roles DROP COLUMN IF EXISTS private_set_by');
    }
}
