<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use DateTimeImmutable;
use DateTimeZone;
use Whity\Sdk\Metrics\Metric;

/**
 * The weeks, months and quarters a KPI is counted by (WHIT-1511), as the
 * workspace's own days: `[from, to]`, both included, `Y-m-d`.
 */
final class KpiPeriods
{
    public const CADENCES = [Metric::WEEK, Metric::MONTH, Metric::QUARTER];

    /**
     * With the periods of one of the workspace's own calendars (#2863), which
     * {@see KpiPeriodCalendars} answers: they are rows, not arithmetic.
     */
    public const ALL = [...self::CADENCES, Metric::PERIOD];

    /**
     * The period a day is in.
     *
     * @param int $weekStart 1 = Monday … 7 = Sunday
     * @return array{0: string, 1: string}
     */
    public static function containing(string $cadence, string $day, int $weekStart = 1): array
    {
        $d = self::day($day);
        switch ($cadence) {
            case Metric::WEEK:
                $from = $d->modify('-' . (((int) $d->format('N') - $weekStart + 7) % 7) . ' days');

                return [$from->format('Y-m-d'), $from->modify('+6 days')->format('Y-m-d')];
            case Metric::QUARTER:
                $month = intdiv((int) $d->format('n') - 1, 3) * 3 + 1;
                $from = $d->setDate((int) $d->format('Y'), $month, 1);

                return [$from->format('Y-m-d'), $from->modify('+3 months -1 day')->format('Y-m-d')];
            default:
                $from = $d->modify('first day of this month');

                return [$from->format('Y-m-d'), $from->modify('last day of this month')->format('Y-m-d')];
        }
    }

    /** @return array{0: string, 1: string} */
    public static function before(string $cadence, string $from, int $weekStart = 1): array
    {
        return self::containing($cadence, self::day($from)->modify('-1 day')->format('Y-m-d'), $weekStart);
    }

    /**
     * The period as two UTC moments, the second not included.
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
     */
    public static function moments(string $from, string $to, DateTimeZone $zone): array
    {
        $utc = new DateTimeZone('UTC');

        return [
            (new DateTimeImmutable($from . ' 00:00:00', $zone))->setTimezone($utc),
            (new DateTimeImmutable($to . ' 00:00:00', $zone))->modify('+1 day')->setTimezone($utc),
        ];
    }

    /** Whether a value is a real day written `Y-m-d`. */
    public static function isDay(mixed $value): bool
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d !== false && $d->format('Y-m-d') === $value;
    }

    private static function day(string $day): DateTimeImmutable
    {
        return new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone('UTC'));
    }
}
