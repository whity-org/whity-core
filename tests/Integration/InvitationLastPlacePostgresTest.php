<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Entitlement\TenantEntitlementRepository;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Seat\SeatService;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;

/**
 * Two invited people accept in the same second and one place is left
 * (WHIT-2025): two connections to one database, with the first acceptance not
 * committed yet. SQLite lets one writer in at a time, so there is nothing to
 * prove there.
 */
final class InvitationLastPlacePostgresTest extends TestCase
{
    private PDO $a;
    private InvitationService $first;
    private InvitationService $second;

    protected function setUp(): void
    {
        $dsn = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? (getenv('PHPUNIT_PG_DSN') ?: ''));
        if ($dsn === '') {
            self::markTestSkipped('Needs PostgreSQL: two connections that write at the same time.');
        }
        $this->a = SchemaFromMigrations::make(true);
        $place = $this->a->query('SELECT current_database() AS db, current_schema() AS schema');
        self::assertNotFalse($place);
        $at = $place->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($at);
        $b = new PDO(
            (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $at['db'], $dsn),
            (string) ($_ENV['PHPUNIT_PG_USER'] ?? (getenv('PHPUNIT_PG_USER') ?: 'whity')),
            (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? (getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev')),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $b->exec('SET search_path TO "' . $at['schema'] . '", public');
        $b->exec("SET lock_timeout = '300ms'");

        $this->a->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->a->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (200, 'baker', '', 1, NOW())");
        SchemaFromMigrations::syncSequences($this->a);
        $this->first = $this->service($this->a);
        $this->second = $this->service($b);
        (new EntitlementService(new TenantEntitlementRepository($this->a)))->set(1, 'members.max', '1');
        $this->settings($this->a)->setGlobal(SettingsRegistry::SEATS_ENFORCEMENT, 'block');
    }

    protected function tearDown(): void
    {
        if (isset($this->a) && $this->a->inTransaction()) {
            $this->a->rollBack();
        }
    }

    public function testTheLastPlaceIsTakenOnce(): void
    {
        // Two were invited while there was room for both.
        $sara = $this->first->invite(1, 'sara@example.test', 200)['token'];
        $omar = $this->first->invite(1, 'omar@example.test', 200)['token'];

        $this->a->beginTransaction();
        self::assertSame(InvitationService::ACCEPT_JOINED, $this->first->accept($sara, 'x')['result']);
        try {
            $this->second->accept($omar, 'x');
            self::fail('it did not wait for the place being taken');
        } catch (\PDOException $e) {
            self::assertSame('55P03', $e->getCode(), $e->getMessage()); // lock_not_available
        }
        $this->a->commit();

        self::assertSame(InvitationService::ACCEPT_SEAT_LIMIT, $this->second->accept($omar, 'x')['result']);
        self::assertSame([1, 1, 0], $this->numbers(), 'one member, one invitation still waiting, no account for whoever stayed outside');
    }

    /** If the first one is not in after all, the place is still there. */
    public function testThePlaceIsFreeAgainWhenTheFirstIsUndone(): void
    {
        $sara = $this->first->invite(1, 'sara@example.test', 200)['token'];
        $omar = $this->first->invite(1, 'omar@example.test', 200)['token'];
        $this->a->beginTransaction();
        $this->first->accept($sara, 'x');
        $this->a->rollBack();

        self::assertSame(InvitationService::ACCEPT_JOINED, $this->second->accept($omar, 'x')['result']);
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function numbers(): array
    {
        $rows = $this->a->query(
            "SELECT (SELECT COUNT(*) FROM memberships WHERE tenant_id = 1) AS members,
                    (SELECT COUNT(*) FROM invitations WHERE status = 'pending') AS waiting,
                    (SELECT COUNT(*) FROM profile_emails WHERE email = 'omar@example.test') AS accounts"
        );
        self::assertNotFalse($rows);
        $row = $rows->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return [(int) $row['members'], (int) $row['waiting'], (int) $row['accounts']];
    }

    private function service(PDO $db): InvitationService
    {
        $service = new InvitationService($db, new ProfileProvisioner($db));
        $service->useSeats(new SeatService($db, new EntitlementService(new TenantEntitlementRepository($db)), $this->settings($db)));

        return $service;
    }

    private function settings(PDO $db): SettingsService
    {
        return new SettingsService(new GlobalSettingsRepository($db), new TenantSettingsRepository($db));
    }
}
