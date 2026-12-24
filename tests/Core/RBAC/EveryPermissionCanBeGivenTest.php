<?php

declare(strict_types=1);

namespace Tests\Core\RBAC;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\RBAC\CorePermissions;

/**
 * A person can only give a permission they hold, so one that no role holds can
 * never be given to anybody. After every migration, the administrator's role
 * holds each core permission, apart from those named here with the reason.
 *
 * If this fails for a new permission: give it to the roles that should have it
 * in its migration (never to a private role). If holding it opens something an
 * update must not open, name it here and make a way to give it.
 */
final class EveryPermissionCanBeGivenTest extends TestCase
{
    /** @var array<string, string> permission => why no role holds it after an update */
    private const HELD_BY_NOBODY = [
        CorePermissions::CALENDAR_VISIT_NOTES => 'it opens visit records, so an administrator gives it on purpose (AP.21)',
    ];

    public function testTheAdministratorHoldsEveryPermissionButTheNamedOnes(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        $stmt = $pdo->query("SELECT p.name FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id JOIN roles r ON r.id = rp.role_id WHERE r.name = 'admin' AND r.tenant_id IS NULL");
        $held = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_COLUMN);

        self::assertNotEmpty($held);
        self::assertSame(
            array_keys(self::HELD_BY_NOBODY),
            array_values(array_diff(CorePermissions::all(), $held)),
            'Nobody could give these permissions to a role: no administrator holds them.'
        );
    }
}
