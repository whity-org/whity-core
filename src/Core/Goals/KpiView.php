<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use Whity\Core\Db\DbBool;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\RBAC\CorePermissions;
use Whity\Sdk\Metrics\Metric;

/**
 * What one person may see of a KPI (WHIT-1511, design section 48 §10, GK.6).
 *
 * SEEING A KPI NEVER OPENS ITS DATA. A counted KPI follows the permission of
 * the data behind it: without it, a person gets the name, the dates and the
 * verdict, and no amount, target or trend. A holder may show the number to
 * everyone. A typed or sent KPI has no data behind it, so its owner and the
 * managers always see it, and everyone else unless it was hidden.
 *
 * Every answer of the API about a KPI is built here, so this is the one place
 * a number could slip out.
 */
final class KpiView
{
    public const NO_TARGET = 'no_target';
    public const NOT_COUNTED = 'not_counted';
    public const REACHED = 'reached';
    public const NOT_YET = 'not_yet';
    public const MISSED = 'missed';

    public const VERDICTS = [self::NO_TARGET, self::NOT_COUNTED, self::REACHED, self::NOT_YET, self::MISSED];

    /** Periods in a trend. */
    public const TREND = 12;

    /**
     * Whether the KPI exists for this person: the whole company's does, a
     * branch's or a unit's for those who reach it, and a deleted one's for managers.
     *
     * @param array<string, mixed> $row
     */
    public static function exists(array $row, KpiViewer $viewer): bool
    {
        if (!DbBool::of($row['for_branch']) && !DbBool::of($row['for_ou'] ?? false)) {
            return true;
        }
        $ou = InventoryDb::int($row['ou_id']);

        return $ou === null ? $viewer->manages() : $viewer->reaches($ou);
    }

    /**
     * Whether the person may see the number in its own right, whatever was shown to everyone.
     *
     * @param array<string, mixed> $row
     */
    public static function holdsData(array $row, KpiViewer $viewer): bool
    {
        if ($row['source'] !== KpiValues::COUNTED) {
            return self::answersFor($row, $viewer);
        }
        $permission = $row['data_permission'];

        return is_string($permission) && $permission !== '' && $viewer->reads($permission, InventoryDb::int($row['ou_id'] ?? null));
    }

    /** @param array<string, mixed> $row */
    public static function sees(array $row, KpiViewer $viewer): bool
    {
        return DbBool::of($row['shown_to_all']) || self::holdsData($row, $viewer);
    }

    /**
     * The KPI's owner, or someone who manages them all.
     *
     * @param array<string, mixed> $row
     */
    public static function answersFor(array $row, KpiViewer $viewer): bool
    {
        return $viewer->manages() || InventoryDb::int($row['owner_profile_id']) === $viewer->profileId;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $values current ones, newest period first
     * @param list<array<string, mixed>> $targets by date
     * @param Metric|null $metric null when it isn't counted, or its plugin is off here
     * @param string $today the workspace's day
     * @param array<string, array<string, string>> $periodNames for the `period` cadence: a period's names by its first day
     * @return array<string, mixed>
     */
    public static function of(array $row, array $values, array $targets, ?Metric $metric, KpiViewer $viewer, string $today, array $periodNames = []): array
    {
        $sees = self::sees($row, $viewer);
        $latest = $values[0] ?? null;
        $complete = null;
        foreach ($values as $v) {
            if (self::isOver($v, $today)) {
                $complete = $v;
                break;
            }
        }
        $target = self::targetFor($targets, $complete !== null ? self::day($complete['period_from']) : $today);
        $archived = $row['archived_at'] !== null;
        $counted = $row['source'] === KpiValues::COUNTED;

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'names' => LocalizedText::decode($row['names']),
            'description' => (string) $row['description'],
            'source' => (string) $row['source'],
            'metric' => $counted ? ['key' => (string) $row['metric_key'], 'label' => $metric?->label(), 'available' => $metric !== null] : null,
            'unit' => (string) $row['unit'],
            'currency' => self::nullable($row['currency']),
            'direction' => (string) $row['direction'],
            'cadence' => (string) $row['cadence'],
            'period_calendar' => $row['cadence'] === Metric::PERIOD ? [
                'id' => InventoryDb::int($row['period_calendar_id'] ?? null),
                'name' => self::nullable($row['calendar_name'] ?? null),
                'names' => LocalizedText::decode($row['calendar_names'] ?? null),
            ] : null,
            'branch' => DbBool::of($row['for_branch']) ? ['id' => InventoryDb::int($row['ou_id']), 'name' => self::nullable($row['ou_name'])] : null,
            'ou' => DbBool::of($row['for_ou'] ?? false) ? ['id' => InventoryDb::int($row['ou_id']), 'name' => self::nullable($row['ou_name'])] : null,
            'owner' => $row['owner_profile_id'] === null ? null : ['profile_id' => (int) $row['owner_profile_id'], 'name' => (string) $row['owner_name']],
            'shown_to_all' => DbBool::of($row['shown_to_all']),
            'archived' => $archived,
            'number_visible' => $sees,
            'count_failed' => DbBool::of($row['count_failed']),
            'latest' => $latest === null ? null : self::value($latest, $row, $today, $sees, $periodNames),
            'last_complete' => $complete === null ? null : self::value($complete, $row, $today, $sees, $periodNames),
            'target' => $target === null ? null : self::target($target, $row, $sees),
            'verdict' => self::verdict($complete, $target, (string) $row['direction']),
            'trend' => $sees ? array_map(static fn (array $v): array => self::value($v, $row, $today, true, $periodNames), array_reverse(array_slice($values, 0, self::TREND))) : [],
            'can' => [
                'edit' => $viewer->manages(),
                'edit_targets' => $viewer->manages() && $sees,
                'show_to_all' => $viewer->manages() && self::holdsData($row, $viewer),
                'enter' => $row['source'] === KpiValues::TYPED && !$archived && !$viewer->system && $viewer->may(CorePermissions::KPIS_ENTER) && self::answersFor($row, $viewer),
                'count' => $counted && !$archived && self::answersFor($row, $viewer),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $v
     * @param array<string, mixed> $row
     * @param array<string, array<string, string>> $periodNames a calendar period's names by its first day
     * @return array<string, mixed>
     */
    public static function value(array $v, array $row, string $today, bool $sees, array $periodNames = []): array
    {
        $others = (string) $v['other_currencies'];
        $from = self::day($v['period_from']);

        return [
            'period_from' => $from,
            'period_to' => self::day($v['period_to']),
            'period_names' => $periodNames[$from] ?? null,
            'running' => !self::isOver($v, $today),
            'value' => $sees ? KpiAmount::text((int) $v['amount'], (string) $row['unit'], self::nullable($row['currency'])) : null,
            'source' => (string) $v['source'],
            'by' => $v['author_profile_id'] === null ? null : ['profile_id' => (int) $v['author_profile_id'], 'name' => (string) $v['author_name']],
            'at' => self::at($v['recorded_at']),
            'other_currencies' => $sees && $others !== '' ? explode(',', $others) : [],
        ];
    }

    /**
     * @param array<string, mixed> $t
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function target(array $t, array $row, bool $sees): array
    {
        return ['by_date' => self::day($t['by_date']), 'value' => $sees ? KpiAmount::text((int) $t['amount'], (string) $row['unit'], self::nullable($row['currency'])) : null];
    }

    public static function at(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? str_replace(' ', 'T', substr($value, 0, 19)) . 'Z' : null;
    }

    /**
     * Whether a value is the period's last word: the period has ended, and a
     * counted one was counted after that.
     *
     * @param array<string, mixed> $v
     */
    private static function isOver(array $v, string $today): bool
    {
        return self::day($v['period_to']) < $today && !($v['source'] === KpiValues::COUNTED && DbBool::of($v['while_running']));
    }

    /**
     * The target a period works towards: the next one by date, or the last
     * one once all have passed, which then is the level to keep.
     *
     * @param list<array<string, mixed>> $targets by date
     * @return array<string, mixed>|null
     */
    private static function targetFor(array $targets, string $periodFrom): ?array
    {
        foreach ($targets as $t) {
            if (self::day($t['by_date']) >= $periodFrom) {
                return $t;
            }
        }

        return $targets === [] ? null : $targets[count($targets) - 1];
    }

    /**
     * The last complete period against its target; a running period is never judged.
     *
     * @param array<string, mixed>|null $complete
     * @param array<string, mixed>|null $target
     */
    private static function verdict(?array $complete, ?array $target, string $direction): string
    {
        if ($target === null) {
            return self::NO_TARGET;
        }
        if ($complete === null) {
            return self::NOT_COUNTED;
        }
        $reached = $direction === Metric::DOWN ? (int) $complete['amount'] <= (int) $target['amount'] : (int) $complete['amount'] >= (int) $target['amount'];
        if ($reached) {
            return self::REACHED;
        }

        return self::day($target['by_date']) > self::day($complete['period_to']) ? self::NOT_YET : self::MISSED;
    }

    private static function day(mixed $value): string
    {
        return substr((string) $value, 0, 10);
    }

    private static function nullable(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
