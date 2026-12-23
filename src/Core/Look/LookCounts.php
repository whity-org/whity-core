<?php

declare(strict_types=1);

namespace Whity\Core\Look;

use PDO;

/**
 * Totals for each compared look and day (WHIT-1819): the only place that says
 * how a look is used, and nobody is in it.
 */
final class LookCounts
{
    /** Core's own rows, beside the jobs products name. No product can name one like these. */
    public const DAYS = '~days';
    public const ERRORS = '~errors';

    /** The most seconds in each band, from band 1 on. The last one has no end. */
    public const BANDS = [15, 30, 45, 60, 90, 120, 180, 240, 300, 420, 600, 900, 1200, 1800, 2700, 3600, 7200, 14400, 28800];

    public static function add(PDO $db, int $comparisonId, string $look, string $job, string $day, int $band = 0): void
    {
        $db->prepare(
            'INSERT INTO look_comparison_jobs (comparison_id, look, job, day, band, total) VALUES (:id, :look, :job, :day, :band, 1)
             ON CONFLICT (comparison_id, look, job, day, band) DO UPDATE SET total = look_comparison_jobs.total + 1'
        )->execute([':id' => $comparisonId, ':look' => $look, ':job' => $job, ':day' => $day, ':band' => $band]);
    }

    public static function band(int $seconds): int
    {
        foreach (self::BANDS as $at => $most) {
            if ($seconds <= $most) {
                return $at + 1;
            }
        }

        return count(self::BANDS) + 1;
    }

    /**
     * The middle time: half took less. Read off inside its band, so it is about right, never exact.
     *
     * @param array<int, int> $finished band => how many
     */
    public static function usualSeconds(array $finished): ?int
    {
        ksort($finished);
        $half = array_sum($finished) / 2;
        $before = 0;
        foreach ($finished as $band => $total) {
            if ($total > 0 && $before + $total >= $half) {
                $from = self::BANDS[$band - 2] ?? 0;
                $to = self::BANDS[$band - 1] ?? $from;

                return (int) round($from + ($to - $from) * ($half - $before) / $total);
            }
            $before += $total;
        }

        return null;
    }
}
