<?php

declare(strict_types=1);

namespace Whity\Core\Calendar\Shared;

use Whity\Core\Calendar\BranchZones;
use Whity\Core\Calendar\Interval;
use Whity\Core\Db\DbBool;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Inventory\InventoryDb;

/**
 * The one rule for closed days (WHIT-1565, design section 49 §5, SH.8–SH.10):
 *
 *   A day is closed for a unit when there is a closure on that day in the
 *   workspace calendar, or in the calendar of that unit or of any unit above it.
 *
 * A closure is an all-day shared event in a category that closes. Bookings
 * (through {@see \Whity\Core\Calendar\BookingService}, where time off is
 * applied), opening hours ({@see \Whity\Core\Hours\OpeningHours}) and
 * {@see WorkingDays} all ask here, and nothing else keeps a list of its own.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class Closures
{
    public function __construct(private readonly InventoryDb $db)
    {
    }

    /**
     * The closed days of a unit (null: the workspace) in `[from, to]`, each
     * with the closure that closes it (the workspace's first, then the nearest
     * unit's).
     *
     * @return array<string, array{event_id: int, ou_id: ?int, titles: array<string, string>}> day => closure, in order
     */
    public function days(int $tenantId, ?int $ouId, string $from, string $to): array
    {
        $units = $ouId === null ? [] : UnitTree::of($this->db, $tenantId)->upFrom($ouId);
        $sql = 'SELECT e.id, e.ou_id, e.titles, e.start_date, e.end_date, c.closes
                  FROM calendar_shared_events e
                  JOIN calendar_shared_categories c ON c.id = e.category_id AND c.tenant_id = e.tenant_id
                 WHERE e.tenant_id = :tenant_id AND e.start_time IS NULL
                   AND e.start_date <= :to AND e.end_date >= :from
                   AND (e.ou_id IS NULL' . ($units === [] ? '' : ' OR e.ou_id IN (' . implode(',', array_map(intval(...), $units)) . ')') . ')
                 ORDER BY e.start_date, e.id';
        $rank = array_flip($units);
        $out = [];
        $by = [];
        foreach ($this->db->all($sql, [':tenant_id' => $tenantId, ':from' => $from, ':to' => $to]) as $row) {
            if (!DbBool::of($row['closes'])) {
                continue;
            }
            $ou = InventoryDb::int($row['ou_id']);
            $order = $ou === null ? -1 : ($rank[$ou] ?? PHP_INT_MAX);
            $closure = ['event_id' => (int) $row['id'], 'ou_id' => $ou, 'titles' => LocalizedText::decode($row['titles'], 'en', LocalizedText::BILINGUAL)];
            $day = max($from, substr((string) $row['start_date'], 0, 10));
            $last = min($to, substr((string) $row['end_date'], 0, 10));
            for ($guard = 0; $day <= $last && $guard <= SharedEvents::MAX_RANGE_DAYS; $guard++) {
                if (!isset($by[$day]) || $order < $by[$day]) {
                    $out[$day] = $closure;
                    $by[$day] = $order;
                }
                $day = (new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The closed time of a member of staff in `[from, to)`, as whole local
     * days in their zone: their branch's closures (`calendar_staff.unit_id`),
     * or the workspace's when they have no branch. For {@see \Whity\Core\Calendar\Availability}.
     *
     * @return list<Interval>
     */
    public function forPerson(int $tenantId, int $profileId, \DateTimeZone $zone, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        if ($to <= $from) {
            return [];
        }
        $first = $from->setTimezone($zone)->format('Y-m-d');
        $last = $to->setTimezone($zone)->format('Y-m-d');
        if (SharedEvents::daysBetween($first, $last) > SharedEvents::MAX_RANGE_DAYS) {
            $last = (new \DateTimeImmutable($first))->modify('+' . SharedEvents::MAX_RANGE_DAYS . ' days')->format('Y-m-d');
        }
        $branch = (new BranchZones($this->db->pdo))->branchOf($tenantId, $profileId);
        $out = [];
        foreach (array_keys($this->days($tenantId, $branch, $first, $last)) as $day) {
            $start = new \DateTimeImmutable($day . ' 00:00:00', $zone);
            $out[] = new Interval($start->setTimezone(new \DateTimeZone('UTC')), $start->modify('+1 day')->setTimezone(new \DateTimeZone('UTC')));
        }

        return Interval::merge($out);
    }
}
