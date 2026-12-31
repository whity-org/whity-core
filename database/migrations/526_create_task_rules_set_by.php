<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateTaskRulesSetBy (WHIT-2200): who last set what "done" means for a task, through
 * Whity. The rules themselves are in Taskaat, which takes every save that comes from
 * Whity for an assistant's.
 *
 * - `set_by`: person · assistant. `profile_id` is only ever written for a person, and is
 *   null once the account is deleted.
 * - `fingerprint` and `edited_at`: the rules as Taskaat gave them back after that save,
 *   and its own time for them, as it wrote it. The row says something about the rules a
 *   task has now only while both are the same.
 *
 * Safe to run twice.
 */
final class CreateTaskRulesSetBy
{
    public static function up(Database $db): void
    {
        $db->exec(
            'CREATE TABLE IF NOT EXISTS task_rules_set_by (
                tenant_id   INTEGER     NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                task_id     VARCHAR(64) NOT NULL,
                set_by      VARCHAR(10) NOT NULL,
                profile_id  INTEGER     REFERENCES profiles(id) ON DELETE SET NULL,
                fingerprint CHAR(64)    NOT NULL,
                edited_at   VARCHAR(64) NOT NULL,
                saved_at    TIMESTAMP   NOT NULL,
                PRIMARY KEY (tenant_id, task_id)
            )'
        );
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS task_rules_set_by');
    }
}
