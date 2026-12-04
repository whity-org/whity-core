<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Tenant;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Tenant\CoreTenantTableRegistry;
use Whity\Core\Tenant\PlatformSharedTables;
use Whity\Core\Tenant\TenantOwnedTables;
use Whity\Core\Tenant\TenantPredicateGuard;
use Whity\Sdk\Tenant\TenantTableRegistry;

/**
 * Pins the tables a platform's owner may read across vendors (WHIT-1519) against
 * the migrations: a new `platform_id` column fails here until PlatformSharedTables
 * says whether another workspace may read that table.
 */
final class PlatformSharedTablesTest extends TestCase
{
    public function testEveryTableWithAPlatformIdIsInOneListWithTheRightKind(): void
    {
        $pdo = SchemaFromMigrations::make();
        $pg = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql';
        $columns = $pdo->query($pg
            ? "SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = current_schema() AND column_name IN ('platform_id', 'tenant_id', 'owner_tenant_id')"
            : "SELECT m.name AS t, i.name AS c FROM sqlite_master m JOIN pragma_table_info(m.name) i WHERE m.type = 'table' AND i.name IN ('platform_id', 'tenant_id', 'owner_tenant_id')");
        self::assertNotFalse($columns);
        $has = [];
        foreach ($columns->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $has[$row['t']][$row['c']] = true;
        }
        $expected = [];
        foreach ($has as $table => $names) {
            if (isset($names['owner_tenant_id'])) {
                $expected[$table] = TenantTableRegistry::PLATFORM_ROOT;
            } elseif (isset($names['platform_id'])) {
                $expected[$table] = isset($names['tenant_id']) ? TenantTableRegistry::VENDOR_ROWS : TenantTableRegistry::PLATFORM_ROWS;
            }
        }
        self::assertNotSame([], $expected, 'The scan found no platform table at all, so it checks nothing.');
        $readable = PlatformSharedTables::all();
        $closed = PlatformSharedTables::notReadable();

        self::assertSame([], array_keys(array_intersect_key($readable, $closed)), 'A table is either readable by a platform\'s owner or not.');
        self::assertSame(
            [],
            array_keys(array_diff_key($expected, $readable, $closed)),
            'These tables carry platform_id and are in neither list. Add them to PlatformSharedTables::NOT_READABLE, unless the spec says a platform\'s owner reads them.',
        );
        self::assertSame([], array_keys(array_diff_key($closed, $expected)), 'NOT_READABLE lists tables with no platform_id.');
        $open = array_diff_key($expected, $closed);
        ksort($open);
        ksort($readable);
        self::assertSame($open, $readable);
    }

    /** The guard checks tables a workspace owns, so one that isn't would be open to anybody. */
    public function testATableNoOwnerMayReadIsGuardedAsAWorkspacesOwn(): void
    {
        $registry = CoreTenantTableRegistry::build();
        self::assertSame(
            [],
            array_values(array_filter(
                array_keys(PlatformSharedTables::notReadable()),
                static fn (string $table): bool => !$registry->isTenantOwned($table) || $registry->platformKind($table) !== null,
            )),
        );
    }

    public function testVendorsRowsStayTenantOwned(): void
    {
        self::assertSame(['platform_vendors', 'platform_applications', 'platform_subscriptions'], PlatformSharedTables::vendorRows());
        foreach (PlatformSharedTables::vendorRows() as $table) {
            self::assertTrue(TenantOwnedTables::isTenantOwned($table), $table);
        }
    }

    /** Every other tenant-owned table core has, the NOT_READABLE ones too, one by one, against the guard CI runs. */
    public function testThePlatformPredicateIsRefusedOnEveryOtherCoreTable(): void
    {
        $guard = new TenantPredicateGuard();
        $registry = CoreTenantTableRegistry::build();
        $checked = 0;
        foreach (TenantOwnedTables::all() as $table) {
            $alone = "<?php \$db->run('SELECT * FROM {$table} WHERE platform_id = :platform_id');";
            $v = "FROM platform_vendors v";
            $ways = [
                "SELECT x.* {$v} JOIN {$table} x ON x.tenant_id = v.tenant_id WHERE v.platform_id = :platform_id",
                "SELECT x.* {$v} LEFT JOIN {$table} x ON x.tenant_id = :vendor WHERE v.platform_id = :platform_id",
                "SELECT x.* {$v} JOIN tenants t ON t.id = v.tenant_id, {$table} x WHERE v.platform_id = :platform_id AND x.tenant_id = v.tenant_id",
                "SELECT v.id, (SELECT COUNT(*) FROM {$table} x WHERE x.tenant_id = v.tenant_id) {$v} WHERE v.platform_id = :platform_id",
                "SELECT x.* FROM {$table} x WHERE x.tenant_id IN (SELECT v.tenant_id {$v} WHERE v.platform_id = :platform_id)",
                "INSERT INTO {$table} (tenant_id) SELECT v.tenant_id {$v} WHERE v.platform_id = :platform_id",
            ];
            if ($registry->platformKind($table) !== null) {
                self::assertSame([], $guard->scanSource($alone), $table);
                continue;
            }
            self::assertCount(1, $guard->scanSource($alone), "platform_id must scope nothing on {$table}");
            foreach ($ways as $sql) {
                self::assertNotSame([], $guard->scanSource("<?php \$db->run('{$sql}');"), "A platform's owner must not reach {$table} through a vendor: {$sql}");
            }
            $checked++;
        }
        self::assertGreaterThan(100, $checked);
    }
}
