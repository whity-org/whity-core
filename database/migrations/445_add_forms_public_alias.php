<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * A short address for a form's public link (WHIT-1618): `/f/irb` beside the
 * long one. Chosen by a person or made for them, lowercase, unique across the
 * installation because the address does not name a workspace. Null: none.
 */
final class AddFormsPublicAlias
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE forms ADD COLUMN IF NOT EXISTS public_alias VARCHAR(40)');
        // migration-lint: allow index-not-concurrent forms holds a handful of rows per workspace, so the index builds at once
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS ux_forms_public_alias ON forms (public_alias)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP INDEX IF EXISTS ux_forms_public_alias');
        $db->exec('ALTER TABLE forms DROP COLUMN IF EXISTS public_alias');
    }
}
