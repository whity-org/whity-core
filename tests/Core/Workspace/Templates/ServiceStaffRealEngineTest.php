<?php

declare(strict_types=1);

namespace Tests\Core\Workspace\Templates;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Calendar\CalendarRepository;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Workspace\Templates\ServiceStaff;
use Whity\Core\Workspace\Templates\TemplateRuns;
use Whity\Sdk\Hooks\Events;

/** Someone invited to serve customers can be booked the moment they join. */
final class ServiceStaffRealEngineTest extends TestCase
{
    private const BAKERY = 1;
    private const OTHER = 2;
    private const AMRO = 7;
    private const AWSS = 8;
    private const SERVING = 31;

    private PDO $pdo;
    private HookManager $hooks;
    private CalendarRepository $calendar;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name) VALUES (0, 'system')");
        $this->pdo->exec("INSERT INTO tenants (id, name) VALUES (1, 'example-bakery'), (2, 'example-florist')");
        $person = $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                             VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $person->execute([self::AMRO, 'Amro Saleh']);
        $person->execute([self::AWSS, 'Awss Haddad']);
        $this->calendar = new CalendarRepository($this->pdo);
        $this->calendar->updateStaff(self::BAKERY, self::AMRO, true, null);
        $this->calendar->replaceHours(self::BAKERY, self::AMRO, [['weekday' => 6, 'start_time' => '10:00', 'end_time' => '20:00']]);
        $this->pdo->exec("INSERT INTO calendar_services (id, tenant_id, name, duration_minutes) VALUES (5, 1, '{\"en\":\"Cake order\"}', 15), (6, 1, '{\"en\":\"Tasting\"}', 30)");
        (new ServiceRepository($this->pdo))->replaceStaff(self::BAKERY, 5, [self::AMRO]);

        (new TemplateRuns($this->pdo))->start(self::BAKERY, 'bakery', null, 1, self::AMRO);
        $this->hooks = new HookManager();
        $staff = new ServiceStaff($this->pdo, $this->hooks);
        $staff->register();
        $staff->remember(self::BAKERY, 'bakery', self::SERVING);
    }

    public function testTheyStartWithTheHoursAndServicesOfWhoeverSetItUp(): void
    {
        $this->joins(self::BAKERY, self::SERVING);

        self::assertSame([self::AMRO => true, self::AWSS => true], array_column($this->calendar->listStaff(self::BAKERY), 'bookable', 'profile_id'));
        self::assertSame([['weekday' => 6, 'start_time' => '10:00', 'end_time' => '20:00']], array_map(
            static fn (array $h): array => ['weekday' => $h['weekday'], 'start_time' => substr($h['start_time'], 0, 5), 'end_time' => substr($h['end_time'], 0, 5)],
            $this->calendar->hours(self::BAKERY, self::AWSS),
        ));
        $by = array_column((new ServiceRepository($this->pdo))->list(self::BAKERY), 'staff_profile_ids', 'id');
        self::assertEqualsCanonicalizing([self::AMRO, self::AWSS], $by[5]);
        self::assertSame([], $by[6], 'Only what they themselves provide');

        $own = [['weekday' => 1, 'start_time' => '12:00', 'end_time' => '16:00']];
        $this->calendar->replaceHours(self::BAKERY, self::AWSS, $own);
        $this->joins(self::BAKERY, self::SERVING);
        self::assertSame(1, $this->calendar->hours(self::BAKERY, self::AWSS)[0]['weekday'], 'Joining again leaves their own hours alone');
    }

    public function testNobodyElseIsPutOnTheCalendar(): void
    {
        $this->joins(self::BAKERY, 99);
        $this->joins(self::OTHER, self::SERVING);

        self::assertSame([self::AMRO], array_column($this->calendar->listStaff(self::BAKERY), 'profile_id'));
        self::assertSame([], $this->calendar->listStaff(self::OTHER));
    }

    private function joins(int $tenantId, int $roleId): void
    {
        $this->hooks->dispatch(Events::USER_MEMBERSHIP_ADDED, ['profile_id' => self::AWSS, 'tenant_id' => $tenantId, 'membership_id' => 3, 'role_id' => $roleId]);
    }
}
