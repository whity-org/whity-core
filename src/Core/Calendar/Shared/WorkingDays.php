<?php

declare(strict_types=1);

namespace Whity\Core\Calendar\Shared;

use Whity\Core\Calendar\CalendarRejectedException;

/**
 * Working days for the workspace or a unit (WHIT-1565, design section 49 §7,
 * SH.11): a day that is not a weekend day (`calendar.weekend_days`) and not
 * closed for that unit ({@see Closures}). Nothing else counts, so "reviewed
 * within 15 working days" means the same thing everywhere.
 *
 * Counted at most {@see MAX_DAYS} ahead.
 */
final class WorkingDays
{
    /** About three years. */
    public const MAX_DAYS = 1100;

    /** @param \Closure(int): list<int> $weekendDays tenant => ISO weekdays (1 = Monday … 7 = Sunday) */
    public function __construct(
        private readonly Closures $closures,
        private readonly \Closure $weekendDays,
    ) {
    }

    /**
     * Every day of `[from, to]` and whether it is a working day; a day that is
     * not says why.
     *
     * @return list<array{date: string, working: bool, why: ?string, closure: ?array{event_id: int, ou_id: ?int, titles: array<string, string>}}>
     */
    public function days(int $tenantId, ?int $ouId, string $from, string $to): array
    {
        [$from, $to] = self::span($from, $to);
        $weekend = array_fill_keys(($this->weekendDays)($tenantId), true);
        $closed = $this->closed($tenantId, $ouId, $from, $to);
        $out = [];
        for ($day = new \DateTimeImmutable($from), $last = new \DateTimeImmutable($to); $day <= $last; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $closure = $closed[$date] ?? null;
            $isWeekend = isset($weekend[(int) $day->format('N')]);
            $out[] = [
                'date' => $date,
                'working' => !$isWeekend && $closure === null,
                'why' => $closure !== null ? 'closed' : ($isWeekend ? 'weekend' : null),
                'closure' => $closure,
            ];
        }

        return $out;
    }

    public function isWorkingDay(int $tenantId, ?int $ouId, string $date): bool
    {
        return $this->days($tenantId, $ouId, $date, $date)[0]['working'];
    }

    /** How many working days lie in `[from, to]`, both days counted. */
    public function count(int $tenantId, ?int $ouId, string $from, string $to): int
    {
        return count(array_filter($this->days($tenantId, $ouId, $from, $to), static fn (array $d): bool => $d['working']));
    }

    /**
     * The day `n` working days after `from`, not counting `from` itself, so
     * 1 is the next working day. 0 is `from` when it is a working day, else
     * the next one.
     */
    public function add(int $tenantId, ?int $ouId, string $from, int $n): string
    {
        $from = SharedEvents::day($from, 'from');
        if ($n < 0 || $n > 750) {
            throw CalendarRejectedException::field('days', 'days is a whole number from 0 to 750');
        }
        $last = (new \DateTimeImmutable($from))->modify('+' . (self::MAX_DAYS - 1) . ' days')->format('Y-m-d');
        $left = $n;
        foreach ($this->days($tenantId, $ouId, $from, $last) as $i => $day) {
            if (!$day['working'] || ($i === 0 && $n > 0)) {
                continue;
            }
            if ($left <= 1) {
                return $day['date'];
            }
            $left--;
        }
        throw new CalendarRejectedException('There are not that many working days in the next three years.', 422, ['field' => 'days']);
    }

    /**
     * @return array<string, array{event_id: int, ou_id: ?int, titles: array<string, string>}>
     */
    private function closed(int $tenantId, ?int $ouId, string $from, string $to): array
    {
        // Closures reads at most MAX_RANGE_DAYS at once.
        $out = [];
        for ($start = $from; $start <= $to;) {
            $end = min($to, (new \DateTimeImmutable($start))->modify('+' . (SharedEvents::MAX_RANGE_DAYS - 1) . ' days')->format('Y-m-d'));
            $out += $this->closures->days($tenantId, $ouId, $start, $end);
            $start = (new \DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
        }

        return $out;
    }

    /** @return array{0: string, 1: string} */
    private static function span(string $from, string $to): array
    {
        $from = SharedEvents::day($from, 'from');
        $to = SharedEvents::day($to, 'to');
        if ($to < $from) {
            throw CalendarRejectedException::field('to', 'to is on or after from');
        }
        if (SharedEvents::daysBetween($from, $to) >= self::MAX_DAYS) {
            throw CalendarRejectedException::field('to', 'Ask for at most ' . self::MAX_DAYS . ' days at once');
        }

        return [$from, $to];
    }
}
