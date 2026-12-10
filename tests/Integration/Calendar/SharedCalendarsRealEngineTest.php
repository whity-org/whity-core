<?php

declare(strict_types=1);

namespace Tests\Integration\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\SharedCalendarApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\BookingService;
use Whity\Core\Calendar\CalendarRepository;
use Whity\Core\Calendar\Interval;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\Calendar\ViewPreferences;
use Whity\Core\Calendar\Shared\Closures;
use Whity\Core\Calendar\Shared\SharedCategories;
use Whity\Core\Calendar\Shared\SharedEvents;
use Whity\Core\Calendar\Shared\WorkingDays;
use Whity\Core\Hours\OpeningHours;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Ou\OuReachResolver;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\ResourceRoleAssignmentRepository;
use Whity\Core\RBAC\ResourceTypeRegistry;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Sdk\Hours\OpeningHours as Subjects;

/**
 * The shared calendars against the real schema, through their API (WHIT-1565,
 * design section 49, SH.1–SH.11): the workspace's and each unit's calendar,
 * who sees and who posts, categories, closures, and what closures close:
 * bookings, opening hours and working days.
 *
 * Example University (tenant 1) is in Amman. The Faculty of Engineering (1)
 * has two departments, Civil (2) and Electrical (3). Weekends are Friday and
 * Saturday.
 */
final class SharedCalendarsRealEngineTest extends TestCase
{
    /** Runs the workspace: calendar:shared_manage. */
    private const AMRO = 11;
    /** Staff in Civil: reads only. */
    private const AWSS = 12;
    /** The dean's office, at the faculty, with calendar:unit_post. */
    private const AHMAD = 13;
    /** Electrical, with calendar:unit_post. */
    private const IBRAHIM = 14;
    /** Staff with no unit. */
    private const EMAD = 15;

    private const FACULTY = 1;
    private const CIVIL = 2;
    private const ELECTRICAL = 3;

    private PDO $pdo;
    private InventoryDb $db;
    private SharedCalendarApiHandler $api;
    private Closures $closures;
    private int $actor = self::AMRO;
    private int $tenant = 1;
    /** @var list<string> */
    private array $audited = [];

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example University', 'example-university'), (2, 'Other Bakery', 'other-bakery')");
        foreach ([11 => 'Amro Saleh', 12 => 'Awss Haddad', 13 => 'Ahmad Khalil', 14 => 'Ibrahim Mansour', 15 => 'Emad Nasser', 21 => 'Someone Else'] as $id => $name) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                              VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        }
        $this->pdo->exec(
            "INSERT INTO organizational_units (id, tenant_id, parent_id, name, slug) VALUES
             (1, 1, NULL, 'Faculty of Engineering', 'engineering'),
             (2, 1, 1, 'Civil Engineering', 'civil'),
             (3, 1, 1, 'Electrical Engineering', 'electrical'),
             (9, 2, NULL, 'Other branch', 'other')"
        );
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES
            (101, 'runs', '', 1, CURRENT_TIMESTAMP), (102, 'staff', '', 1, CURRENT_TIMESTAMP), (103, 'office', '', 1, CURRENT_TIMESTAMP), (201, 'staff', '', 2, CURRENT_TIMESTAMP)");
        $grant = "INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT %d, id, CURRENT_TIMESTAMP FROM permissions WHERE name = '%s'";
        foreach ([
            [101, CorePermissions::CALENDAR_READ], [101, CorePermissions::SETTINGS_WRITE],
            [102, CorePermissions::CALENDAR_READ],
            [103, CorePermissions::CALENDAR_READ], [103, CorePermissions::CALENDAR_UNIT_POST],
            [201, CorePermissions::CALENDAR_READ], [201, CorePermissions::CALENDAR_SHARED_MANAGE],
        ] as [$role, $permission]) {
            $this->pdo->exec(sprintf($grant, $role, $permission));
        }
        // Migration 422 gave calendar:shared_manage to the roles holding settings:write
        // when it ran; this role was made after, so it is granted the same way.
        $this->pdo->exec(sprintf($grant, 101, CorePermissions::CALENDAR_SHARED_MANAGE));
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, kind, created_at) VALUES
            (11, 1, 101, NULL, 'active', 'member', CURRENT_TIMESTAMP),
            (12, 1, 102, 2, 'active', 'member', CURRENT_TIMESTAMP),
            (13, 1, 103, 1, 'active', 'member', CURRENT_TIMESTAMP),
            (14, 1, 103, 3, 'active', 'member', CURRENT_TIMESTAMP),
            (15, 1, 102, NULL, 'active', 'member', CURRENT_TIMESTAMP),
            (21, 2, 201, NULL, 'active', 'member', CURRENT_TIMESTAMP)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->db = new InventoryDb($this->pdo);
        $categories = new SharedCategories($this->db);
        $zone = static fn (int $tenantId): DateTimeZone => new DateTimeZone('Asia/Amman');
        $this->closures = new Closures($this->db);
        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $pdo = $this->pdo;
        $audit = $this->createStub(AuditLoggerInterface::class);
        $audit->method('record')->willReturnCallback(function (string $action, array $context = []): void {
            $this->audited[] = $action . ' ' . ($context['metadata']['name'] ?? '');
        });
        $this->api = new SharedCalendarApiHandler(
            $this->db,
            $categories,
            new SharedEvents($this->db, $categories, $zone),
            $this->closures,
            new WorkingDays($this->closures, static fn (int $tenantId): array => [5, 6]),
            new OuReachResolver($this->pdo, new ResourceRoleAssignmentRepository($this->pdo, new ResourceTypeRegistry())),
            new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry),
            $audit,
        );
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        $_GET = [];
    }

    // ── categories ───────────────────────────────────────────────────────

    public function testAWorkspaceStartsWithSevenCategoriesMadeOnce(): void
    {
        $first = $this->rows('categories');
        $again = $this->rows('categories');
        self::assertSame($first, $again);
        self::assertSame(['holiday', 'term', 'exam', 'deadline', 'meeting', 'ceremony', 'registration'], array_column($first, 'key'));
        self::assertSame(['ar' => 'عطلة أو إغلاق', 'en' => 'Holiday or closure'], $first[0]['names']);
        self::assertSame([true, false], [$first[0]['closes'], $first[1]['closes']]);
        self::assertSame(7, (int) $this->scalar('SELECT COUNT(*) FROM calendar_shared_categories WHERE tenant_id = 1'));
    }

    public function testOnlyThoseWhoManageChangeCategories(): void
    {
        $added = $this->ok('createCategory', ['names' => ['en' => 'Open day', 'ar' => 'يوم مفتوح'], 'colour' => 5]);
        self::assertSame([5, false, false], [$added['colour'], $added['closes'], $added['archived']]);
        $archived = $this->ok('updateCategory', ['archived' => true], ['id' => $added['id']]);
        self::assertTrue($archived['archived']);
        self::assertSame(['calendar.shared_category.created Open day', 'calendar.shared_category.changed Open day'], $this->audited);

        self::assertSame(422, $this->call('createCategory', ['names' => ['en' => 'Too bright'], 'colour' => 9])['status']);
        $this->actor = self::AHMAD;
        self::assertSame(403, $this->call('createCategory', ['names' => 'Mine'])['status']);
    }

    // ── who sees, who posts ──────────────────────────────────────────────

    public function testEveryMemberSeesTheWorkspaceCalendarButOnlyManagersPostToIt(): void
    {
        $event = $this->post(null, 'term', 'Fall semester', '2026-09-06', '2026-12-31');
        self::assertSame([null, false, true, 'Asia/Amman'], [$event['ou'], $event['is_closure'], $event['all_day'], $event['time_zone']]);

        foreach ([self::AWSS, self::EMAD, self::AHMAD] as $member) {
            $this->actor = $member;
            self::assertSame(['Fall semester'], $this->titles('2026-12-01', '2026-12-31'));
            self::assertFalse($this->ok('event', [], ['id' => $event['id']])['may_edit']);
        }
        $this->actor = self::AHMAD;
        self::assertSame(403, $this->call('createEvent', $this->eventBody(null, 'exam', 'Mine', '2026-12-10'))['status']);
        self::assertSame(403, $this->call('deleteEvent', [], ['id' => $event['id']], 'DELETE')['status']);
    }

    public function testAUnitsEventsShowBelowItAndToThoseWhoseReachIncludesIt(): void
    {
        $this->post(self::FACULTY, 'exam', 'Faculty finals', '2026-12-20', '2026-12-31');
        $this->post(self::CIVIL, 'meeting', 'Civil council', '2026-12-14');
        $this->post(self::ELECTRICAL, 'deadline', 'Electrical projects due', '2026-12-15');

        // Civil sees its faculty's and its own, not the other department's.
        $this->actor = self::AWSS;
        self::assertSame(['Civil council', 'Faculty finals'], $this->titles('2026-12-01', '2026-12-31'));
        $units = array_column($this->ok('calendars')['units'], 'id');
        sort($units);
        self::assertSame([self::FACULTY, self::CIVIL], $units);
        // The dean's office at the faculty sees every department.
        $this->actor = self::AHMAD;
        self::assertSame(['Civil council', 'Electrical projects due', 'Faculty finals'], $this->titles('2026-12-01', '2026-12-31'));
        // Someone with no unit sees only the workspace calendar.
        $this->actor = self::EMAD;
        self::assertSame([], $this->titles('2026-12-01', '2026-12-31'));
        self::assertSame(['units' => [], 'may_post' => false], array_intersect_key($this->ok('calendars'), ['units' => 0, 'may_post' => 0]));
        // A unit someone doesn't see is not found, not refused.
        $id = (int) $this->scalar("SELECT id FROM calendar_shared_events WHERE titles LIKE '%Electrical%'");
        $this->actor = self::AWSS;
        self::assertSame(404, $this->call('event', [], ['id' => $id])['status']);
    }

    public function testUnitsComeWithTheirNamesInEveryLanguage(): void
    {
        // WHIT-1582: the screens name units in the reader's language, for people
        // who can't list units themselves.
        $this->pdo->exec("UPDATE organizational_units SET name_language = 'en' WHERE tenant_id = 1");
        $this->pdo->exec("INSERT INTO localized_texts (tenant_id, entity_type, entity_id, field, language_code, value)
                          VALUES (1, 'ou', 2, 'name', 'ar', 'الهندسة المدنية'), (2, 'ou', 9, 'name', 'ar', 'not this workspace')");
        $this->post(self::CIVIL, 'meeting', 'Civil council', '2026-12-14');

        $this->actor = self::AWSS;
        $units = array_column($this->ok('calendars')['units'], 'names', 'id');
        self::assertSame(['en' => 'Civil Engineering', 'ar' => 'الهندسة المدنية'], $units[self::CIVIL]);
        self::assertSame(['en' => 'Faculty of Engineering'], $units[self::FACULTY]);

        $events = array_values($this->ok('events', [], [], 'GET', ['from' => '2026-12-01', 'to' => '2026-12-31']));
        self::assertCount(1, $events);
        self::assertIsArray($events[0]);
        self::assertSame(['id' => self::CIVIL, 'name' => 'Civil Engineering', 'names' => ['en' => 'Civil Engineering', 'ar' => 'الهندسة المدنية']], $events[0]['ou']);
    }

    public function testUnitPostReachesDownNeverUpOrAcross(): void
    {
        // The dean's office posts for the faculty and its departments.
        $this->actor = self::AHMAD;
        $faculty = $this->post(self::FACULTY, 'ceremony', 'Graduation', '2027-06-20');
        $civil = $this->post(self::CIVIL, 'meeting', 'Civil council', '2026-12-14');
        self::assertTrue($faculty['may_edit'] && $civil['may_edit']);
        self::assertSame(['workspace' => ['may_post' => false], 'may_post' => true, 'may_manage' => false], array_diff_key($this->ok('calendars'), ['units' => 0]));

        // Electrical posts for itself only.
        $this->actor = self::IBRAHIM;
        $this->post(self::ELECTRICAL, 'deadline', 'Projects due', '2026-12-15');
        self::assertSame(403, $this->call('createEvent', $this->eventBody(self::FACULTY, 'exam', 'Up', '2026-12-10'))['status']);
        self::assertSame(403, $this->call('createEvent', $this->eventBody(self::CIVIL, 'exam', 'Across', '2026-12-10'))['status']);
        self::assertSame(404, $this->call('updateEvent', ['titles' => 'Mine now'], ['id' => $civil['id']], 'PATCH')['status']);
        // Seeing the faculty's event is not posting to it.
        self::assertSame(403, $this->call('updateEvent', ['titles' => 'Mine now'], ['id' => $faculty['id']], 'PATCH')['status']);

        // A unit of another workspace is not one to post to.
        $this->actor = self::AMRO;
        self::assertSame(422, $this->call('createEvent', $this->eventBody(9, 'exam', 'Elsewhere', '2026-12-10'))['status']);
    }

    public function testChangingAndDeletingAreAudited(): void
    {
        $event = $this->post(self::CIVIL, 'meeting', 'Civil council', '2026-12-14', null, ['all_day' => false, 'start_time' => '10:00', 'end_time' => '11:30', 'notes' => ['en' => 'Room 4', 'ar' => 'الغرفة 4']]);
        self::assertSame(['2026-12-14T07:00:00Z', '2026-12-14T08:30:00Z'], [$event['starts_at'], $event['ends_at']]);
        $moved = $this->ok('updateEvent', ['start_date' => '2026-12-15', 'titles' => ['en' => 'Civil council', 'ar' => 'مجلس القسم']], ['id' => $event['id']], 'PATCH');
        self::assertSame(['2026-12-15', '2026-12-15', '10:00', ['ar' => 'الغرفة 4', 'en' => 'Room 4']], [$moved['start_date'], $moved['end_date'], $moved['start_time'], $moved['notes']]);
        $this->ok('deleteEvent', [], ['id' => $event['id']], 'DELETE');
        self::assertSame(['calendar.shared_event.created Civil council', 'calendar.shared_event.changed Civil council', 'calendar.shared_event.deleted Civil council'], $this->audited);
    }

    public function testWhatAnEventRefuses(): void
    {
        self::assertSame('end_date', $this->call('createEvent', $this->eventBody(null, 'term', 'Backwards', '2026-12-10', '2026-12-01'))['body']['details']['field'] ?? null);
        self::assertSame('end_date', $this->call('createEvent', $this->eventBody(null, 'term', 'Too long', '2026-01-01', '2027-01-02'))['body']['details']['field'] ?? null);
        self::assertSame('end_time', $this->call('createEvent', $this->eventBody(null, 'meeting', 'Ends first', '2026-12-10', null, ['all_day' => false, 'start_time' => '10:00', 'end_time' => '09:00']))['body']['details']['field'] ?? null);
        // A closure is whole days.
        self::assertSame('all_day', $this->call('createEvent', $this->eventBody(null, 'holiday', 'Half day', '2026-12-10', null, ['all_day' => false, 'start_time' => '12:00', 'end_time' => '17:00']))['body']['details']['field'] ?? null);
        self::assertSame('titles', $this->call('createEvent', $this->eventBody(null, 'term', '', '2026-12-10'))['body']['details']['field'] ?? null);
        self::assertSame(422, $this->call('events', [], [], 'GET', ['from' => '2026-01-01', 'to' => '2027-12-31'])['status']);
    }

    // ── closures ─────────────────────────────────────────────────────────

    public function testAClosureClosesItsUnitAndEveryUnitBelowIt(): void
    {
        $this->post(null, 'holiday', ['en' => 'Christmas', 'ar' => 'عيد الميلاد'], '2026-12-25');
        $this->post(self::FACULTY, 'holiday', 'Faculty retreat', '2026-12-21', '2026-12-22');
        $this->post(self::CIVIL, 'holiday', 'Civil building works', '2026-12-23');
        $this->post(null, 'exam', 'Not a closure', '2026-12-24');

        $days = static fn (array $closed): array => array_combine(array_keys($closed), array_map(static fn (array $c): string => $c['titles']['en'], $closed));
        self::assertSame(['2026-12-25' => 'Christmas'], $days($this->closures->days(1, null, '2026-12-01', '2026-12-31')));
        self::assertSame(['2026-12-21' => 'Faculty retreat', '2026-12-22' => 'Faculty retreat', '2026-12-25' => 'Christmas'], $days($this->closures->days(1, self::ELECTRICAL, '2026-12-01', '2026-12-31')));
        self::assertSame(['2026-12-21' => 'Faculty retreat', '2026-12-22' => 'Faculty retreat', '2026-12-23' => 'Civil building works', '2026-12-25' => 'Christmas'], $days($this->closures->days(1, self::CIVIL, '2026-12-01', '2026-12-31')));
        // The faculty is not closed by one department's works.
        self::assertArrayNotHasKey('2026-12-23', $this->closures->days(1, self::FACULTY, '2026-12-01', '2026-12-31'));

        $this->actor = self::AWSS;
        self::assertSame(['2026-12-21', '2026-12-22', '2026-12-23', '2026-12-25'], array_column($this->ok('closedDays', [], [], 'GET', ['from' => '2026-12-01', 'to' => '2026-12-31', 'ou_id' => (string) self::CIVIL]), 'date'));
        // A unit's closed days are asked about only by those who see it.
        self::assertSame(404, $this->call('closedDays', [], [], 'GET', ['from' => '2026-12-01', 'to' => '2026-12-31', 'ou_id' => (string) self::ELECTRICAL])['status']);
        // Another workspace has its own.
        self::assertSame([], $this->closures->days(2, null, '2026-12-01', '2026-12-31'));
    }

    public function testACategoryThatStopsClosingOpensItsDays(): void
    {
        $this->post(null, 'holiday', 'Founders day', '2026-12-16');
        $holiday = $this->rows('categories')[0];
        self::assertCount(1, $this->closures->days(1, null, '2026-12-16', '2026-12-16'));
        $this->ok('updateCategory', ['closes' => false], ['id' => $holiday['id']]);
        self::assertSame([], $this->closures->days(1, null, '2026-12-16', '2026-12-16'));
    }

    public function testWorkingDaysSkipTheWeekendAndClosures(): void
    {
        // Sunday 13 to Saturday 26 December 2026; Friday and Saturday are the weekend.
        $this->post(null, 'holiday', 'Christmas', '2026-12-25');
        $this->post(self::CIVIL, 'holiday', 'Civil building works', '2026-12-16', '2026-12-17');

        $count = $this->ok('workingDays', [], [], 'GET', ['from' => '2026-12-13', 'to' => '2026-12-26']);
        self::assertSame(10, $count['working_days']);
        self::assertSame(['date' => '2026-12-18', 'working' => false, 'why' => 'weekend', 'closure' => null], $count['days'][5]);
        $this->actor = self::AWSS;
        self::assertSame(8, $this->ok('workingDays', [], [], 'GET', ['from' => '2026-12-13', 'to' => '2026-12-26', 'ou_id' => (string) self::CIVIL])['working_days']);

        // "Within 5 working days" of Tuesday 15 December.
        self::assertSame('2026-12-22', $this->ok('addWorkingDays', [], [], 'GET', ['from' => '2026-12-15', 'days' => '5'])['date']);
        self::assertSame('2026-12-24', $this->ok('addWorkingDays', [], [], 'GET', ['from' => '2026-12-15', 'days' => '5', 'ou_id' => (string) self::CIVIL])['date']);
        // 0 is the day itself when it works, else the next working day.
        self::assertSame('2026-12-15', $this->ok('addWorkingDays', [], [], 'GET', ['from' => '2026-12-15', 'days' => '0'])['date']);
        self::assertSame('2026-12-27', $this->ok('addWorkingDays', [], [], 'GET', ['from' => '2026-12-25', 'days' => '0'])['date']);
        self::assertSame(422, $this->call('addWorkingDays', [], [], 'GET', ['from' => '2026-12-15', 'days' => 'five'])['status']);
    }

    // ── what closures close ──────────────────────────────────────────────

    public function testAClosedDayHasNoFreeTimesForTheStaffOfThatBranch(): void
    {
        $now = new DateTimeImmutable('2026-11-15 04:00:00', new DateTimeZone('UTC'));
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $settings->setTenant(1, 'timezone', 'Asia/Amman');
        $settings->setTenant(1, 'calendar.min_notice_minutes', '60');
        $settings->setTenant(1, 'calendar.slot_step_minutes', '60');
        $calendar = new CalendarRepository($this->pdo);
        $services = new ServiceRepository($this->pdo);
        $booking = new BookingService($this->pdo, $calendar, $services, new BookingRepository($this->pdo), $settings, null, clock: static fn (): DateTimeImmutable => $now);
        $booking->setClosures($this->closures);
        $advice = $services->insert(1, [
            'name' => ['en' => 'Advising', 'ar' => 'إرشاد'], 'description' => [],
            'duration_minutes' => 60, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0,
            'price_minor' => 0, 'currency' => 'USD', 'bookable_online' => true, 'active' => true, 'sort_order' => 0,
        ]);
        $services->replaceStaff(1, $advice, [self::AWSS, self::EMAD]);
        foreach ([self::AWSS, self::EMAD] as $person) {
            $calendar->ensureStaff(1, $person);
            $calendar->replaceHours(1, $person, array_map(static fn (int $day): array => ['weekday' => $day, 'start_time' => '09:00', 'end_time' => '12:00'], [7, 1, 2, 3, 4]));
        }
        $this->pdo->exec('UPDATE calendar_staff SET unit_id = 2 WHERE tenant_id = 1 AND profile_id = 12');

        $this->post(self::FACULTY, 'holiday', 'Faculty retreat', '2026-11-16');
        $this->post(null, 'holiday', 'Founders day', '2026-11-17');

        $who = static fn (string $day): array => array_values(array_unique(array_merge(...array_map(
            static fn (array $slot): array => $slot['profile_ids'],
            $booking->availability(1, $advice, null, Interval::fromApi($day . 'T00:00:00+03:00') ?? $now, Interval::fromApi($day . 'T23:59:00+03:00') ?? $now),
        ))));
        // Monday: the faculty is closed, so Civil's Awss is too; Emad has no branch.
        self::assertSame([self::EMAD], $who('2026-11-16'));
        // Tuesday: the whole workspace is closed.
        self::assertSame([], $who('2026-11-17'));
        // Wednesday: both.
        $wednesday = $who('2026-11-18');
        sort($wednesday);
        self::assertSame([self::AWSS, self::EMAD], $wednesday);
    }

    public function testClosuresCloseTheHoursInForceButNotTheHoursTyped(): void
    {
        $hours = new OpeningHours($this->db, static fn (int $tenantId): DateTimeZone => new DateTimeZone('Asia/Amman'), [
            Subjects::WORKSPACE => static fn (int $tenantId, int $id): bool => $id === 0,
            Subjects::BRANCH => fn (int $tenantId, int $id): bool => $this->db->one('SELECT id FROM organizational_units WHERE tenant_id = :t AND id = :id', [':t' => $tenantId, ':id' => $id]) !== null,
        ], $this->closures);
        $weekly = array_map(static fn (int $day): array => ['weekday' => $day, 'opens' => '08:00', 'closes' => '16:00'], [1, 2, 3, 4, 7]);
        $hours->replace(1, Subjects::WORKSPACE, 0, ['weekly' => $weekly]);
        $hours->replace(1, Subjects::BRANCH, self::CIVIL, ['weekly' => $weekly]);

        // A Monday and the Tuesday after it, a week or two from now: both open days.
        $monday = (new DateTimeImmutable('today', new DateTimeZone('Asia/Amman')))->modify('+7 days')->modify('next monday');
        $soon = $monday->format('Y-m-d');
        $later = $monday->modify('+1 day')->format('Y-m-d');
        $this->post(null, 'holiday', 'Founders day', $soon);
        $this->post(self::FACULTY, 'holiday', 'Faculty retreat', $later);

        // The workspace is closed on its own closure, not on the faculty's.
        self::assertSame([], $hours->of(1, Subjects::WORKSPACE)->on($soon));
        self::assertSame([['opens' => '08:00', 'closes' => '16:00']], $hours->of(1, Subjects::WORKSPACE)->on($later));
        self::assertSame([$soon, $later], array_column($hours->closures(1, Subjects::BRANCH, self::CIVIL), 'date'));
        self::assertSame([], $hours->of(1, Subjects::BRANCH, self::CIVIL)->on($later));
        self::assertSame(['en' => 'Faculty retreat'], $hours->of(1, Subjects::BRANCH, self::CIVIL)->dates()[1]['note']);
        // What was typed is left as it is.
        self::assertSame([], $hours->own(1, Subjects::BRANCH, self::CIVIL)->dates());
        // A branch with no hours of its own has the workspace's, and its own closures.
        self::assertSame([], $hours->of(1, Subjects::BRANCH, self::ELECTRICAL)->on($later));
        // Hours nobody wrote mean always open, and stay so.
        $hours->replace(1, Subjects::WORKSPACE, 0, ['weekly' => []]);
        self::assertFalse($hours->of(1, Subjects::WORKSPACE)->isSet());
    }

    // ── helpers ──────────────────────────────────────────────────────────

    public function testThePanelRemembersUntickedSharedCalendarsWithZeroForTheWorkspace(): void
    {
        $clean = ViewPreferences::clean(['hidden_calendars' => [0, 12, 12, -1, 'x', 7]]);
        self::assertSame([0, 12, 7], $clean['hidden_calendars']);
        self::assertArrayNotHasKey('hidden_calendars', ViewPreferences::clean(['hidden_calendars' => 'all']));
    }

    /**
     * @param array<string, string>|string $titles
     * @param array<string, mixed> $more
     * @return array<string, mixed>
     */
    private function post(?int $ou, string $category, array|string $titles, string $start, ?string $end = null, array $more = []): array
    {
        return $this->ok('createEvent', $this->eventBody($ou, $category, $titles, $start, $end, $more));
    }

    /**
     * @param array<string, string>|string $titles
     * @param array<string, mixed> $more
     * @return array<string, mixed>
     */
    private function eventBody(?int $ou, string $category, array|string $titles, string $start, ?string $end = null, array $more = []): array
    {
        $saved = $this->actor;
        $this->actor = self::AMRO;
        $categories = array_column($this->ok('categories'), 'id', 'key');
        $this->actor = $saved;

        return ['ou_id' => $ou, 'category_id' => $categories[$category], 'titles' => $titles, 'start_date' => $start, 'end_date' => $end] + $more;
    }

    /** @return list<string> the English titles of the events seen */
    private function titles(string $from, string $to): array
    {
        $titles = array_map(static fn (array $e): string => $e['titles']['en'], $this->ok('events', [], [], 'GET', ['from' => $from, 'to' => $to]));
        sort($titles);

        return $titles;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $method): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->ok($method);

        return $rows;
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, int|string> $params
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function ok(string $method, array $data = [], array $params = [], string $verb = 'POST', array $query = []): array
    {
        $answer = $this->call($method, $data, $params, $verb, $query);
        self::assertContains($answer['status'], [200, 201], (string) json_encode($answer['body']));

        return $answer['body']['data'];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, int|string> $params
     * @param array<string, string> $query
     * @return array{status: int, body: array<string, mixed>}
     */
    private function call(string $method, array $data = [], array $params = [], string $verb = 'POST', array $query = []): array
    {
        TenantContext::reset();
        TenantContext::setTenantId($this->tenant);
        $_GET = $query;
        $request = new Request($data === [] && $verb === 'POST' ? 'GET' : $verb, '/api/v1/calendar/shared', ['Content-Type' => 'application/json'], $data === [] ? '' : (string) json_encode($data));
        $request->user = (object) ['profile_id' => $this->actor];
        $response = $params === [] ? $this->api->{$method}($request) : $this->api->{$method}($request, array_map(strval(...), $params));
        $body = json_decode($response->getBody(), true);
        $_GET = [];

        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }
}
