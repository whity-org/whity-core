<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;

/**
 * CreateStateChanges: the history of every record that goes through states
 * (WHIT-1520, design section 45 §6.4, register MK.10). One table for all of
 * them, so an order, a field job or a listing has the same history.
 *
 * `subject` and `subject_id` name the record, `by_kind` is person, customer or
 * system, and `agent_id` is the agent whose proposal a person accepted.
 * `platform_id` is set when the record was sold on a platform; it gets its
 * foreign key when platforms exist (MK1).
 *
 * APPEND-ONLY: a trigger refuses UPDATE always and DELETE while the workspace
 * exists. Forgetting a person clears only who it was, which the trigger lets
 * through. Tenant-owned. Idempotent and reversible.
 */
final class CreateStateChanges
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS state_changes (
                id                SERIAL PRIMARY KEY,
                tenant_id         INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                -- @reference-lint-ignore: platforms come with MK1, which adds the foreign key
                platform_id       INTEGER,
                subject           VARCHAR(40)   NOT NULL,
                -- @reference-lint-ignore: a record of the kind `subject` names; its history outlives it
                subject_id        INTEGER       NOT NULL,
                from_state        VARCHAR(80)   NOT NULL,
                to_state          VARCHAR(80)   NOT NULL,
                by_kind           VARCHAR(10)   NOT NULL,
                profile_id        INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                -- @reference-lint-ignore: the agent that proposed it, kept for the trail even after the agent is removed
                agent_id          INTEGER,
                reason            VARCHAR(500)  NOT NULL DEFAULT \'\',
                created_at        TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (by_kind IN (\'person\', \'customer\', \'system\'))
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_state_changes_record ON state_changes(tenant_id, subject, subject_id, id)');

        if ($db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $db->exec(<<<'SQL'
                CREATE OR REPLACE FUNCTION state_changes_append_only() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        IF NOT EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id) THEN
                            RETURN OLD;
                        END IF;
                    ELSIF NEW.profile_id IS NULL
                        AND (to_jsonb(NEW) - 'profile_id') = (to_jsonb(OLD) - 'profile_id') THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'state_changes: what happened never changes';
                END;
                $$ LANGUAGE plpgsql
                SQL);
            $db->exec('DROP TRIGGER IF EXISTS trg_state_changes_append_only ON state_changes');
            $db->exec('CREATE TRIGGER trg_state_changes_append_only BEFORE UPDATE OR DELETE ON state_changes FOR EACH ROW EXECUTE FUNCTION state_changes_append_only()');

            return;
        }
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_state_changes_no_update BEFORE UPDATE OF tenant_id, subject, subject_id, from_state, to_state, by_kind, reason, created_at ON state_changes
            BEGIN SELECT RAISE(ABORT, 'state_changes: what happened never changes'); END");
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_state_changes_no_delete BEFORE DELETE ON state_changes
            WHEN EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id)
            BEGIN SELECT RAISE(ABORT, 'state_changes: what happened never changes'); END");
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS state_changes');
        if ($db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $db->exec('DROP FUNCTION IF EXISTS state_changes_append_only()');
        }
    }
}
