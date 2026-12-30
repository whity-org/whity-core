<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Let a form draft refuse a save from a page that did not see the current answers.
 *
 * Existing rows remain nullable until the first guarded save; that save assigns both
 * tokens atomically, so two pages opened before it cannot overwrite one another.
 */
final class AddFormDraftVersions
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE form_drafts ADD COLUMN IF NOT EXISTS version VARCHAR(32)');
        $db->exec('ALTER TABLE form_drafts ADD COLUMN IF NOT EXISTS page VARCHAR(64)');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE form_drafts DROP COLUMN IF EXISTS page');
        $db->exec('ALTER TABLE form_drafts DROP COLUMN IF EXISTS version');
    }
}
