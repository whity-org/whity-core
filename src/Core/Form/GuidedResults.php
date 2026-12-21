<?php

declare(strict_types=1);

namespace Whity\Core\Form;

/**
 * What a test of the guided way shows so far (WHIT-1707), by the version each person
 * was GIVEN, whatever they switched to.
 *
 * It names a faster version only with enough finished forms on both sides and a
 * difference chance would rarely give; until then it says so.
 */
final class GuidedResults
{
    /** Finished forms each version needs before the two are compared at all. */
    public const ENOUGH = 20;

    /** Quiet for this long with nothing sent: they stopped, rather than being partway. */
    public const STOPPED_AFTER = 86400;

    /** Two-sided 5%. */
    private const Z = 1.96;

    /**
     * @param list<array<string, mixed>> $rows     {@see GuidedRuns::listForForm()}
     * @param list<array<string, mixed>> $sections {@see FormRenderer::sectionsOf()}
     * @return array<string, mixed>
     */
    public static function of(array $rows, array $sections, int $now): array
    {
        $by = [GuidedRuns::NORMAL => [], GuidedRuns::GUIDED => []];
        $excluded = [GuidedRuns::EXCLUDED_DRAFT => 0, GuidedRuns::EXCLUDED_STAFF => 0, GuidedRuns::EXCLUDED_EDIT => 0];
        $since = null;
        foreach ($rows as $row) {
            if ($row['excluded'] !== null) {
                $excluded[(string) $row['excluded']] = ($excluded[(string) $row['excluded']] ?? 0) + 1;
                continue;
            }
            $by[(string) $row['assigned']][] = $row;
            $since = $since === null ? (string) $row['opened_at'] : min($since, (string) $row['opened_at']);
        }

        $versions = [];
        $active = [];
        foreach ($by as $version => $people) {
            [$versions[$version], $active[$version]] = self::version($people, $sections, $now);
        }

        return [
            'since' => $since === null ? null : gmdate('Y-m-d\TH:i:s\Z', GuidedRuns::epoch($since)),
            'normal' => $versions[GuidedRuns::NORMAL],
            'guided' => $versions[GuidedRuns::GUIDED],
            'not_counted' => [
                'already_started' => $excluded[GuidedRuns::EXCLUDED_DRAFT] + $excluded[GuidedRuns::EXCLUDED_EDIT],
                'staff' => $excluded[GuidedRuns::EXCLUDED_STAFF],
            ],
            'enough' => self::ENOUGH,
            'conclusion' => self::conclusion($active[GuidedRuns::NORMAL], $active[GuidedRuns::GUIDED]),
        ];
    }

    /**
     * @param list<array<string, mixed>> $people
     * @param list<array<string, mixed>> $sections
     * @return array{0: array<string, mixed>, 1: list<int>}
     */
    private static function version(array $people, array $sections, int $now): array
    {
        $started = $finished = $switched = $finishedInOther = 0;
        $active = $elapsed = $stopped = $kept = $changed = [];
        foreach ($people as $row) {
            if ($row['started_at'] === null) {
                continue;
            }
            $started++;
            $switched += (int) $row['switches'] > 0 ? 1 : 0;
            if ($row['submitted_at'] !== null) {
                $finished++;
                $finishedInOther += $row['submitted_in'] !== $row['assigned'] ? 1 : 0;
                // Nothing heard before it was sent is an unknown time, not a fast one.
                if ((int) $row['active_seconds'] > 0) {
                    $active[] = (int) $row['active_seconds'];
                }
                if (($row['suggestions_kept'] ?? null) !== null) {
                    $kept[] = (int) $row['suggestions_kept'];
                    $changed[] = (int) $row['suggestions_changed'];
                }
                $elapsed[] = GuidedRuns::epoch((string) $row['submitted_at']) - GuidedRuns::epoch((string) $row['opened_at']);
            } elseif ($now - GuidedRuns::epoch((string) $row['last_seen_at']) >= self::STOPPED_AFTER) {
                $step = (int) $row['furthest_step'];
                $stopped[$step] = ($stopped[$step] ?? 0) + 1;
            }
        }

        $most = null;
        if ($stopped !== []) {
            ksort($stopped);
            $step = (int) array_search(max($stopped), $stopped, true);
            $most = [
                'step' => $step + 1,
                'review' => $step >= count($sections),
                'title' => $sections[$step]['title'] ?? null,
                'people' => $stopped[$step],
            ];
        }

        return [[
            'opened' => count($people),
            'started' => $started,
            'finished' => $finished,
            'finished_share' => self::share($finished, $started),
            'median_active_seconds' => self::median($active),
            'median_elapsed_seconds' => self::median($elapsed),
            'switched' => $switched,
            'switched_share' => self::share($switched, $started),
            'finished_in_other' => $finishedInOther,
            'stopped' => array_sum($stopped),
            'stopped_most_at' => $most,
            // WHIT-1710: per form sent with suggestions in it. Counts, never which or what.
            'suggestions' => $kept === [] ? null : [
                'forms' => count($kept),
                'kept' => array_sum($kept),
                'changed' => array_sum($changed),
                'kept_each' => round(array_sum($kept) / count($kept), 1),
                'changed_each' => round(array_sum($changed) / count($kept), 1),
            ],
        ], $active];
    }

    /**
     * Whether filling took less time in one version: a rank test, so one form left
     * open over lunch can't decide it.
     *
     * @param list<int> $normal
     * @param list<int> $guided
     */
    public static function conclusion(array $normal, array $guided): string
    {
        $n = count($normal);
        $g = count($guided);
        if ($n < self::ENOUGH || $g < self::ENOUGH) {
            return 'too_few';
        }

        $all = array_merge(
            array_map(static fn (int $v): array => [$v, false], $normal),
            array_map(static fn (int $v): array => [$v, true], $guided),
        );
        usort($all, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $count = $n + $g;
        $guidedRanks = 0.0;
        $ties = 0.0;
        for ($from = 0; $from < $count; $from = $to) {
            for ($to = $from + 1; $to < $count && $all[$to][0] === $all[$from][0]; $to++);
            $size = $to - $from;
            $ties += $size ** 3 - $size;
            for ($i = $from; $i < $to; $i++) {
                // Equal times share the middle of the ranks they take up.
                $guidedRanks += $all[$i][1] ? ($from + 1 + $to) / 2 : 0;
            }
        }
        $expected = $g * ($count + 1) / 2;
        $variance = $n * $g / 12 * ($count + 1 - $ties / ($count * ($count - 1)));
        if ($variance <= 0) {
            return 'no_clear_difference';
        }
        $z = ($guidedRanks - $expected) / sqrt($variance);

        return $z <= -self::Z ? 'guided_faster' : ($z >= self::Z ? 'normal_faster' : 'no_clear_difference');
    }

    private static function share(int $part, int $whole): ?float
    {
        return $whole === 0 ? null : round($part / $whole, 4);
    }

    /** @param list<int> $values */
    private static function median(array $values): ?int
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1 ? $values[$middle] : (int) round(($values[$middle - 1] + $values[$middle]) / 2);
    }
}
