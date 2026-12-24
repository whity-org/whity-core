<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Whether people on routes started from a template get the easy review pages
 * first (WHIT-1857). False for every template, old and new, until an admin turns
 * it on, so this migration changes nothing for anybody.
 *
 * Read live from the template: turning it off gives everybody the ordinary page
 * again, also on routes already running. Idempotent and reversible.
 */
class AddGuidedReviewToRouteTemplates
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE document_route_templates ADD COLUMN IF NOT EXISTS guided_review BOOLEAN NOT NULL DEFAULT FALSE');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE document_route_templates DROP COLUMN IF EXISTS guided_review');
    }
}
