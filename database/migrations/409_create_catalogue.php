<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreateCatalogue: what a business sells, on top of inventory, and when it is
 * open (WHIT-1520, design section 45 §6.1, register MK.9).
 *
 * - `cat_categories`: the menu's sections (Breakfast, Drinks), in order.
 * - `cat_listings`: makes an inventory item sellable: its price, its section,
 *   how it is sold and its state. The stock, units, SKUs and costs stay in
 *   inventory. `names` and `description` are LocalizedText JSON; null means
 *   the item's own. `variant_id` null offers every variant the item has.
 *   `min_steps` and `max_steps` count the item's unit in its smallest step,
 *   as every inventory quantity does (IV.3). `when_out` is what may happen if
 *   it runs out after it was ordered. `pricing_key` names a plugin's pricing
 *   rule (a price per day).
 * - `cat_media`: a listing's photos.
 * - `cat_addon_groups`, `cat_addons`: choices a customer makes (milk, size,
 *   extra cheese). A group belongs to the workspace and any listing can use
 *   it, through `cat_listing_groups`, so "Milk" is written once. Needing a
 *   choice is `min_choices` of 1 or more.
 * - `opening_hours`: weekly hours and exceptions of anything that opens: the
 *   workspace, a branch, a listing (breakfast only), later a delivery zone.
 *   `weekday` is 1 (Monday) to 7; a row with `on_date` instead replaces that
 *   day's hours, and one with no times means closed all day. `closes` at or
 *   before `opens` is the next day.
 *
 * `platform_id` gets its foreign key when platforms exist (MK1).
 *
 * Grants `catalogue:read` to the roles that see inventory and
 * `catalogue:write` to those that change it, by capability as
 * ci-grant-by-role-name-guard requires. Tenant-owned, named literally for
 * TenantOwnedTablesTest and CoreTablesTest. Idempotent and reversible.
 */
final class CreateCatalogue
{
    /** @var array<string, array{0: string, 1: string}> permission => [description, held by whoever holds this] */
    private const PERMISSIONS = [
        CorePermissions::CATALOGUE_READ => ['See the menu, its add-ons and opening hours', CorePermissions::INVENTORY_READ],
        CorePermissions::CATALOGUE_WRITE => ['Change the menu, its add-ons and opening hours', CorePermissions::INVENTORY_WRITE],
    ];

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS cat_categories (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                name                  VARCHAR(100)  NOT NULL,
                names                 TEXT          NOT NULL DEFAULT \'{}\',
                position              INTEGER       NOT NULL DEFAULT 0,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_cat_categories_tenant ON cat_categories(tenant_id, position)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS cat_listings (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                -- @reference-lint-ignore: platforms come with MK1, which adds the foreign key
                platform_id           INTEGER,
                item_id               INTEGER       NOT NULL REFERENCES inv_items(id),
                variant_id            INTEGER                REFERENCES inv_variants(id),
                names                 TEXT,
                description           TEXT,
                price_minor           BIGINT        NOT NULL,
                currency              VARCHAR(3)    NOT NULL,
                tax_code              VARCHAR(40)   NOT NULL DEFAULT \'\',
                status                VARCHAR(80)   NOT NULL DEFAULT \'draft\',
                sell_by               VARCHAR(8)    NOT NULL DEFAULT \'unit\',
                min_steps             BIGINT,
                max_steps             BIGINT,
                when_out              VARCHAR(8)    NOT NULL DEFAULT \'ask\',
                pricing_key           VARCHAR(80),
                category_id           INTEGER                REFERENCES cat_categories(id) ON DELETE SET NULL,
                position              INTEGER       NOT NULL DEFAULT 0,
                published_at          TIMESTAMP,
                archived_at           TIMESTAMP,
                created_by_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                owner_plugin          VARCHAR(100),
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (price_minor >= 0),
                CHECK (sell_by IN (\'unit\', \'weight\')),
                CHECK (when_out IN (\'ask\', \'similar\', \'refund\'))
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_cat_listings_tenant ON cat_listings(tenant_id, category_id, position)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_cat_listings_item ON cat_listings(tenant_id, item_id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS cat_media (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                listing_id            INTEGER       NOT NULL REFERENCES cat_listings(id) ON DELETE CASCADE,
                stored_file_id        BIGINT        NOT NULL REFERENCES stored_files(id) ON DELETE CASCADE,
                alt                   TEXT,
                position              INTEGER       NOT NULL DEFAULT 0,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_cat_media_listing ON cat_media(tenant_id, listing_id, position)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS cat_addon_groups (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                name                  VARCHAR(100)  NOT NULL,
                names                 TEXT          NOT NULL DEFAULT \'{}\',
                currency              VARCHAR(3)    NOT NULL,
                min_choices           INTEGER       NOT NULL DEFAULT 0,
                max_choices           INTEGER,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (min_choices >= 0),
                CHECK (max_choices IS NULL OR max_choices >= 1)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_cat_addon_groups_tenant ON cat_addon_groups(tenant_id, name)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS cat_addons (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                group_id              INTEGER       NOT NULL REFERENCES cat_addon_groups(id) ON DELETE CASCADE,
                name                  VARCHAR(100)  NOT NULL,
                names                 TEXT          NOT NULL DEFAULT \'{}\',
                price_minor           BIGINT        NOT NULL DEFAULT 0,
                variant_id            INTEGER                REFERENCES inv_variants(id) ON DELETE SET NULL,
                variant_steps         BIGINT,
                is_default            BOOLEAN       NOT NULL DEFAULT FALSE,
                available             BOOLEAN       NOT NULL DEFAULT TRUE,
                position              INTEGER       NOT NULL DEFAULT 0,
                CHECK (price_minor >= 0)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_cat_addons_group ON cat_addons(tenant_id, group_id, position)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS cat_listing_groups (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                listing_id            INTEGER       NOT NULL REFERENCES cat_listings(id) ON DELETE CASCADE,
                group_id              INTEGER       NOT NULL REFERENCES cat_addon_groups(id) ON DELETE CASCADE,
                position              INTEGER       NOT NULL DEFAULT 0
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_cat_listing_groups ON cat_listing_groups(tenant_id, listing_id, group_id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS opening_hours (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                subject_type          VARCHAR(20)   NOT NULL,
                -- @reference-lint-ignore: what `subject_type` names; 0 for the workspace itself
                subject_id            INTEGER       NOT NULL DEFAULT 0,
                weekday               SMALLINT,
                on_date               DATE,
                opens                 CHAR(5),
                closes                CHAR(5),
                note                  TEXT,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK ((weekday IS NULL) <> (on_date IS NULL)),
                CHECK (weekday IS NULL OR (weekday BETWEEN 1 AND 7 AND opens IS NOT NULL)),
                CHECK ((opens IS NULL) = (closes IS NULL))
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_opening_hours_subject ON opening_hours(tenant_id, subject_type, subject_id)');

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
        $db->exec('DROP TABLE IF EXISTS opening_hours');
        $db->exec('DROP TABLE IF EXISTS cat_listing_groups');
        $db->exec('DROP TABLE IF EXISTS cat_addons');
        $db->exec('DROP TABLE IF EXISTS cat_addon_groups');
        $db->exec('DROP TABLE IF EXISTS cat_media');
        $db->exec('DROP TABLE IF EXISTS cat_listings');
        $db->exec('DROP TABLE IF EXISTS cat_categories');
    }
}
