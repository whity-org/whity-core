<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;
use Whity\Database\Migration\SafeIndex;

/**
 * Coupons given to one customer by a plugin or a core feature (WHIT-1552, SDK
 * 1.203): a referral's thank-you, an apology. Each is a `code` promotion in
 * `promo_rules` (migration 410) with the person it is for and what earned it,
 * so it takes money off exactly as any other coupon does.
 *
 * `(tenant_id, source_type, source_id)` is unique and stays so after a coupon
 * is revoked: the same referral never makes two. Revoking archives the row
 * (it stops counting, and its code is free) and says when.
 *
 * Who was given which shows a customer's name next to money off, so reading
 * them is its own permission, given to whoever reads coupons now.
 */
final class AddIssuedCoupons
{
    private const PERMISSIONS = [
        CorePermissions::PROMOTIONS_ISSUED_READ => ['See the coupons given to customers, who has which and whether it was used', CorePermissions::PROMOTIONS_READ],
    ];

    public static function up(Database $db): void
    {
        // migration-lint: allow constraint-not-valid (a new column, NULL on every row: nothing to check)
        $db->exec('ALTER TABLE promo_rules ADD COLUMN IF NOT EXISTS issued_to_profile_id INTEGER REFERENCES profiles(id) ON DELETE CASCADE');
        $db->exec('ALTER TABLE promo_rules ADD COLUMN IF NOT EXISTS source_type VARCHAR(61)');
        // @reference-lint-ignore: what `source_type` names: a plugin's or a core feature's record
        $db->exec('ALTER TABLE promo_rules ADD COLUMN IF NOT EXISTS source_id BIGINT');
        $db->exec('ALTER TABLE promo_rules ADD COLUMN IF NOT EXISTS single_use BOOLEAN NOT NULL DEFAULT FALSE');
        $db->exec('ALTER TABLE promo_rules ADD COLUMN IF NOT EXISTS revoked_at TIMESTAMP');
        SafeIndex::create($db, 'uq_promo_rules_source', 'promo_rules', 'tenant_id, source_type, source_id', unique: true, where: 'source_type IS NOT NULL');
        SafeIndex::create($db, 'idx_promo_rules_issued_to', 'promo_rules', 'tenant_id, issued_to_profile_id', where: 'issued_to_profile_id IS NOT NULL');

        foreach (self::PERMISSIONS as $name => [$description, $heldBy]) {
            $db->query(
                'INSERT INTO permissions (name, description, created_at)
                 VALUES (:name, :description, NOW())
                 ON CONFLICT (name) DO UPDATE SET description = EXCLUDED.description',
                [':name' => $name, ':description' => $description]
            );
            $db->query(
                'INSERT INTO role_permissions (role_id, permission_id, created_at)
                 SELECT DISTINCT rp.role_id, wanted.id, NOW()
                   FROM role_permissions rp
                   JOIN permissions held ON held.id = rp.permission_id AND held.name = :held
                   JOIN permissions wanted ON wanted.name = :wanted
                     ON CONFLICT (role_id, permission_id) DO NOTHING',
                [':held' => $heldBy, ':wanted' => $name]
            );
        }
    }

    public static function down(Database $db): void
    {
        foreach (array_keys(self::PERMISSIONS) as $name) {
            $db->query('DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)', [':name' => $name]);
            $db->query('DELETE FROM permissions WHERE name = :name', [':name' => $name]);
        }
        $db->exec('DELETE FROM promo_rules WHERE source_type IS NOT NULL');
        SafeIndex::drop($db, 'idx_promo_rules_issued_to');
        SafeIndex::drop($db, 'uq_promo_rules_source');
        foreach (['revoked_at', 'single_use', 'source_id', 'source_type', 'issued_to_profile_id'] as $name) {
            $db->exec('ALTER TABLE promo_rules DROP COLUMN IF EXISTS ' . $name);
        }
    }
}
