<?php

declare(strict_types=1);

namespace Tests\Integration;

use Closure;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Tests\Support\MockRequestFactory;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\UsersApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;

/**
 * A workspace presses Reactivate on an account that was off from before anybody
 * recorded it, and whoever runs the installation switches it off in that very
 * moment (WHIT-2093): two connections to one PostgreSQL, the second one's
 * change landing after the first has read the account and before it writes.
 */
final class SwitchedOffMeanwhilePostgresTest extends TestCase
{
    private const LINA = 12;

    private PDO $a;
    private PDO $b;

    /** @var array{0: ?Closure} what happens right before the account is switched on */
    private array $meanwhile = [null];

    protected function setUp(): void
    {
        $dsn = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? (getenv('PHPUNIT_PG_DSN') ?: ''));
        if ($dsn === '') {
            self::markTestSkipped('Needs PostgreSQL: two connections that write at the same time.');
        }
        RoleChecker::clearCache();
        $this->a = SchemaFromMigrations::make(true);
        $place = $this->a->query('SELECT current_database() AS db, current_schema() AS schema');
        self::assertNotFalse($place);
        $at = $place->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($at);
        $meanwhile = &$this->meanwhile;
        $this->b = new class (
            (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $at['db'], $dsn),
            (string) ($_ENV['PHPUNIT_PG_USER'] ?? (getenv('PHPUNIT_PG_USER') ?: 'whity')),
            (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? (getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev')),
            function () use (&$meanwhile): void {
                [$now, $meanwhile] = [$meanwhile[0], [null]];
                if ($now !== null) {
                    $now();
                }
            }
        ) extends PDO {
            public function __construct(string $dsn, string $user, string $password, private readonly Closure $before)
            {
                parent::__construct($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            }

            /** @param array<int, mixed> $options */
            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_contains($query, 'switched_off_at = NULL')) {
                    ($this->before)();
                }

                return parent::prepare($query, $options);
            }
        };
        $this->b->exec('SET search_path TO "' . $at['schema'] . '", public');
        $this->b->exec("SET lock_timeout = '300ms'");
        $this->a->exec("SET lock_timeout = '5s'");

        $this->a->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->a->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (102, 'Baker', '', 1, NOW())");
        $this->a->exec("INSERT INTO profiles (id, display_name, password_hash, status, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES (12, 'Lina', 'x', 'inactive', false, 0, 0, NOW(), NOW())");
        $this->a->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, is_primary, created_at) VALUES (12, 1, 102, 'active', 'member', true, NOW())");
        SchemaFromMigrations::syncSequences($this->a);
        MockRequestFactory::setTestTenant(1);
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        if (isset($this->a) && $this->a->inTransaction()) {
            $this->a->rollBack();
        }
    }

    public function testTheInstallationsSwitchWins(): void
    {
        $this->meanwhile = [fn () => $this->a->exec("UPDATE profiles SET status = 'inactive', switched_off_at = NOW(), switched_off_by = 99 WHERE id = 12")];

        // The switch alone: with another change in the request the row is
        // already held, and the installation's switch would come after it.
        self::assertSame([403, 'switched_off_by_installation'], $this->reactivate([]));
        self::assertSame(['inactive', '99', 'Lina'], $this->account());
    }

    public function testItWaitsForASwitchThatIsNotDoneYet(): void
    {
        $this->a->beginTransaction();
        $this->a->exec("UPDATE profiles SET switched_off_at = NOW(), switched_off_by = 99 WHERE id = 12");
        self::assertSame(500, $this->reactivate()[0], 'it waits, here for a third of a second');
        $this->a->commit();

        self::assertSame([403, 'switched_off_by_installation'], $this->reactivate());
        self::assertSame(['inactive', '99', 'Lina'], $this->account(), 'and nothing else of the request was kept');
    }

    public function testWithoutThatItIsSwitchedOn(): void
    {
        self::assertSame([200, null], $this->reactivate());
        self::assertSame(['active', null, 'Lina B'], $this->account());
    }

    /**
     * @param array<string, string> $also
     * @return array{0: int, 1: mixed}
     */
    private function reactivate(array $also = ['displayName' => 'Lina B']): array
    {
        $request = new Request('PATCH', '/api/users/12', [], (string) json_encode(['accountStatus' => 'active'] + $also));
        $request->user = (object) ['profile_id' => 11, 'active_tenant_id' => 1];
        $answer = (new UsersApiHandler($this->b, new HookManager()))->update($request, ['id' => (string) self::LINA]);

        return [$answer->getStatusCode(), json_decode($answer->getBody(), true)['details']['reason'] ?? null];
    }

    /** @return array{0: mixed, 1: mixed, 2: mixed} */
    private function account(): array
    {
        $row = $this->a->query('SELECT status, switched_off_by::text AS by, display_name FROM profiles WHERE id = 12');
        self::assertNotFalse($row);
        $is = $row->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($is);

        return [$is['status'], $is['by'], $is['display_name']];
    }
}
