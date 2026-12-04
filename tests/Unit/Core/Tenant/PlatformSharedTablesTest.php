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
 * the migrations: a new `platform_id` column fails here until somebody decides,
 * in PlatformSharedTables, that another workspace may read that table.
 */
final class PlatformSharedTablesTest extends TestCase
{
    public function testEveryTableWithAPlatformIdIsListedWithTheRightKind(): void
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
        $actual = PlatformSharedTables::all();
        ksort($expected);
        ksort($actual);

        self::assertNotSame([], $expected, 'The scan found no platform table at all, so it checks nothing.');
        self::assertSame($expected, $actual);
    }

    public function testVendorsRowsStayTenantOwned(): void
    {
        self::assertSame(['platform_vendors', 'platform_applications', 'platform_subscriptions'], PlatformSharedTables::vendorRows());
        foreach (PlatformSharedTables::vendorRows() as $table) {
            self::assertTrue(TenantOwnedTables::isTenantOwned($table), $table);
        }
    }

    /** Every other tenant-owned table core has, one by one, against the guard CI runs. */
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
