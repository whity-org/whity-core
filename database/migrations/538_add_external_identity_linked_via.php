<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * How a sign-in account was linked (WHIT-2340).
 *
 * `external_identities.linked_via` is `ai_app` on a link the installation made
 * itself, because somebody's email address matched when they allowed an AI app.
 * NULL is every other link, those from before included: the person linked it in
 * their settings, or signed in with it. Only a marked link stops working for
 * AI apps when its person could no longer be matched, see Core\Identity\AiAppMatch.
 *
 * Idempotent and reversible.
 */
final class AddExternalIdentityLinkedVia
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE external_identities ADD COLUMN IF NOT EXISTS linked_via VARCHAR(16)');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE external_identities DROP COLUMN IF EXISTS linked_via');
    }
}
