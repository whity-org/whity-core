<?php

declare(strict_types=1);

namespace Whity\Sdk\Metrics;

/**
 * One plugin's period calendars in the workspace in context (SDK 1.223,
 * #2863). From {@see PeriodCalendars::for()}.
 *
 * A calendar key is the plugin's own (`terms`), lowercase letters, digits and
 * underscores, up to 60.
 */
interface PluginPeriodCalendars
{
    /**
     * Makes the calendar hold exactly these periods: a key already there is
     * changed in place, a new key is added, and a period not given is removed.
     *
     * @param array{en?: string, ar?: string} $name the calendar's name, in at least one language
     * @param list<CalendarPeriod> $periods at most 500, none overlapping another
     * @throws PeriodCalendarRejected with a sentence that says what to change
     */
    public function sync(string $key, array $name, array $periods): void;

    /**
     * The calendar's periods, earliest first, with their ids; empty when there
     * is no such calendar.
     *
     * @return list<CalendarPeriod>
     */
    public function periods(string $key): array;

    /**
     * Removes the calendar. Refused while a KPI is counted by it, archived
     * ones included, because their numbers depend on it.
     *
     * @return bool false when there was no such calendar
     * @throws PeriodCalendarRejected
     */
    public function remove(string $key): bool;
}
