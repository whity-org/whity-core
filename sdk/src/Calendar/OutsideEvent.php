<?php

declare(strict_types=1);

namespace Whity\Sdk\Calendar;

use DateTimeImmutable;

/**
 * An event from an outside calendar, for {@see WorkspaceCalendar::keepOutside()}
 * (SDK 1.285). It belongs to the calendar it came from: Whity shows it to the
 * person it is for, shows colleagues only "Busy", and nobody edits it in Whity.
 *
 * Send a private event with the title "Busy" and nothing else: what core never
 * gets it can never show.
 */
final class OutsideEvent
{
    /**
     * @param string $ref your own reference, 1 to 180 characters; the same one again updates the event
     * @param DateTimeImmutable $end exclusive, after `$start`
     */
    public function __construct(
        public readonly string $ref,
        public readonly string $title,
        public readonly DateTimeImmutable $start,
        public readonly DateTimeImmutable $end,
        public readonly bool $allDay = false,
        public readonly bool $busy = true,
        public readonly string $notes = '',
        public readonly string $location = '',
    ) {
    }
}
