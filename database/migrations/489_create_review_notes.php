<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * What easy review needs to ask for opinions (WHIT-1862).
 *
 *  - `review_notes`: what one person writes beside an answer while they read an
 *    application. It is theirs alone until they send it, as an opinion or to the
 *    applicant; `used_at` is when they did, so it does not fill the next round's
 *    page. One open note per person and question.
 *  - `route_opinions.overall`: what the reviewer thinks overall, when they said it.
 *  - `route_opinion_notes.part` and `part_title`: the section of the form a note
 *    is about, with its title as it was then (JSON, by language), so the note
 *    still reads well after the form is changed. NULL for a note about the whole
 *    application, which is every note written before this migration. A reviewer's
 *    own words therefore exist once for each part, no longer once in all.
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent and reversible: going down is refused while an opinion has more
 * than one part, because the old index allows one.
 */
class CreateReviewNotes
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS review_notes (
                id          BIGSERIAL    NOT NULL PRIMARY KEY,
                tenant_id   INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                route_id    BIGINT       NOT NULL REFERENCES document_routes(id) ON DELETE CASCADE,
                profile_id  INTEGER      NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                field_key   VARCHAR(255) NOT NULL,
                body        TEXT         NOT NULL,
                updated_at  TIMESTAMP    NOT NULL,
                used_at     TIMESTAMP
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_review_notes_open
                       ON review_notes(tenant_id, route_id, profile_id, field_key) WHERE used_at IS NULL');

        $db->exec("ALTER TABLE route_opinions ADD COLUMN IF NOT EXISTS overall VARCHAR(10)
                       CHECK (overall IN ('good', 'changes', 'against'))");
        $db->exec('ALTER TABLE route_opinion_notes ADD COLUMN IF NOT EXISTS part VARCHAR(255)');
        $db->exec('ALTER TABLE route_opinion_notes ADD COLUMN IF NOT EXISTS part_title TEXT');
        // migration-lint: allow index-not-concurrent (one short row for each thing a reviewer wrote or a coordinator decided since opinions arrived this month; the build is instant)
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_route_opinion_notes_original_part
                       ON route_opinion_notes(tenant_id, opinion_id, COALESCE(part, '')) WHERE kind = 'original'");
        $db->exec('DROP INDEX IF EXISTS uq_route_opinion_notes_original');
    }

    public static function down(Database $db): void
    {
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_route_opinion_notes_original
                       ON route_opinion_notes(tenant_id, opinion_id) WHERE kind = 'original'");
        $db->exec('DROP INDEX IF EXISTS uq_route_opinion_notes_original_part');
        $db->exec('ALTER TABLE route_opinion_notes DROP COLUMN IF EXISTS part_title');
        $db->exec('ALTER TABLE route_opinion_notes DROP COLUMN IF EXISTS part');
        $db->exec('ALTER TABLE route_opinions DROP COLUMN IF EXISTS overall');
        $db->exec('DROP TABLE IF EXISTS review_notes');
    }
}
