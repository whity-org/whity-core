<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Tenant;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Tenant\CoreTables;
use Whity\Core\Tenant\IndirectlyScopedTables;
use Whity\Core\Tenant\SanctionedGlobalTables;
use Whity\Core\Tenant\TenantOwnedTables;

/**
 * No core table without a tenant scope or a reason (WHIT-1586).
 *
 * A migration that adds a table with no `tenant_id` column fails here until the
 * table is given one, or is put in {@see IndirectlyScopedTables} (or
 * {@see SanctionedGlobalTables}) with the reason it is safe. The cross-tenant
 * probe then covers it: it aims at tables that have a `tenant_id`, and at the
 * child rows {@see IndirectlyScopedTables::through()} links to a workspace.
 */
final class EveryTableHasATenantScopeTest extends TestCase
{
    public function testEveryCoreTableIsInExactlyOnePlace(): void
    {
        $owned = TenantOwnedTables::all();
        $global = SanctionedGlobalTables::all();
        $indirect = IndirectlyScopedTables::all();

        $unscoped = [];
        $twice = [];
        foreach (CoreTables::all() as $table) {
            $places = (int) in_array($table, $owned, true) + (int) in_array($table, $global, true) + (int) in_array($table, $indirect, true);
            if ($places === 0) {
                $unscoped[] = $table;
            } elseif ($places > 1) {
                $twice[] = $table;
            }
        }

        self::assertSame([], $unscoped, 'These tables have no tenant_id column and no reason to be safe without one. '
            . 'Add a tenant_id column, or add the table to Whity\Core\Tenant\IndirectlyScopedTables with the reason.');
        self::assertSame([], $twice, 'A table is in more than one of the tenant scope lists.');
    }

    public function testEveryIndirectlyScopedTableIsACoreTableWithoutATenantColumn(): void
    {
        foreach (IndirectlyScopedTables::all() as $table) {
            self::assertTrue(CoreTables::isCoreTable($table), "{$table} is listed but no migration creates it.");
            self::assertFalse(TenantOwnedTables::isTenantOwned($table), "{$table} has a tenant_id column; it needs no entry.");
            self::assertNotSame('', trim((string) IndirectlyScopedTables::reasonFor($table)), "{$table} needs a reason.");
        }
    }

    public function testEveryParentLinkIsARealColumnAndEndsSomewhereScoped(): void
    {
        $pdo = SchemaFromMigrations::make();
        $known = array_merge(TenantOwnedTables::all(), SanctionedGlobalTables::all(), IndirectlyScopedTables::all(), ['tenants']);

        foreach (IndirectlyScopedTables::through() as $table => $link) {
            self::assertContains($link['parent'], $known, "{$table} points at {$link['parent']}, which has no tenant scope itself.");
            // Throws when the column does not exist on this engine.
            $pdo->query("SELECT \"{$link['column']}\" FROM \"{$table}\" WHERE 1 = 0");
            $owner = IndirectlyScopedTables::ownerSql($table);
            if ($owner !== null) {
                $pdo->query("SELECT {$owner} FROM \"{$table}\" t WHERE 1 = 0");
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testInstallWideListStaysShort(): void
    {
        // Each entry is a table no workspace may write. Growth means a review:
        // most new tables should carry a tenant_id instead.
        // 20: app_versions (WHIT-1606), the newest and minimum version of each
        // app build, the same for every workspace like desktop_app_releases.
        // 22: look_comparisons and its totals, look_comparison_jobs (WHIT-1819):
        // the operator's test of two looks, across workspaces, with no person in it.
        self::assertLessThanOrEqual(22, count(IndirectlyScopedTables::installWide()));
    }
}
