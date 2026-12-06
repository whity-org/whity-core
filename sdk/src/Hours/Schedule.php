<?php

declare(strict_types=1);

namespace Whity\Sdk\Hours;

/**
 * When something is open: weekly hours and the days that differ (SDK 1.196,
 * WHIT-1520, design section 45 §6.1, register MK.9). The same for a shop, a
 * listing that is for breakfast only, and a zone's delivery hours.
 *
 * - A weekday (1 Monday to 7 Sunday) may have several times: 08:00 to 12:00
 *   and 16:00 to 22:00. `closes` at or before `opens` is the next day, so a
 *   bakery open 18:00 to 02:00 is one line, and 00:00 to 00:00 is all day.
 * - A date replaces that day's hours; with no times it is closed all day.
 * - With nothing written at all it is always open: hours only take away.
 *
 * Pure and immutable: times are the place's own, moments are real instants,
 * and daylight saving is the time zone's to know.
 */
final class Schedule
{
    /** How far ahead {@see self::nextOpening()} looks. */
    public const LOOK_AHEAD_DAYS = 60;

    /** @var array<int, list<array{opens: string, closes: string}>> by weekday, in order */
    private readonly array $week;
    /** @var array<string, array{times: list<array{opens: string, closes: string}>, note: array<string, string>}> by date */
    private readonly array $dates;

    /**
     * @param list<array{weekday: int, opens: string, closes: string}> $weekly
     * @param list<array{date: string, times: list<array{opens: string, closes: string}>, note?: array<string, string>}> $dates
     * @throws \InvalidArgumentException a time or date that isn't one, or hours that overlap
     */
    public function __construct(
        array $weekly,
        array $dates = [],
        public readonly \DateTimeZone $timeZone = new \DateTimeZone('UTC'),
    ) {
        $week = [];
        foreach ($weekly as $row) {
            if ($row['weekday'] < 1 || $row['weekday'] > 7) {
                throw new \InvalidArgumentException('A weekday is 1 (Monday) to 7 (Sunday)');
            }
            $week[$row['weekday']][] = ['opens' => $row['opens'], 'closes' => $row['closes']];
        }
        ksort($week);
        $this->week = array_map(self::inOrder(...), $week);
        $byDate = [];
        foreach ($dates as $row) {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $row['date']);
            if ($day === false || $day->format('Y-m-d') !== $row['date']) {
                throw new \InvalidArgumentException('"' . $row['date'] . '" is not a date such as 2026-12-31');
            }
            if (isset($byDate[$row['date']])) {
                throw new \InvalidArgumentException($row['date'] . ' is there twice');
            }
            $byDate[$row['date']] = ['times' => self::inOrder($row['times']), 'note' => $row['note'] ?? []];
        }
        ksort($byDate);
        $this->dates = $byDate;
    }

    /** Whether anyone has written any hours. Without any it is always open. */
    public function isSet(): bool
    {
        return $this->week !== [] || $this->dates !== [];
    }

    public function isOpen(\DateTimeInterface $at): bool
    {
        return !$this->isSet() || $this->spanAt($at) !== null;
    }

    /** When it closes, if it is open at this moment and has hours. */
    public function closesAt(\DateTimeInterface $at): ?\DateTimeImmutable
    {
        $span = $this->isSet() ? $this->spanAt($at) : null;
        if ($span === null) {
            return null;
        }
        // Hours that run straight on (until midnight, then from midnight) are one.
        for ($i = 0; $i < 14; $i++) {
            $next = $this->spanAt($span[1]);
            if ($next === null || $next[1] <= $span[1]) {
                break;
            }
            $span = $next;
        }

        return $span[1];
    }

    /** When it next opens, if it is closed at this moment; null when not in the next {@see self::LOOK_AHEAD_DAYS} days. */
    public function nextOpening(\DateTimeInterface $at): ?\DateTimeImmutable
    {
        if ($this->isOpen($at)) {
            return null;
        }
        $day = $this->midnight($at);
        for ($i = 0; $i <= self::LOOK_AHEAD_DAYS; $i++) {
            foreach ($this->spansOf($day) as [$start]) {
                if ($start > $at) {
                    return $start;
                }
            }
            $day = $day->modify('+1 day');
        }

        return null;
    }

    /**
     * The times of one date, the place's own: its exception, or its weekday's.
     *
     * @return list<array{opens: string, closes: string}>
     */
    public function on(string $date): array
    {
        return isset($this->dates[$date])
            ? $this->dates[$date]['times']
            : $this->week[(int) (new \DateTimeImmutable($date))->format('N')] ?? [];
    }

    /** @return list<array{weekday: int, opens: string, closes: string}> */
    public function weekly(): array
    {
        $out = [];
        foreach ($this->week as $weekday => $times) {
            foreach ($times as $time) {
                $out[] = ['weekday' => $weekday] + $time;
            }
        }

        return $out;
    }

    /** @return list<array{date: string, times: list<array{opens: string, closes: string}>, note: array<string, string>}> */
    public function dates(): array
    {
        $out = [];
        foreach ($this->dates as $date => $row) {
            $out[] = ['date' => (string) $date] + $row;
        }

        return $out;
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|null */
    private function spanAt(\DateTimeInterface $at): ?array
    {
        $today = $this->midnight($at);
        // Yesterday first: its evening may run past midnight into today.
        foreach ([$today->modify('-1 day'), $today] as $day) {
            foreach ($this->spansOf($day) as $span) {
                if ($span[0] <= $at && $at < $span[1]) {
                    return $span;
                }
            }
        }

        return null;
    }

    /** @return list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> */
    private function spansOf(\DateTimeImmutable $day): array
    {
        return array_map(static function (array $time) use ($day): array {
            $end = $time['closes'] <= $time['opens'] ? $day->modify('+1 day') : $day;

            return [
                $day->setTime((int) substr($time['opens'], 0, 2), (int) substr($time['opens'], 3, 2)),
                $end->setTime((int) substr($time['closes'], 0, 2), (int) substr($time['closes'], 3, 2)),
            ];
        }, $this->on($day->format('Y-m-d')));
    }

    private function midnight(\DateTimeInterface $at): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($at)->setTimezone($this->timeZone)->setTime(0, 0);
    }

    /**
     * @param list<array{opens: string, closes: string}> $times
     * @return list<array{opens: string, closes: string}>
     */
    private static function inOrder(array $times): array
    {
        foreach ($times as $time) {
            foreach ([$time['opens'], $time['closes']] as $clock) {
                if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $clock) !== 1) {
                    throw new \InvalidArgumentException('"' . $clock . '" is not a time such as 08:30');
                }
            }
        }
        usort($times, static fn (array $a, array $b): int => strcmp($a['opens'], $b['opens']));
        foreach ($times as $i => $time) {
            $next = $times[$i + 1] ?? null;
            if ($next !== null && ($time['closes'] <= $time['opens'] || $time['closes'] > $next['opens'])) {
                throw new \InvalidArgumentException($time['opens'] . ' to ' . $time['closes'] . ' overlaps ' . $next['opens'] . ' to ' . $next['closes']);
            }
        }

        return $times;
    }
}
