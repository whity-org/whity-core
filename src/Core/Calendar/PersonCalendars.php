<?php

declare(strict_types=1);

namespace Whity\Core\Calendar;

use DateTimeImmutable;
use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Audit\Actor;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Db\DbBool;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\RBAC\CorePermissions;
use Whity\Sdk\Calendar\CalendarItem;
use Whity\Sdk\Calendar\CalendarRefused;
use Whity\Sdk\Calendar\OutsideEvent;
use Whity\Sdk\Http\Request;

/**
 * One person's calendar for a sync plugin (SDK 1.284): the work behind
 * {@see \Whity\Sdk\Calendar\WorkspaceCalendar}, with the workspace and the
 * plugin's slug as arguments, which only the host passes.
 *
 * Nothing is read or written for a person who hasn't switched this plugin's
 * sync on themself ({@see OutsideSyncs}), is no longer active staff here, or may
 * not see calendars. All three are asked again at every call.
 *
 * Reads come from {@see CalendarItems}, so a plugin sees what the person sees.
 * Writes go through {@see BookingService}, so they take the person's lock, tell
 * the people invited and fire `calendar.event.*` like any other. A change to
 * the person's own event follows the web route's rules for that person.
 */
final class PersonCalendars
{
    private const REF_MAX = 180;
    private const MAX_SECONDS = 366 * 86400;
    private const SHARED = [CalendarItems::KIND_BOOKING, CalendarRepository::KIND_EVENT, CalendarRepository::KIND_MEETING, CalendarRepository::KIND_TIME_OFF];

    private readonly CalendarItems $items;

    public function __construct(
        private readonly PDO $db,
        private readonly BookingService $service,
        private readonly BookingRepository $bookings,
        private readonly CalendarRepository $calendar,
        private readonly RoleChecker $roles,
        private readonly OutsideSyncs $syncs,
    ) {
        $this->items = new CalendarItems($bookings, $calendar);
    }

    public function has(int $tenantId, string $plugin, int $profileId): bool
    {
        return $this->may($tenantId, $profileId) && $this->syncs->on($tenantId, $profileId, $plugin);
    }

    /**
     * The person signed in to this request lets the plugin sync their calendar.
     * Who that is comes from core's own record of who is acting, and the request
     * must say the same: a job, an AI app, an API key or a name a plugin passes
     * can't stand in for them.
     */
    public function switchOn(int $tenantId, string $plugin, Request $request): void
    {
        $actor = AuditContext::getActor();
        $profileId = (int) ($request->user->profile_id ?? 0);
        $person = $actor->kind === Actor::PERSON && $actor->profileId === $profileId && AuditContext::getJob() === null
            && $request->getActorKind() === Request::ACTOR_PERSON && !$request->isAgent()
            && !in_array($request->user->type ?? null, ['api_key', 'mcp'], true) && ActiveApiKey::current() === null;
        if (!$person || !$this->may($tenantId, $profileId)) {
            throw new CalendarRefused(CalendarRefused::FORBIDDEN, 'Only the person themself can switch their calendar sync on, signed in to this workspace.');
        }
        $this->syncs->switchOn($tenantId, $profileId, $plugin);
    }

    /** Works for somebody who has left too. */
    public function switchOff(int $tenantId, string $plugin, int $profileId): void
    {
        $this->syncs->switchOff($tenantId, $profileId, $plugin);
    }

    private function may(int $tenantId, int $profileId): bool
    {
        return $profileId > 0 && $this->roles->isWorkingHere($profileId, $tenantId)
            && $this->roles->hasPermissionForProfile($profileId, CorePermissions::CALENDAR_READ, $tenantId);
    }

    /** @return list<CalendarItem> */
    public function between(int $tenantId, string $plugin, int $profileId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if ($to <= $from || !$this->has($tenantId, $plugin, $profileId)) {
            return [];
        }
        $rows = array_values(array_filter(
            $this->items->between($tenantId, $profileId, $from, $to, [$profileId], self::SHARED),
            static fn (array $i): bool => !self::declined($i, $profileId),
        ));
        $rooms = $this->roomNames($tenantId, $rows);
        $names = $this->guestNames($rows);

        return array_map(fn (array $row): CalendarItem => $this->present($tenantId, $profileId, $row, $rooms, $names), $rows);
    }

    public function find(int $tenantId, string $plugin, int $profileId, string $itemId): ?CalendarItem
    {
        if (preg_match('/^([a-z_]{1,20}):([1-9][0-9]{0,17})(:[0-9]{1,3})?$/', $itemId, $m) !== 1 || !in_array($m[1], self::SHARED, true)) {
            return null;
        }
        $row = $m[1] === CalendarItems::KIND_BOOKING
            ? $this->bookings->find($tenantId, (int) $m[2])
            : $this->calendar->findEvent($tenantId, (int) $m[2]);
        if ($row === null) {
            return null;
        }
        // Read through the same list as between(), so what a person may not
        // see, declined or cancelled is not found here either.
        $start = Interval::fromDb(str_replace('T', ' ', (string) $row['starts_at']));
        $end = Interval::fromDb(str_replace('T', ' ', (string) $row['ends_at']));
        foreach ($this->between($tenantId, $plugin, $profileId, $start, max($end, $start->modify('+1 second'))) as $item) {
            if ($item->id === $itemId) {
                return $item;
            }
        }

        return null;
    }

    public function keepOutside(int $tenantId, string $plugin, int $profileId, OutsideEvent $event): bool
    {
        $ref = self::ref($plugin, $event->ref);
        $allowed = function () use ($tenantId, $plugin, $profileId): void {
            if (!$this->has($tenantId, $plugin, $profileId)) {
                throw new CalendarRefused(CalendarRefused::FORBIDDEN, 'This person has not switched the sync on, or has no calendar here.');
            }
        };
        $allowed();
        $when = self::interval($event->start, $event->end);
        $title = self::cut(trim($event->title) !== '' ? trim($event->title) : CalendarItems::BUSY, 200);
        $notes = self::cut($event->notes, 5000);
        $place = new EventPlace(null, self::cut(trim($event->location), EventPlace::LOCATION_MAX));

        if ($this->calendar->findEventByExternalRef($tenantId, $profileId, $ref) === null) {
            $this->calendar->ensureStaff($tenantId, $profileId);
            // Two runs at once can both find nothing, so it is asked again under the person's lock.
            $fresh = function () use ($allowed, $tenantId, $profileId, $ref): bool {
                $allowed();

                return $this->calendar->findEventByExternalRef($tenantId, $profileId, $ref) === null;
            };
            $made = $this->service->createEventIf($fresh, $tenantId, $profileId, $title, $notes, $when, $event->allDay, $event->busy, null, $ref, $place);
            if ($made !== null) {
                $this->syncs->note('calendar.sync.event_added', $tenantId, $profileId, $plugin, ['event_id' => (int) $made['event']['id']]);

                return true;
            }
        }
        $id = $this->calendar->findEventByExternalRef($tenantId, $profileId, $ref);
        $now = $id !== null ? $this->calendar->findEvent($tenantId, $id) : null;
        if ($id === null || $now === null) {
            return false; // taken away again meanwhile
        }
        $same = $now['title'] === $title && $now['notes'] === $notes && $now['location'] === $place->location
            && $now['starts_at'] === Interval::toApi($when->start) && $now['ends_at'] === Interval::toApi($when->end)
            && $now['all_day'] === $event->allDay && $now['busy'] === $event->busy;
        if ($same) {
            return false;
        }
        $this->service->updateEvent($tenantId, $id, $title, $notes, $when, $event->allDay, $event->busy, $place, check: $allowed);
        $this->syncs->note('calendar.sync.event_changed', $tenantId, $profileId, $plugin, ['event_id' => $id]);

        return true;
    }

    /** Works for somebody who has left too: a plugin must be able to clean up. */
    public function removeOutside(int $tenantId, string $plugin, int $profileId, string $ref): bool
    {
        $id = $this->calendar->findEventByExternalRef($tenantId, $profileId, self::ref($plugin, $ref));
        if ($id === null) {
            return false;
        }
        $this->service->cancelEvent($tenantId, $id);
        $this->syncs->note('calendar.sync.event_removed', $tenantId, $profileId, $plugin, ['event_id' => $id]);

        return true;
    }

    /** @return list<string> */
    public function outsideRefs(int $tenantId, string $plugin, int $profileId, string $after, int $limit): array
    {
        $prefix = OutsideSyncs::prefix($plugin);
        $stmt = $this->db->prepare(
            "SELECT external_ref FROM calendar_events
              WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND kind = 'external' AND status IN ('confirmed', 'paused')
                AND SUBSTR(external_ref, 1, :length) = :prefix AND external_ref > :after
              ORDER BY external_ref LIMIT :limit"
        );
        $stmt->bindValue(':tenant_id', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':profile_id', $profileId, PDO::PARAM_INT);
        $stmt->bindValue(':length', strlen($prefix), PDO::PARAM_INT);
        $stmt->bindValue(':prefix', $prefix);
        $stmt->bindValue(':after', $prefix . $after);
        $stmt->bindValue(':limit', max(1, min(1000, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        return array_map(static fn (mixed $ref): string => substr((string) $ref, strlen($prefix)), array_values($stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function changeOwn(
        int $tenantId,
        string $plugin,
        int $profileId,
        string $itemId,
        string $version,
        ?string $title,
        ?string $notes,
        ?string $location,
        ?DateTimeImmutable $start,
        ?DateTimeImmutable $end,
        ?bool $allDay,
        ?bool $busy,
    ): CalendarItem {
        $id = $this->own($tenantId, $plugin, $profileId, $itemId, $version);
        $event = $this->calendar->findEvent($tenantId, $id) ?? throw new CalendarRefused(CalendarRefused::NOT_FOUND);
        $when = self::interval($start ?? Interval::fromApi($event['starts_at']), $end ?? Interval::fromApi($event['ends_at']));
        $title = $title !== null && trim($title) !== '' ? self::cut(trim($title), 200) : (string) $event['title'];
        $place = $location !== null ? new EventPlace($event['room_id'], self::cut(trim($location), EventPlace::LOCATION_MAX)) : null;
        $this->service->updateEvent(
            $tenantId,
            $id,
            $title,
            $notes !== null ? self::cut($notes, 5000) : (string) $event['notes'],
            $when,
            $allDay ?? DbBool::of($event['all_day']),
            $busy ?? DbBool::of($event['busy']),
            $place,
            // Again under the person's lock: an edit made since the first look must not be lost.
            check: fn (): int => $this->own($tenantId, $plugin, $profileId, $itemId, $version),
        );
        $this->syncs->note('calendar.sync.own_changed', $tenantId, $profileId, $plugin, ['event_id' => $id]);

        return $this->find($tenantId, $plugin, $profileId, $itemId) ?? throw new CalendarRefused(CalendarRefused::NOT_FOUND);
    }

    public function cancelOwn(int $tenantId, string $plugin, int $profileId, string $itemId, string $version): void
    {
        $check = fn (): int => $this->own($tenantId, $plugin, $profileId, $itemId, $version);
        $id = $check();
        $this->service->cancelEvent($tenantId, $id, $check);
        $this->syncs->note('calendar.sync.own_cancelled', $tenantId, $profileId, $plugin, ['event_id' => $id]);
    }

    /** The core id of the person's own event they may change now, still as `$version` says. */
    private function own(int $tenantId, string $plugin, int $profileId, string $itemId, string $version): int
    {
        $item = $this->find($tenantId, $plugin, $profileId, $itemId) ?? throw new CalendarRefused(CalendarRefused::NOT_FOUND, 'That item is not on this calendar.');
        if (!$item->changeable) {
            throw new CalendarRefused(CalendarRefused::NOT_CHANGEABLE, "Only a person's own events can be changed from outside.");
        }
        if (!$this->roles->hasPermissionForProfile($profileId, CorePermissions::CALENDAR_WRITE, $tenantId)) {
            throw new CalendarRefused(CalendarRefused::FORBIDDEN, 'This person may no longer change their calendar.');
        }
        if (!hash_equals($item->version, $version)) {
            throw new CalendarRefused(CalendarRefused::CHANGED, 'The event changed in Whity since it was read.');
        }

        return (int) substr($itemId, strlen(CalendarRepository::KIND_EVENT) + 1);
    }

    /**
     * @param array<string, mixed> $i an item as {@see CalendarItems::between()} gives it
     * @param array<int, string> $rooms
     * @param array<int, string> $names
     */
    private function present(int $tenantId, int $profileId, array $i, array $rooms, array $names): CalendarItem
    {
        $booking = is_array($i['booking'] ?? null) ? $i['booking'] : null;
        $event = is_array($i['event'] ?? null) ? $i['event'] : null;
        // What a customer is called, wrote or came for in their own words never reaches a plugin:
        // a booking is its service and its time. CalendarItems names one without a service after the customer.
        $service = $booking['service_name'] ?? null;
        $title = $booking === null || (is_array($service) && array_filter($service) !== []) ? (string) $i['title'] : CalendarItems::BUSY;
        $guests = [];
        foreach ($i['people'] as $person) {
            $id = (int) $person['profile_id'];
            if ($person['response'] !== 'declined' && isset($names[$id])) {
                $guests[] = $names[$id];
            }
        }
        $parts = [
            'title' => $title !== '' ? $title : CalendarItems::BUSY,
            'notes' => (string) ($event['notes'] ?? ''),
            'location' => (string) $i['location'],
            'room' => $booking !== null ? '' : $rooms[(int) ($i['room_id'] ?? 0)] ?? '',
            'start' => (string) $i['starts_at'],
            'end' => (string) $i['ends_at'],
            'all_day' => DbBool::of($i['all_day']),
            'busy' => DbBool::of($i['busy']),
            'confirmed' => $i['status'] === 'confirmed',
            'guests' => $guests,
        ];

        return new CalendarItem(
            (string) $i['id'],
            $booking !== null ? 'booking-' . $booking['id'] . '-' . $tenantId . '@whity' : CalendarInvites::uid($tenantId, (int) ($event['id'] ?? 0)),
            (string) $i['kind'],
            $parts['title'],
            $parts['notes'],
            $parts['location'],
            $parts['room'],
            Interval::fromApi($parts['start']) ?? throw new \UnexpectedValueException('An item without a start.'),
            Interval::fromApi($parts['end']) ?? throw new \UnexpectedValueException('An item without an end.'),
            $parts['all_day'],
            $parts['busy'],
            $parts['confirmed'],
            $i['kind'] === CalendarRepository::KIND_EVENT && (int) $i['organiser_id'] === $profileId,
            $guests,
            hash('sha256', (string) json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)),
        );
    }

    /** @param array<string, mixed> $item */
    private static function declined(array $item, int $profileId): bool
    {
        foreach ($item['people'] as $person) {
            if ((int) $person['profile_id'] === $profileId) {
                return $person['response'] === 'declined';
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, string>
     */
    private function roomNames(int $tenantId, array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['room_id'] ?? 0), $rows))));
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->prepare('SELECT id, name FROM calendar_resources WHERE tenant_id = ? AND id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$tenantId, ...$ids]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['id']] = LocalizedText::resolve(LocalizedText::decode((string) $r['name'], languages: LocalizedText::BILINGUAL));
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, string>
     */
    private function guestNames(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            foreach ($row['people'] as $person) {
                $id = (int) $person['profile_id'];
                $out[$id] ??= $this->calendar->displayName($id);
            }
        }

        return array_filter($out, static fn (string $name): bool => $name !== '');
    }

    private static function interval(?DateTimeImmutable $start, ?DateTimeImmutable $end): Interval
    {
        if ($start === null || $end === null || $end <= $start || $end->getTimestamp() - $start->getTimestamp() > self::MAX_SECONDS) {
            throw new CalendarRefused(CalendarRefused::INVALID, 'An event ends after it starts, within a year.');
        }

        return new Interval($start, $end);
    }

    private static function ref(string $plugin, string $ref): string
    {
        if ($ref === '' || strlen($ref) > self::REF_MAX) {
            throw new CalendarRefused(CalendarRefused::INVALID, 'A reference is 1 to ' . self::REF_MAX . ' characters.');
        }

        return OutsideSyncs::prefix($plugin) . $ref;
    }

    private static function cut(string $text, int $length): string
    {
        return mb_substr(mb_scrub($text, 'UTF-8'), 0, $length, 'UTF-8');
    }
}
