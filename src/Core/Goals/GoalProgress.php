<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

/**
 * How far a goal has come, and the verdict that sets it against the time gone
 * (WHIT-1512, design section 48 §3). Progress is in hundredths of a percent,
 * 0 to 10000; null means there is nothing to count yet.
 *
 * | Verdict      | When                                              |
 * | ------------ | ------------------------------------------------- |
 * | Just started | Less than 10% of the period has gone              |
 * | On track     | Progress is at most 10 points behind the time gone |
 * | Behind       | More than 10 points behind                        |
 * | Reached      | The target is met                                 |
 * | Missed       | The period ended before that                      |
 *
 * A closed goal keeps the verdict it was closed with (reached, missed or
 * dropped). No verdict ever ranks one person against another (GK.5).
 */
final class GoalProgress
{
    public const JUST_STARTED = 'just_started';
    public const ON_TRACK = 'on_track';
    public const BEHIND = 'behind';
    public const REACHED = 'reached';
    public const MISSED = 'missed';
    public const DROPPED = 'dropped';
    /** Nothing counted or typed yet, after the first tenth of the period. */
    public const NO_PROGRESS = 'no_progress';

    public const VERDICTS = [self::JUST_STARTED, self::ON_TRACK, self::BEHIND, self::REACHED, self::MISSED, self::DROPPED, self::NO_PROGRESS];

    public const FULL = 10000;
    /** Ten points, in hundredths of a percent. */
    private const SLACK = 1000;

    /** The share of the period gone by the end of `today`, 0 to 10000. */
    public static function timeGone(string $from, string $to, string $today): int
    {
        if ($today < $from) {
            return 0;
        }
        if ($today >= $to) {
            return self::FULL;
        }
        $days = self::days($from, $to) + 1;
        $gone = self::days($from, $today) + 1;

        return (int) floor($gone * self::FULL / $days);
    }

    public static function verdict(?int $progress, string $from, string $to, string $today): string
    {
        if ($progress !== null && $progress >= self::FULL) {
            return self::REACHED;
        }
        if ($today > $to) {
            return self::MISSED;
        }
        $gone = self::timeGone($from, $to, $today);
        if ($gone < self::SLACK) {
            return self::JUST_STARTED;
        }
        if ($progress === null) {
            return self::NO_PROGRESS;
        }

        return $gone - $progress <= self::SLACK ? self::ON_TRACK : self::BEHIND;
    }

    /**
     * The way covered from the starting value to the target, in either
     * direction: a target below the start is reached by going down.
     */
    public static function fromKpi(int $latest, int $start, int $target): int
    {
        if ($target === $start) {
            return ($target >= $start ? $latest >= $target : $latest <= $target) ? self::FULL : 0;
        }

        return self::clamp((int) floor(($latest - $start) * self::FULL / ($target - $start)));
    }

    /**
     * The average of the goals below; those with nothing counted yet are left out.
     *
     * @param list<int|null> $progress
     */
    public static function average(array $progress): ?int
    {
        $known = array_values(array_filter($progress, static fn (?int $p): bool => $p !== null));

        return $known === [] ? null : self::clamp((int) floor(array_sum($known) / count($known)));
    }

    /**
     * A percentage a person typed, such as "42" or "42.5", in hundredths.
     */
    public static function typed(mixed $value): int
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || preg_match('/^\s*(\d{1,3})(?:\.(\d{1,2}))?\s*%?\s*$/', $value, $m) !== 1) {
            throw GoalsRejectedException::field('progress', 'Type how far it has come, from 0 to 100', code: 'percentage');
        }
        $bp = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
        if ($bp > self::FULL) {
            throw GoalsRejectedException::field('progress', 'Type how far it has come, from 0 to 100', code: 'percentage');
        }

        return $bp;
    }

    private static function clamp(int $bp): int
    {
        return max(0, min(self::FULL, $bp));
    }

    private static function days(string $from, string $to): int
    {
        return (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->format('%r%a');
    }
}
