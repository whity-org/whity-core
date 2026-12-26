<?php

declare(strict_types=1);

namespace Tests\Integration\Calendar;

use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\Actor;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\BookingService;
use Whity\Core\Calendar\CalendarRepository;
use Whity\Core\Calendar\EventPlace;
use Whity\Core\Calendar\Interval;
use Whity\Core\Calendar\OutsideSyncs;
use Whity\Core\Calendar\PersonCalendars;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\Plugin\HostWorkspaceCalendar;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Database\Database;
use Whity\Sdk\Calendar\CalendarRefused;
use Whity\Sdk\Calendar\OutsideEvent;
use Whity\Sdk\Calendar\WorkspaceCalendar;
use Whity\Sdk\Http\Request;

/**
 * SDK 1.284 against the real schema: a sync plugin reads one person's calendar,
 * keeps outside events on it and changes that person's own events, and never
 * reaches another person, another workspace or another plugin's events.
 */
final class PersonCalendarSdkRealEngineTest extends TestCase
{
    private const HERE = 1;
    private const THERE = 2;
    private const AMRO = 11;
    private const AWSS = 12;
    private const IBRAHIM = 14;   // a customer
    private const EMAD = 15;      // staff of the other workspace

    private PDO $pdo;
    private CalendarRepository $calendar;
    private BookingService $service;
    private PersonCalendars $people;
    /** @var array<int, bool> */
    private array $mayWrite = [self::AMRO => true, self::AWSS => true, self::EMAD => true];
    /** @var array<int, bool> */
    private array $left = [];
    /** @var array<int, bool> */
    private array $mayNotRead = [];
    private OutsideSyncs $syncs;
    private ?\Closure $meanwhile = null;
    /** @var list<array{string, array<string, mixed>}> */
    private array $noted = [];
    /** @var array<string, true> */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'staff', '', NULL, CURRENT_TIMESTAMP)");
        $people = [
            self::AMRO => ['Amro Saleh', self::HERE, 'member'],
            self::AWSS => ['Awss Haddad', self::HERE, 'member'],
            self::IBRAHIM => ['Ibrahim Mansour', self::HERE, 'customer'],
            self::EMAD => ['Emad Nasser', self::THERE, 'member'],
        ];
        foreach ($people as $id => [$name, $tenant, $kind]) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
            $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (?, ?, 901, 'active', ?, CURRENT_TIMESTAMP)")
                ->execute([$id, $tenant, $kind]);
        }
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->calendar = new CalendarRepository($this->pdo);
        $bookings = new BookingRepository($this->pdo);
        $this->service = new BookingService($this->pdo, $this->calendar, new ServiceRepository($this->pdo), $bookings, $settings, null);
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(
            fn (int $profileId, string $permission, int $tenantId): bool => match ($permission) {
                CorePermissions::CALENDAR_WRITE => $this->mayWrite[$profileId] ?? false,
                CorePermissions::CALENDAR_READ => !isset($this->mayNotRead[$profileId]),
                default => false,
            }
        );
        $roles->method('isWorkingHere')->willReturnCallback(
            function (int $profileId, int $tenantId): bool {
                if ($this->meanwhile !== null && $this->pdo->inTransaction()) {
                    [$do, $this->meanwhile] = [$this->meanwhile, null];
                    $do();
                }

                return !($this->left[$profileId] ?? false) && $this->calendar->isStaff($tenantId, $profileId);
            }
        );
        $audit = $this->createStub(AuditLoggerInterface::class);
        $audit->method('record')->willReturnCallback(function (string $action, array $options): void {
            $this->noted[] = [$action, $options];
        });
        $this->syncs = new OutsideSyncs($this->pdo, $audit);
        $this->people = new PersonCalendars($this->pdo, $this->service, $bookings, $this->calendar, $roles, $this->syncs);
    }

    protected function tearDown(): void
    {
        AuditContext::reset();
    }

    public function testAPersonsOwnEventIsReadWithItsGuestsRoomAndPlace(): void
    {
        $this->pdo->exec("INSERT INTO calendar_resources (id, tenant_id, name, created_at, updated_at) VALUES (5, 1, '{\"en\":\"Blue room\",\"ar\":\"الغرفة الزرقاء\"}', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $id = $this->event('Plan the week', '09:00', '10:00', place: new EventPlace(5, 'Second floor'), people: [self::AWSS], notes: 'Bring the list');

        $items = $this->for(self::HERE)->between(self::AMRO, self::at('00:00'), self::at('23:00'));

        self::assertCount(1, $items);
        $item = $items[0];
        self::assertSame(["event:{$id}", "event-{$id}-1@whity", 'event', 'Plan the week', 'Bring the list', 'Second floor', 'Blue room', ['Awss Haddad']], [
            $item->id, $item->uid, $item->kind, $item->title, $item->notes, $item->location, $item->room, $item->guests,
        ]);
        self::assertEquals(self::at('09:00'), $item->start);
        self::assertEquals(self::at('10:00'), $item->end);
        self::assertTrue($item->changeable && $item->busy && $item->confirmed);
        self::assertEquals($item, $this->for(self::HERE)->find(self::AMRO, $item->id));

        // The person invited reads it too, and can't change it.
        $invited = $this->for(self::HERE)->find(self::AWSS, $item->id);
        self::assertNotNull($invited);
        self::assertFalse($invited->changeable);
        $this->refused(CalendarRefused::NOT_CHANGEABLE, fn () => $this->for(self::HERE)->cancelOwn(self::AWSS, $invited->id, $invited->version));

        // Once declined it is off their calendar.
        $this->calendar->answerEvent(self::HERE, $id, self::AWSS, 'declined');
        self::assertSame([], $this->for(self::HERE)->between(self::AWSS, self::at('00:00'), self::at('23:00')));
        self::assertNull($this->for(self::HERE)->find(self::AWSS, $item->id));
    }

    public function testABookingIsReadAndNeverChanged(): void
    {
        $this->pdo->exec("INSERT INTO calendar_services (id, tenant_id, name, duration_minutes, created_at, updated_at) VALUES (3, 1, '{\"en\":\"Haircut\",\"ar\":\"قص شعر\"}', 30, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO calendar_bookings (id, tenant_id, service_id, profile_id, customer_name, customer_email, customer_phone, customer_note, starts_at, ends_at, blocks_from, blocks_until, status, source, created_at, updated_at)
                          VALUES (7, 1, 3, 11, 'Lina Odeh', 'lina@example.com', '0790000000', 'Short', '2026-11-24 12:00:00', '2026-11-24 12:30:00', '2026-11-24 12:00:00', '2026-11-24 12:30:00', 'confirmed', 'staff', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");

        $item = $this->for(self::HERE)->find(self::AMRO, 'booking:7');

        self::assertNotNull($item);
        self::assertSame(['booking-7-1@whity', 'booking', 'Haircut', ''], [$item->uid, $item->kind, $item->title, $item->notes]);
        self::assertFalse($item->changeable);
        $this->refused(CalendarRefused::NOT_CHANGEABLE, fn () => $this->for(self::HERE)->cancelOwn(self::AMRO, 'booking:7', $item->version));
        self::assertNull($this->for(self::HERE)->find(self::AWSS, 'booking:7'), "somebody else's booking");

        // A service without a name: Whity's own calendar then shows the customer's. A plugin gets "Busy".
        $this->pdo->exec("UPDATE calendar_services SET name = '{}' WHERE id = 3");
        $bare = $this->for(self::HERE)->find(self::AMRO, 'booking:7');
        self::assertSame('Busy', $bare?->title);
        foreach ([$item, $bare] as $given) {
            self::assertDoesNotMatchRegularExpression('/Lina|lina|Short|0790000000/', print_r($given, true), 'nothing of the customer reaches a plugin');
        }
    }

    public function testOutsideEventsAreKeptUpdatedAndRemovedByReferenceAndNeverReadBack(): void
    {
        $calendar = $this->for(self::HERE);
        $event = new OutsideEvent('c1:abc', 'Dentist', self::at('09:00'), self::at('10:00'), notes: 'Bring the X-ray', location: 'Clinic');

        self::assertTrue($calendar->keepOutside(self::AMRO, $event));
        self::assertFalse($calendar->keepOutside(self::AMRO, $event), 'the same again changes nothing');
        self::assertTrue($calendar->keepOutside(self::AMRO, new OutsideEvent('c1:abc', '', self::at('00:00'), self::at('00:00')->modify('+1 day'), true, false)));

        $kept = $this->calendar->listEvents(self::HERE, [self::AMRO], self::at('00:00'), self::at('23:00'));
        self::assertCount(1, $kept);
        self::assertSame(['external', 'Busy', '', '', true, false, 'sync:c1:abc'], [
            $kept[0]['kind'], $kept[0]['title'], $kept[0]['notes'], $kept[0]['location'], $kept[0]['all_day'], $kept[0]['busy'], $kept[0]['external_ref'],
        ]);
        self::assertSame([], $calendar->between(self::AMRO, self::at('00:00'), self::at('23:00')), 'an outside event never goes out again');
        self::assertNull($calendar->find(self::AMRO, 'external:' . $kept[0]['id']));

        $calendar->keepOutside(self::AMRO, new OutsideEvent('c1:b', 'Gym', self::at('11:00'), self::at('12:00')));
        self::assertSame(['c1:abc', 'c1:b'], $calendar->outsideRefs(self::AMRO));
        self::assertSame(['c1:b'], $calendar->outsideRefs(self::AMRO, 'c1:abc'));
        self::assertSame(['c1:abc'], $calendar->outsideRefs(self::AMRO, '', 1));

        self::assertTrue($calendar->removeOutside(self::AMRO, 'c1:abc'));
        self::assertFalse($calendar->removeOutside(self::AMRO, 'c1:abc'));
        self::assertSame(['c1:b'], $calendar->outsideRefs(self::AMRO));
    }

    public function testAChangeMadeOutsideChangesThePersonsOwnEventAndNothingElseOfIt(): void
    {
        $id = $this->event('Plan the week', '09:00', '10:00', place: new EventPlace(null, 'Office'), people: [self::AWSS], notes: 'Bring the list');
        $calendar = $this->for(self::HERE);
        $read = $calendar->find(self::AMRO, "event:{$id}") ?? self::fail('not read');

        $changed = $calendar->changeOwn(self::AMRO, $read->id, $read->version, title: 'Plan the month', start: self::at('13:00'), end: self::at('14:30'));

        self::assertSame(['Plan the month', 'Bring the list', 'Office', ['Awss Haddad']], [$changed->title, $changed->notes, $changed->location, $changed->guests]);
        self::assertEquals([self::at('13:00'), self::at('14:30')], [$changed->start, $changed->end]);
        self::assertNotSame($read->version, $changed->version);

        // Based on what was read before somebody changed it here: refused.
        $this->refused(CalendarRefused::CHANGED, fn () => $calendar->changeOwn(self::AMRO, $read->id, $read->version, title: 'Late'));
        $this->refused(CalendarRefused::CHANGED, fn () => $calendar->cancelOwn(self::AMRO, $read->id, $read->version));
        $this->refused(CalendarRefused::INVALID, fn () => $calendar->changeOwn(self::AMRO, $read->id, $changed->version, end: self::at('12:00')));

        // Somebody who may no longer write here can't through the plugin either.
        $this->mayWrite[self::AMRO] = false;
        $this->refused(CalendarRefused::FORBIDDEN, fn () => $calendar->cancelOwn(self::AMRO, $read->id, $changed->version));
        $this->mayWrite[self::AMRO] = true;

        $calendar->cancelOwn(self::AMRO, $read->id, $changed->version);
        self::assertNull($calendar->find(self::AMRO, $read->id));
        $this->refused(CalendarRefused::NOT_FOUND, fn () => $calendar->cancelOwn(self::AMRO, $read->id, $changed->version));
    }

    public function testMeetingsAndTimeOffAreReadAndNotChanged(): void
    {
        foreach ([CalendarRepository::KIND_MEETING, CalendarRepository::KIND_TIME_OFF] as $kind) {
            $id = $this->event('Board', '09:00', '10:00', kind: $kind);
            $item = $this->for(self::HERE)->find(self::AMRO, "{$kind}:{$id}") ?? self::fail("{$kind} not read");
            self::assertFalse($item->changeable);
            $this->refused(CalendarRefused::NOT_CHANGEABLE, fn () => $this->for(self::HERE)->changeOwn(self::AMRO, $item->id, $item->version, title: 'x'));
            self::assertNull($this->for(self::HERE)->find(self::AMRO, "event:{$id}"), 'under another kind it is not there');
        }
    }

    public function testAnotherWorkspaceSeesAndChangesNothing(): void
    {
        $id = $this->event('Plan the week', '09:00', '10:00');
        $here = $this->for(self::HERE);
        $there = $this->for(self::THERE);
        $item = $here->find(self::AMRO, "event:{$id}") ?? self::fail('not read');
        $here->keepOutside(self::AMRO, new OutsideEvent('r', 'Dentist', self::at('09:00'), self::at('10:00')));

        foreach ([self::AMRO, self::EMAD] as $person) {
            self::assertSame([], $there->between($person, self::at('00:00'), self::at('23:00')));
            self::assertNull($there->find($person, $item->id));
            self::assertSame([], $there->outsideRefs($person));
            self::assertFalse($there->removeOutside($person, 'r'));
            $this->refused(CalendarRefused::NOT_FOUND, fn () => $there->cancelOwn($person, $item->id, $item->version));
        }
        $this->refused(CalendarRefused::FORBIDDEN, fn () => $there->keepOutside(self::AMRO, new OutsideEvent('r', 'x', self::at('09:00'), self::at('10:00'))));
        self::assertSame(['r'], $here->outsideRefs(self::AMRO));
    }

    public function testAnotherPluginAndAnotherPersonAreKeptApart(): void
    {
        $sync = $this->for(self::HERE);
        $other = $this->for(self::HERE, 'other');
        $sync->keepOutside(self::AMRO, new OutsideEvent('r', 'Dentist', self::at('09:00'), self::at('10:00')));

        self::assertSame([], $other->outsideRefs(self::AMRO));
        self::assertFalse($other->removeOutside(self::AMRO, 'r'));
        self::assertFalse($sync->removeOutside(self::AWSS, 'r'));
        self::assertTrue($other->keepOutside(self::AMRO, new OutsideEvent('r', 'Gym', self::at('11:00'), self::at('12:00'))));
        self::assertCount(2, $this->calendar->listEvents(self::HERE, [self::AMRO], self::at('00:00'), self::at('23:00')));
    }

    public function testCustomersAndPeopleWhoLeftHaveNoCalendarAndCleaningUpStillWorks(): void
    {
        $calendar = $this->for(self::HERE);
        $this->refused(CalendarRefused::FORBIDDEN, fn () => $calendar->keepOutside(self::IBRAHIM, new OutsideEvent('r', 'x', self::at('09:00'), self::at('10:00'))));
        $id = $this->event('Plan', '09:00', '10:00');
        $calendar->keepOutside(self::AMRO, new OutsideEvent('r', 'Dentist', self::at('09:00'), self::at('10:00')));

        self::assertTrue($calendar->has(self::AMRO));
        self::assertFalse($calendar->has(self::IBRAHIM) || $calendar->has(self::EMAD) || $calendar->has(0));

        $this->left[self::AMRO] = true;

        self::assertFalse($calendar->has(self::AMRO));

        self::assertSame([], $calendar->between(self::AMRO, self::at('00:00'), self::at('23:00')));
        self::assertNull($calendar->find(self::AMRO, "event:{$id}"));
        self::assertSame(['r'], $calendar->outsideRefs(self::AMRO));
        self::assertTrue($calendar->removeOutside(self::AMRO, 'r'));
    }

    public function testBadReferencesAndTimesAreRefusedAndWithoutAWorkspaceNothingRuns(): void
    {
        $calendar = $this->for(self::HERE);
        foreach ([
            new OutsideEvent('', 'x', self::at('09:00'), self::at('10:00')),
            new OutsideEvent(str_repeat('r', 181), 'x', self::at('09:00'), self::at('10:00')),
            new OutsideEvent('r', 'x', self::at('10:00'), self::at('10:00')),
            new OutsideEvent('r', 'x', self::at('10:00'), self::at('10:00')->modify('+2 years')),
        ] as $bad) {
            $this->refused(CalendarRefused::INVALID, fn () => $calendar->keepOutside(self::AMRO, $bad));
        }
        foreach (['', 'event', 'event:0', 'event:x', 'external:1', "event:1'", 'nothing:1'] as $id) {
            self::assertNull($calendar->find(self::AMRO, $id));
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('needs a workspace');
        $this->for(null)->between(self::AMRO, self::at('00:00'), self::at('23:00'));
    }

    public function testNothingIsReadOrWrittenForSomebodyWhoNeverSwitchedItOn(): void
    {
        $id = $this->event('Plan the week', '09:00', '10:00');
        $calendar = $this->raw(self::HERE);
        $outside = new OutsideEvent('r', 'Dentist', self::at('09:00'), self::at('10:00'));

        self::assertFalse($calendar->has(self::AMRO));
        self::assertSame([], $calendar->between(self::AMRO, self::at('00:00'), self::at('23:00')));
        self::assertNull($calendar->find(self::AMRO, "event:{$id}"));
        $this->refused(CalendarRefused::FORBIDDEN, fn () => $calendar->keepOutside(self::AMRO, $outside));
        $this->refused(CalendarRefused::NOT_FOUND, fn () => $calendar->cancelOwn(self::AMRO, "event:{$id}", 'x'));

        $this->signedIn(self::AMRO, fn (Request $r) => $calendar->switchOn($r));
        self::assertTrue($calendar->has(self::AMRO));
        self::assertNotNull($calendar->find(self::AMRO, "event:{$id}"));
        self::assertFalse($calendar->has(self::AWSS), 'one person says nothing for another');
        self::assertFalse($this->raw(self::HERE, 'other')->has(self::AMRO), 'nor one plugin for another');
        self::assertFalse($this->raw(self::THERE)->has(self::AMRO), 'nor one workspace for another');
    }

    public function testOnlyThePersonThemselfCanSwitchItOn(): void
    {
        $calendar = $this->raw(self::HERE);
        $asked = static function (int $profileId, string $kind = Request::ACTOR_PERSON, string $type = 'member'): Request {
            $request = new Request('POST', '/api/sync/connect');
            $request->user = (object) ['profile_id' => $profileId, 'type' => $type];
            $request->setAttribute(Request::ATTR_ACTOR_KIND, $kind);

            return $request;
        };
        $tries = [
            'somebody else is signed in' => [Actor::person(self::AWSS), $asked(self::AMRO)],
            'an AI app' => [Actor::agent('claude', self::AMRO), $asked(self::AMRO, Request::ACTOR_AGENT)],
            'an AI app, said to be a person' => [Actor::agent('claude', self::AMRO), $asked(self::AMRO)],
            'an API key' => [Actor::person(self::AMRO), $asked(self::AMRO, type: 'api_key')],
            'the plugin itself' => [Actor::plugin(self::AMRO, 'sync'), $asked(self::AMRO)],
            'nobody' => [Actor::system(), $asked(self::AMRO)],
            'a customer' => [Actor::person(self::IBRAHIM), $asked(self::IBRAHIM)],
            'staff of another workspace' => [Actor::person(self::EMAD), $asked(self::EMAD)],
        ];
        foreach ($tries as $who => [$actor, $request]) {
            AuditContext::setActor($actor);
            $this->refused(CalendarRefused::FORBIDDEN, fn () => $calendar->switchOn($request), $who);
        }
        AuditContext::setActor(Actor::person(self::AMRO));
        AuditContext::setJob('sync:calendar.sync');
        $this->refused(CalendarRefused::FORBIDDEN, fn () => $calendar->switchOn($asked(self::AMRO)), 'a job');

        self::assertFalse($calendar->has(self::AMRO));
        self::assertSame([], $this->noted);
    }

    public function testLosingTheRightOrTheMembershipStopsItAtOnce(): void
    {
        $id = $this->event('Plan the week', '09:00', '10:00');
        $calendar = $this->for(self::HERE);
        $read = $calendar->find(self::AMRO, "event:{$id}") ?? self::fail('not read');

        foreach (['mayNotRead', 'left'] as $lost) {
            $this->{$lost} = [self::AMRO => true];
            self::assertFalse($calendar->has(self::AMRO), $lost);
            self::assertSame([], $calendar->between(self::AMRO, self::at('00:00'), self::at('23:00')));
            $this->refused(CalendarRefused::NOT_FOUND, fn () => $calendar->changeOwn(self::AMRO, $read->id, $read->version, title: 'x'));
            $this->refused(CalendarRefused::FORBIDDEN, fn () => $calendar->keepOutside(self::AMRO, new OutsideEvent('r', 'x', self::at('09:00'), self::at('10:00'))));
            $this->{$lost} = [];
        }
        self::assertSame('Plan the week', $calendar->find(self::AMRO, $read->id)?->title);
    }

    public function testARealAccountThatIsRemovedSuspendedOrSwitchedOffStops(): void
    {
        $this->pdo->exec("INSERT INTO permissions (name, description, created_at) VALUES ('calendar:read', 'x', CURRENT_TIMESTAMP) ON CONFLICT (name) DO NOTHING");
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT 901, id, CURRENT_TIMESTAMP FROM permissions WHERE name = 'calendar:read' ON CONFLICT (role_id, permission_id) DO NOTHING");
        $this->event('Plan the week', '09:00', '10:00');
        $roles = new RoleChecker(Database::withFactory(fn (): PDO => $this->pdo), new PermissionRegistry());
        $people = new PersonCalendars($this->pdo, $this->service, new BookingRepository($this->pdo), $this->calendar, $roles, $this->syncs);
        $calendar = new HostWorkspaceCalendar($people, 'sync', static fn (): int => self::HERE);
        $this->for(self::HERE); // Amro switched it on
        $read = function () use ($calendar): int {
            RoleChecker::clearCache(); // as the worker does before each job

            return count($calendar->between(self::AMRO, self::at('00:00'), self::at('23:00')));
        };
        self::assertSame(1, $read());
        foreach (["UPDATE memberships SET status = %s WHERE profile_id = 11" => ["'suspended'", "'active'"], 'UPDATE profiles SET status = %s WHERE id = 11' => ["'inactive'", "'active'"]] as $sql => [$off, $on]) {
            $this->pdo->exec(sprintf($sql, $off));
            self::assertSame(0, $read(), $sql . $off);
            self::assertFalse($calendar->has(self::AMRO));
            $this->pdo->exec(sprintf($sql, $on));
            self::assertSame(1, $read());
        }
        $this->pdo->exec('DELETE FROM memberships WHERE profile_id = 11');
        self::assertSame(0, $read());
    }

    public function testColleaguesPrivateThingsAndSharedCalendarsNeverComeOut(): void
    {
        $calendar = $this->for(self::HERE);
        $this->service->createEvent(self::HERE, self::AWSS, 'Therapy', 'private', new Interval(self::at('09:00'), self::at('10:00')), false, true, self::AWSS);
        $this->service->createEvent(self::HERE, self::AWSS, 'Surgery', '', new Interval(self::at('09:00'), self::at('10:00')), false, true, self::AWSS, kind: CalendarRepository::KIND_TIME_OFF);
        $this->for(self::HERE, 'other')->keepOutside(self::AWSS, new OutsideEvent('r', 'Court', self::at('09:00'), self::at('10:00')));
        $this->pdo->exec("INSERT INTO calendar_shared_categories (id, tenant_id, names) VALUES (901, 1, '{\"en\":\"Closed\"}')");
        $this->pdo->exec("INSERT INTO calendar_shared_events (tenant_id, category_id, titles, start_date, end_date) VALUES (1, 901, '{\"en\":\"Stocktaking\"}', '2026-11-24', '2026-11-24')");

        self::assertSame([], $calendar->between(self::AMRO, self::at('00:00'), self::at('23:00')));
    }

    public function testEveryWriteFromOutsideIsInTheActivityLogWithoutWhatItSays(): void
    {
        $calendar = $this->for(self::HERE);
        $calendar->keepOutside(self::AMRO, new OutsideEvent('r', 'Dentist', self::at('09:00'), self::at('10:00')));
        $calendar->keepOutside(self::AMRO, new OutsideEvent('r', 'Dentist', self::at('09:00'), self::at('10:00')));
        $calendar->keepOutside(self::AMRO, new OutsideEvent('r', 'Dentist', self::at('09:00'), self::at('11:00')));
        $calendar->removeOutside(self::AMRO, 'r');
        $id = $this->event('Plan the week', '09:00', '10:00');
        $read = $calendar->find(self::AMRO, "event:{$id}") ?? self::fail('not read');
        $next = $calendar->changeOwn(self::AMRO, $read->id, $read->version, title: 'Plan the month');
        $calendar->cancelOwn(self::AMRO, $read->id, $next->version);
        $calendar->switchOff(self::AMRO);

        self::assertSame([
            'calendar.sync.on', 'calendar.sync.on', 'calendar.sync.event_added', 'calendar.sync.event_changed', 'calendar.sync.event_removed',
            'calendar.sync.own_changed', 'calendar.sync.own_cancelled', 'calendar.sync.off',
        ], array_column($this->noted, 0));
        foreach ($this->noted as $n => [$action, $said]) {
            if ($n === 1) {
                continue; // the colleague's own switch
            }
            self::assertSame([self::HERE, 'profile', self::AMRO, 'sync', 'calendar_sync'], [$said['tenant_id'], $said['target_type'], $said['target_id'], $said['metadata']['plugin'], $said['metadata']['source']]);
            self::assertDoesNotMatchRegularExpression('/Dentist|Plan/', (string) json_encode($said), $action);
            self::assertNotNull(\Whity\Core\Audit\AuditSentences::template($action), "{$action} has a sentence");
        }
    }

    public function testAnEditMadeWhileTheSyncWaitsForTheLockIsNotLost(): void
    {
        $id = $this->event('Plan the week', '09:00', '10:00');
        $calendar = $this->for(self::HERE);
        $read = $calendar->find(self::AMRO, "event:{$id}") ?? self::fail('not read');

        foreach (['change' => fn () => $calendar->changeOwn(self::AMRO, $read->id, $read->version, title: 'From outside'),
            'cancel' => fn () => $calendar->cancelOwn(self::AMRO, $read->id, $read->version)] as $what => $write) {
            $this->pdo->prepare("UPDATE calendar_events SET title = 'Plan the week' WHERE id = ?")->execute([$id]);
            $this->atTheLock(fn () => $this->pdo->prepare("UPDATE calendar_events SET title = 'Edited in Whity' WHERE id = ?")->execute([$id]));
            $this->refused(CalendarRefused::CHANGED, $write, $what);
            // On one connection the refusal undoes the other edit too; the test on PostgreSQL below has two.
            self::assertSame('Plan the week', $calendar->find(self::AMRO, $read->id)?->title, $what);
        }
    }

    public function testTwoRunsAtOnceKeepOneEvent(): void
    {
        $calendar = $this->for(self::HERE);
        $event = new OutsideEvent('r', 'Dentist', self::at('09:00'), self::at('10:00'));
        $this->atTheLock(fn () => $this->calendar->insertEvent(self::HERE, self::AMRO, 'Dentist', '', new Interval(self::at('09:00'), self::at('10:00')), false, true, 'sync:r', null));

        self::assertFalse($calendar->keepOutside(self::AMRO, $event), 'the other run was first');
        self::assertCount(1, $this->calendar->listEvents(self::HERE, [self::AMRO], self::at('00:00'), self::at('23:00')));
    }

    /** The same two races with a second connection that holds the person's lock. */
    public function testOnPostgresTheSyncWaitsForAnotherConnectionAndThenSeesWhatItDid(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('SQLite has one writer at a time; this needs PostgreSQL.');
        }
        $id = $this->event('Plan the week', '09:00', '10:00');
        $calendar = $this->for(self::HERE);
        $read = $calendar->find(self::AMRO, "event:{$id}") ?? self::fail('not read');
        $lock = 'SELECT id FROM calendar_staff WHERE tenant_id = 1 AND profile_id = ' . self::AMRO . ' FOR UPDATE;';

        $wait = $this->elsewhere("{$lock} UPDATE calendar_events SET title = 'Edited in Whity' WHERE id = {$id};");
        $this->refused(CalendarRefused::CHANGED, fn () => $calendar->changeOwn(self::AMRO, $read->id, $read->version, title: 'From outside'));
        $wait();
        $now = $calendar->find(self::AMRO, $read->id) ?? self::fail('not read');
        self::assertSame('Edited in Whity', $now->title);

        $wait = $this->elsewhere("{$lock} UPDATE calendar_events SET title = 'Edited again' WHERE id = {$id};");
        $this->refused(CalendarRefused::CHANGED, fn () => $calendar->cancelOwn(self::AMRO, $now->id, $now->version));
        $wait();
        self::assertSame('Edited again', $calendar->find(self::AMRO, $read->id)?->title);

        $wait = $this->elsewhere("{$lock} INSERT INTO calendar_events (tenant_id, profile_id, title, starts_at, ends_at, external_ref, kind)
            VALUES (1, " . self::AMRO . ", 'Dentist', '2026-11-24 09:00', '2026-11-24 10:00', 'sync:r', 'external');");
        self::assertFalse($calendar->keepOutside(self::AMRO, new OutsideEvent('r', 'Dentist', self::at('09:00'), self::at('10:00'))));
        $wait();
        self::assertSame(['r'], $calendar->outsideRefs(self::AMRO));
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM calendar_events WHERE external_ref = 'sync:r'"));
    }

    public function testAPluginThatIsOffTakesItsEventsAwayAndBringsThemBack(): void
    {
        $calendar = $this->for(self::HERE);
        $calendar->keepOutside(self::AMRO, new OutsideEvent('r', 'Dentist', self::at('09:00'), self::at('10:00')));
        $other = $this->for(self::HERE, 'other');
        $other->keepOutside(self::AMRO, new OutsideEvent('r', 'Gym', self::at('11:00'), self::at('12:00')));
        $this->event('Plan the week', '13:00', '14:00');
        $titles = fn (): array => array_column($this->calendar->listEvents(self::HERE, [self::AMRO], self::at('00:00'), self::at('23:00')), 'title');
        $busy = fn (): int => count($this->calendar->busy(self::HERE, self::AMRO, self::at('00:00'), self::at('23:00'), self::at('00:00')));
        $on = static fn (string $plugin): bool => true;
        $off = static fn (string $plugin): bool => $plugin !== 'sync';

        self::assertSame(0, $this->syncs->settle($on));
        self::assertSame(3, $busy());

        self::assertSame(1, $this->syncs->settle($off));
        self::assertSame(['Gym', 'Plan the week'], $titles(), "only that plugin's events go");
        self::assertSame(2, $busy(), 'and they take no time');
        self::assertSame(0, $this->syncs->settle($off));

        self::assertSame(1, $this->syncs->settle($on));
        self::assertSame(['Dentist', 'Gym', 'Plan the week'], $titles());
        self::assertTrue($calendar->has(self::AMRO));

        // Back on, and its job runs before anything has settled.
        $this->syncs->settle($off);
        self::assertFalse($calendar->keepOutside(self::AMRO, new OutsideEvent('r', 'Dentist', self::at('09:00'), self::at('10:00'))), 'it is there, and not a second time');
        self::assertSame(['Dentist', 'Gym', 'Plan the week'], $titles());

        // Somebody who ends it while the plugin is off is rid of its events for good.
        $this->syncs->settle($off);
        $calendar->switchOff(self::AMRO);
        $this->syncs->settle($on);
        self::assertSame(['Gym', 'Plan the week'], $titles());
        self::assertFalse($calendar->has(self::AMRO));
    }

    /**
     * Do this once, right after the person's lock is taken and before anything
     * is read under it: what another run did while this one waited.
     */
    private function atTheLock(\Closure $meanwhile): void
    {
        $this->meanwhile = $meanwhile;
    }

    /**
     * Run this in another process, in one transaction that stays open for a moment.
     *
     * @return \Closure(): void waits until it is done
     */
    private function elsewhere(string $sql): \Closure
    {
        $database = $this->value('SELECT current_database()');
        $schema = $this->value('SELECT current_schema()');
        $dsn = preg_replace('/;?dbname=[^;]*/', '', (string) getenv('PHPUNIT_PG_DSN')) . ';dbname=' . $database;
        $code = '$p = new PDO($argv[1], getenv("PHPUNIT_PG_USER") ?: null, getenv("PHPUNIT_PG_PASSWORD") ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);'
            . '$p->exec("SET search_path TO \"" . $argv[2] . "\""); $p->beginTransaction(); $p->exec($argv[3]); echo "held\n"; usleep(700000); $p->commit();';
        $process = proc_open([PHP_BINARY, '-r', $code, '--', $dsn, $schema, $sql], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame("held\n", fgets($pipes[1]), 'the other connection has the lock');

        return static function () use ($process, $pipes): void {
            stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($process));
        };
    }

    private function value(string $sql): string
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();

        return (string) $stmt->fetchColumn();
    }

    /** @param list<int>|null $people */
    private function event(string $title, string $from, string $to, ?EventPlace $place = null, ?array $people = null, string $notes = '', ?string $kind = null): int
    {
        return (int) $this->service->createEvent(self::HERE, self::AMRO, $title, $notes, new Interval(self::at($from), self::at($to)), false, true, self::AMRO, null, $place, $people, $kind)['event']['id'];
    }

    /** The calendar, with the sync switched on by everybody who may. */
    private function for(?int $workspace, string $plugin = 'sync'): WorkspaceCalendar
    {
        $calendar = $this->raw($workspace, $plugin);
        foreach ($workspace !== null && !isset($this->asked[$workspace . $plugin]) ? [self::AMRO, self::AWSS, self::EMAD] : [] as $person) {
            if ($this->calendar->isStaff((int) $workspace, $person)) {
                $this->signedIn($person, fn (Request $r) => $calendar->switchOn($r));
            }
        }
        $this->asked[$workspace . $plugin] = true;

        return $calendar;
    }

    private function signedIn(int $profileId, \Closure $do): void
    {
        $request = new Request('POST', '/api/sync/connect');
        $request->user = (object) ['profile_id' => $profileId, 'type' => 'member'];
        $request->setAttribute(Request::ATTR_ACTOR_KIND, Request::ACTOR_PERSON);
        AuditContext::actingAs(Actor::person($profileId), fn () => $do($request));
    }

    private function raw(?int $workspace, string $plugin = 'sync'): WorkspaceCalendar
    {
        return new HostWorkspaceCalendar($this->people, $plugin, static fn (): ?int => $workspace);
    }

    private function refused(string $reason, \Closure $call, string $why = ''): void
    {
        try {
            $call();
        } catch (CalendarRefused $e) {
            self::assertSame($reason, $e->reason, $why);

            return;
        }
        self::fail("not refused, expected {$reason}. {$why}");
    }

    private static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable("2026-11-24T{$time}:00Z");
    }
}
