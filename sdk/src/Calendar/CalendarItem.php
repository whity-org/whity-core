<?php

declare(strict_types=1);

namespace Whity\Sdk\Calendar;

use DateTimeImmutable;

/**
 * One thing on a person's calendar, as {@see WorkspaceCalendar} reads it
 * (SDK 1.282): an event, a meeting, time off or a booking. Whity has no
 * repeating events: each time is an item of its own.
 *
 * A booking is its service and its time: who the customer is, what they wrote
 * and the visit's notes stay in core.
 */
final class CalendarItem
{
    /**
     * @param string $id the item's name in core, such as `event:12` or `booking:7`; keep it, don't take it apart
     * @param string $uid the iCalendar UID core uses for it in invitations and feeds
     * @param string $kind `event`, `meeting`, `time_off` or `booking`
     * @param string $title a booking's service, or "Busy" when it has none
     * @param string $notes always empty for a booking
     * @param string $room the room's name; empty when there is none, and for a booking
     * @param DateTimeImmutable $end exclusive; an all-day item runs from midnight to midnight in the workspace's zone
     * @param bool $confirmed false for a booking still waiting for a yes or a payment
     * @param bool $changeable whether {@see WorkspaceCalendar::changeOwn()} and `cancelOwn()` may change it for this person
     * @param list<string> $guests names of the people invited who haven't declined, without the organiser
     * @param string $version changes whenever anything here changes, and only then
     */
    public function __construct(
        public readonly string $id,
        public readonly string $uid,
        public readonly string $kind,
        public readonly string $title,
        public readonly string $notes,
        public readonly string $location,
        public readonly string $room,
        public readonly DateTimeImmutable $start,
        public readonly DateTimeImmutable $end,
        public readonly bool $allDay,
        public readonly bool $busy,
        public readonly bool $confirmed,
        public readonly bool $changeable,
        public readonly array $guests,
        public readonly string $version,
    ) {
    }
}
