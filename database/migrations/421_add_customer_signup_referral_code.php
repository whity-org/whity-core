<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * A sign-up remembers the referral code it came with (WHIT-1551), so the friend
 * is attributed when the emailed link is confirmed or the request is approved.
 * What arrived, as typed: a bad code never stops a sign-up, it is only logged.
 *
 * Idempotent and reversible.
 */
final class AddCustomerSignupReferralCode
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE customer_signups ADD COLUMN IF NOT EXISTS referral_code VARCHAR(20)');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE customer_signups DROP COLUMN IF EXISTS referral_code');
    }
}
