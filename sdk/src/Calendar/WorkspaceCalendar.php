<?php

declare(strict_types=1);

namespace Whity\Sdk\Calendar;

use DateTimeImmutable;

/**
 * One person's calendar in the workspace the call runs in, for a plugin that
 * keeps it in step with an outside one (SDK 1.284). Get it from
 * {@see \Whity\Sdk\Context\PluginScope::calendar()}.
 *
 * Every call names the person whose calendar it is and acts for that person
 * alone. Only somebody who is active staff here has one; anybody else reads as
 * an empty calendar and a write throws {@see CalendarRefused}.
 *
 * Outside events are kept apart per plugin: you only find, change and remove
 * the ones you wrote, and {@see between()} never returns outside events, so an
 * event can't travel in a circle.
 */
interface WorkspaceCalendar
{
    /**
     * Whether this person has a calendar here: they are active staff of this
     * workspace. Ask before you read an empty calendar as "everything was
     * deleted"; somebody who left reads as empty too.
     */
    public function has(int $profileId): bool;

    /**
     * What is on the person's calendar touching `[from, to)`, earliest first.
     * Without outside events and without what they declined.
     *
     * @return list<CalendarItem>
     */
    public function between(int $profileId, DateTimeImmutable $from, DateTimeImmutable $to): array;

    /** One item by {@see CalendarItem::$id}, or null when it is gone, cancelled or not on this person's calendar. */
    public function find(int $profileId, string $itemId): ?CalendarItem;

    /**
     * Write or update an event from an outside calendar.
     *
     * @return bool whether anything changed
     * @throws CalendarRefused
     */
    public function keepOutside(int $profileId, OutsideEvent $event): bool;

    /** Remove an outside event you wrote; false when there was none. */
    public function removeOutside(int $profileId, string $ref): bool;

    /**
     * The references of the outside events you wrote for this person, after
     * `$after`, in order. For cleaning up, a page at a time.
     *
     * @return list<string>
     */
    public function outsideRefs(int $profileId, string $after = '', int $limit = 200): array;

    /**
     * Change the person's own event because they changed it outside: as if they
     * did it in Whity, so people they invited hear of a new time. The room and
     * the guests stay as they are; a null keeps the value.
     *
     * @param string $version the {@see CalendarItem::$version} you last saw
     * @throws CalendarRefused
     */
    public function changeOwn(
        int $profileId,
        string $itemId,
        string $version,
        ?string $title = null,
        ?string $notes = null,
        ?string $location = null,
        ?DateTimeImmutable $start = null,
        ?DateTimeImmutable $end = null,
        ?bool $allDay = null,
        ?bool $busy = null,
    ): CalendarItem;

    /**
     * Cancel the person's own event because they deleted it outside.
     *
     * @param string $version the {@see CalendarItem::$version} you last saw
     * @throws CalendarRefused
     */
    public function cancelOwn(int $profileId, string $itemId, string $version): void;
}
