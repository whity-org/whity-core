<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * What a learner's devices must remove at their next sync (design 57,
 * section 6): after the learner is forgotten, or their account is deleted, a
 * row per contact and course, with the person's profile too, so the note
 * outlives a deleted contact (the contact link then becomes empty). Kept 90 days, then the nightly keeping job
 * deletes it; a device that has not synced by then starts again from nothing.
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent and reversible. Design 57 (WHIT-1662).
 */
final class CreateLearnSyncRemovals
{
    public static function up(Database $db): void
    {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_sync_removals (
                id BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                contact_id INTEGER REFERENCES contacts(id) ON DELETE SET NULL,
                profile_id INTEGER REFERENCES profiles(id) ON DELETE CASCADE,
                course_id BIGINT NOT NULL REFERENCES learn_courses(id) ON DELETE CASCADE,
                reason VARCHAR(10) NOT NULL CHECK (reason IN ('forgotten', 'deleted', 'expired')),
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $db->exec("CREATE INDEX IF NOT EXISTS learn_sync_removals_contact_idx ON learn_sync_removals(tenant_id, contact_id, created_at)");
        $db->exec("CREATE INDEX IF NOT EXISTS learn_sync_removals_profile_idx ON learn_sync_removals(tenant_id, profile_id, created_at)");
    }

    public static function down(Database $db): void
    {
        $db->exec("DROP TABLE IF EXISTS learn_sync_removals");
    }
}
