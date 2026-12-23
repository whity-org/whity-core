<?php

declare(strict_types=1);

namespace Whity\Core\Look;

use PDO;

/**
 * What a comparison of looks showed (WHIT-1819, design section 55 "What is
 * measured"): totals for each look, by the look people were given first.
 *
 * TWO RULES. A group of one to four people is never shown, nor anything that
 * would give it away: null stands for "under five". And no winner is named
 * before there are enough people and a difference chance wouldn't make.
 */
final class LookResults
{
    /** A smaller group is never shown apart. */
    public const SMALLEST_GROUP = 5;
    /** People for each look who tried both, before a winner is named (LC.2). */
    public const ENOUGH = 30;
    /** People with their names in the way are deleted this long after the end. */
    public const KEEP_DAYS = 30;

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function of(int $comparisonId): array
    {
        $stmt = $this->db->prepare('SELECT looks, result FROM look_comparisons WHERE id = :id');
        $stmt->execute([':id' => $comparisonId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new LookRefused('There is no such comparison.', 404);
        }
        $kept = $row['result'] === null ? null : json_decode((string) $row['result'], true);

        return is_array($kept) ? $kept : $this->work($comparisonId, array_column(LookForPerson::looksOf($row), 'skin'));
    }

    /** Thirty days after the end: the totals stay, everybody's row goes. How many comparisons were put away. */
    public function putAway(\DateTimeImmutable $now): int
    {
        $stmt = $this->db->prepare("SELECT id FROM look_comparisons WHERE status <> 'running' AND result IS NULL AND closed_at < :before");
        $stmt->execute([':before' => $now->modify('-' . self::KEEP_DAYS . ' days')->format('Y-m-d H:i:s')]);
        $ids = array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN));
        foreach ($ids as $id) {
            $result = json_encode($this->of($id), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $this->db->beginTransaction();
            try {
                $this->db->prepare('UPDATE look_comparisons SET result = :result WHERE id = :id')->execute([':result' => $result, ':id' => $id]);
                $this->db->prepare('DELETE FROM look_comparison_people WHERE comparison_id = :id')->execute([':id' => $id]);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        }

        return count($ids);
    }

    /**
     * @param list<string> $looks
     * @return array<string, mixed>
     */
    private function work(int $id, array $looks): array
    {
        $people = $this->people($id);
        $jobs = $this->jobs($id);
        $of = static fn (string $look): array => array_values(array_filter($people, static fn (array $one): bool => $one['given'] === $look));
        $tried = array_values(array_filter($people, static fn (array $one): bool => (int) $one['tries'] > 0));
        $given = array_combine($looks, array_map(static fn (string $look): int => count($of($look)), $looks));
        $triedBy = array_combine($looks, array_map(static fn (string $look): int => count(array_filter($tried, static fn (array $one): bool => $one['given'] === $look)), $looks));
        $keptBy = array_combine($looks, array_map(static fn (string $look): int => count(array_filter($tried, static fn (array $one): bool => $one['shown'] === $look)), $looks));

        // Those who tried it, beside those who didn't: either small group gives the other one away.
        $open = !self::small([...array_values($triedBy), ...array_values($keptBy)]);
        foreach ($looks as $look) {
            $open = $open && !self::small([$given[$look] - $triedBy[$look]]);
        }

        return [
            'people' => self::small(array_values($given)) ? null : array_sum($given),
            'tried' => $open ? count($tried) : null,
            'verdict' => $this->verdict($triedBy, $keptBy),
            'more_kept' => self::moreKept($keptBy),
            'looks' => array_map(fn (string $look): array => [
                'skin' => $look,
                'people' => self::shown($given[$look]),
                'tried' => $open ? $triedBy[$look] : null,
                'kept' => $open ? $keptBy[$look] : null,
                'range' => $open && count($tried) > 0 ? self::range($keptBy[$look], count($tried)) : null,
                ...$this->answers($of($look)),
                ...$this->use($jobs[$look] ?? [], $given[$look]),
            ], $looks),
        ];
    }

    /**
     * @param array<string, int> $tried
     * @param array<string, int> $kept
     * @return string too_few, no_difference, or the skin more people keep
     */
    private function verdict(array $tried, array $kept): string
    {
        $all = array_sum($tried);
        if ($tried === [] || min($tried) < self::ENOUGH) {
            return 'too_few';
        }
        arsort($kept);
        $ranges = array_map(static fn (int $one): array => self::range($one, $all), array_values($kept));

        return $ranges[0][0] > $ranges[1][1] ? (string) array_key_first($kept) : 'no_difference';
    }

    /**
     * The look most of those who tried both use now, without a number; null while they are under five or even.
     *
     * @param array<string, int> $kept
     */
    private static function moreKept(array $kept): ?string
    {
        arsort($kept);
        $most = array_values($kept);

        return array_sum($kept) >= self::SMALLEST_GROUP && $most[0] > $most[1] ? (string) array_key_first($kept) : null;
    }

    /**
     * @param list<array<string, mixed>> $people
     * @return array{answers: ?int, not_now: ?int, ease: ?float, eases: list<int>|null, notes: list<string>|null}
     */
    private function answers(array $people): array
    {
        $given = array_values(array_filter($people, static fn (array $one): bool => $one['ease'] !== null));
        $notNow = count(array_filter($people, static fn (array $one): bool => $one['asked_on'] !== null && $one['ease'] === null));
        $eases = array_map(static fn (int $ease): int => count(array_filter($given, static fn (array $one): bool => (int) $one['ease'] === $ease)), [1, 2, 3, 4, 5]);
        $notes = array_values(array_map(static fn (array $one): string => (string) $one['note'], array_filter($given, static fn (array $one): bool => $one['note'] !== null)));
        // In no order anybody could follow back to a person.
        sort($notes);
        $enough = count($given) >= self::SMALLEST_GROUP;

        return [
            'answers' => self::shown(count($given)),
            'not_now' => self::shown($notNow),
            'ease' => $enough ? round(array_sum(array_map(static fn (array $one): int => (int) $one['ease'], $given)) / count($given), 1) : null,
            'eases' => $enough && !self::small($eases) ? $eases : null,
            'notes' => count($notes) >= self::SMALLEST_GROUP ? $notes : null,
        ];
    }

    /**
     * @param array<string, array<int, int>> $jobs job => band => total
     * @return array{days: ?int, errors: ?float, jobs: list<array{job: string, started: int, finished: int, seconds: ?int}>}
     */
    private function use(array $jobs, int $people): array
    {
        if ($people < self::SMALLEST_GROUP) {
            return ['days' => null, 'errors' => null, 'jobs' => []];
        }
        $days = $jobs[LookCounts::DAYS][0] ?? 0;
        $errors = $jobs[LookCounts::ERRORS][0] ?? 0;
        unset($jobs[LookCounts::DAYS], $jobs[LookCounts::ERRORS]);
        ksort($jobs);
        $list = [];
        foreach ($jobs as $job => $bands) {
            $started = $bands[0] ?? 0;
            unset($bands[0]);
            // A handful of times is one or two people's.
            if ($started >= self::SMALLEST_GROUP) {
                $list[] = ['job' => (string) $job, 'started' => $started, 'finished' => min($started, array_sum($bands)), 'seconds' => array_sum($bands) >= self::SMALLEST_GROUP ? LookCounts::usualSeconds($bands) : null];
            }
        }

        return ['days' => $days, 'errors' => $days > 0 ? round($errors * 100 / $days, 1) : null, 'jobs' => $list];
    }

    /** @return list<array<string, mixed>> */
    private function people(int $id): array
    {
        $stmt = $this->db->prepare('SELECT given, shown, tries, asked_on, ease, note FROM look_comparison_people WHERE comparison_id = :id');
        $stmt->execute([':id' => $id]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string, array<string, array<int, int>>> look => job => band => total */
    private function jobs(int $id): array
    {
        $stmt = $this->db->prepare('SELECT look, job, band, SUM(total) AS total FROM look_comparison_jobs WHERE comparison_id = :id GROUP BY look, job, band');
        $stmt->execute([':id' => $id]);
        $jobs = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $jobs[(string) $row['look']][(string) $row['job']][(int) $row['band']] = (int) $row['total'];
        }

        return $jobs;
    }

    /** A group's size; null for one to four people. */
    private static function shown(int $people): ?int
    {
        return self::small([$people]) ? null : $people;
    }

    /** @param list<int> $groups */
    private static function small(array $groups): bool
    {
        return array_filter($groups, static fn (int $people): bool => $people > 0 && $people < self::SMALLEST_GROUP) !== [];
    }

    /**
     * The share in percent, as the range the real one is in 95 times of 100 (Wilson's).
     *
     * @return array{float, float}
     */
    public static function range(int $part, int $all): array
    {
        $z = 1.96;
        $share = $part / $all;
        $middle = $share + $z ** 2 / (2 * $all);
        $width = $z * sqrt($share * (1 - $share) / $all + $z ** 2 / (4 * $all ** 2));
        $under = 1 + $z ** 2 / $all;

        return [round(max(0, ($middle - $width) / $under) * 100, 1), round(min(1, ($middle + $width) / $under) * 100, 1)];
    }
}
