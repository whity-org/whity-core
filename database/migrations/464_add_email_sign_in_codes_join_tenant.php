<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * The workspace an emailed code from the sign-in page joins (WHIT-1687).
 *
 * A code asked for from a form names its form, and the form its workspace. A
 * code asked for from the sign-in page of a site that stands for one workspace,
 * by an address with no account that the workspace's sign-up accepts, names
 * that workspace here, so the right code joins the person exactly as a form's
 * does. Null for every other code.
 */
final class AddEmailSignInCodesJoinTenant
{
    public static function up(Database $db): void
    {
        // migration-lint: allow constraint-not-valid (a new, all-NULL column: there is nothing to check)
        $db->exec('ALTER TABLE email_sign_in_codes ADD COLUMN IF NOT EXISTS join_tenant_id INTEGER REFERENCES tenants(id) ON DELETE CASCADE');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE email_sign_in_codes DROP COLUMN IF EXISTS join_tenant_id');
    }
}
