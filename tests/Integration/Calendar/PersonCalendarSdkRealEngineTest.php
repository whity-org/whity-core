<?php

declare(strict_types=1);

namespace Tests\Integration\Calendar;

use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\BookingService;
use Whity\Core\Calendar\CalendarRepository;
use Whity\Core\Calendar\EventPlace;
use Whity\Core\Calendar\Interval;
use Whity\Core\Calendar\PersonCalendars;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\Plugin\HostWorkspaceCalendar;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Sdk\Calendar\CalendarRefused;
use Whity\Sdk\Calendar\OutsideEvent;
use Whity\Sdk\Calendar\WorkspaceCalendar;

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
            fn (int $profileId, string $permission, int $tenantId): bool => $permission === CorePermissions::CALENDAR_WRITE && ($this->mayWrite[$profileId] ?? false)
        );
        $roles->method('isActiveStaff')->willReturnCallback(
            fn (int $profileId, int $tenantId): bool => !($this->left[$profileId] ?? false) && $this->calendar->isStaff($tenantId, $profileId)
        );
        $this->people = new PersonCalendars($this->pdo, $this->service, $bookings, $this->calendar, $roles);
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
                          VALUES (7, 1, 3, 11, 'Lina Odeh', 'lina@example.com', '', 'Short', '2026-11-24 12:00:00', '2026-11-24 12:30:00', '2026-11-24 12:00:00', '2026-11-24 12:30:00', 'confirmed', 'staff', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");

        $item = $this->for(self::HERE)->find(self::AMRO, 'booking:7');

        self::assertNotNull($item);
        self::assertSame(['booking-7-1@whity', 'booking', 'Haircut', 'Lina Odeh', 'Short'], [$item->uid, $item->kind, $item->title, $item->customer, $item->notes]);
        self::assertFalse($item->changeable);
        $this->refused(CalendarRefused::NOT_CHANGEABLE, fn () => $this->for(self::HERE)->cancelOwn(self::AMRO, 'booking:7', $item->version));
        self::assertNull($this->for(self::HERE)->find(self::AWSS, 'booking:7'), "somebody else's booking");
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

    /** @param list<int>|null $people */
    private function event(string $title, string $from, string $to, ?EventPlace $place = null, ?array $people = null, string $notes = '', ?string $kind = null): int
    {
        return (int) $this->service->createEvent(self::HERE, self::AMRO, $title, $notes, new Interval(self::at($from), self::at($to)), false, true, self::AMRO, null, $place, $people, $kind)['event']['id'];
    }

    private function for(?int $workspace, string $plugin = 'sync'): WorkspaceCalendar
    {
        return new HostWorkspaceCalendar($this->people, $plugin, static fn (): ?int => $workspace);
    }

    private function refused(string $reason, \Closure $call): void
    {
        try {
            $call();
        } catch (CalendarRefused $e) {
            self::assertSame($reason, $e->reason);

            return;
        }
        self::fail("not refused, expected {$reason}");
    }

    private static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable("2026-11-24T{$time}:00Z");
    }
}
