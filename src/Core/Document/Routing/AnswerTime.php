<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Whity\Core\Calendar\CalendarSettings;
use Whity\Core\Calendar\Shared\Closures;
use Whity\Core\Calendar\Shared\WorkingDays;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Which waiting items are late, and by how many working days (WHIT-2133).
 *
 * A step's own days count, else the workspace's (`documents.answer_days`; 0 is
 * off, and then only steps with days of their own can be late). The workspace's
 * weekend and closed days are not counted, nor is the day it came, nor the time it
 * waits for somebody's opinion that is not late itself.
 *
 * Two queries for as many items as are asked about, never one each.
 */
final class AnswerTime
{
    /** Days looked back. Whatever is older is late whatever a step says. */
    private const LOOK_BACK = 1000;

    private readonly WorkingDays $workingDays;

    /** @param (\Closure(): DateTimeImmutable)|null $clock */
    public function __construct(
        private readonly PDO $db,
        private readonly SettingsService $settings,
        private readonly ?\Closure $clock = null,
    ) {
        $this->workingDays = new WorkingDays(
            new Closures(new InventoryDb($db)),
            fn (int $tenantId): array => $this->calendar($tenantId)->weekendDays,
        );
    }

    /** The workspace's own days, 0 when it has none. */
    public function days(int $tenantId): int
    {
        return (int) ($this->settings->effective($tenantId)[SettingsRegistry::DOCUMENTS_ANSWER_DAYS] ?? 0);
    }

    /**
     * @param list<array{id: int, route_id: int, step_id: int, created_at: string, answer_days: ?int}> $items
     * @return array<int, int> item id => working days over its time, for the late ones only
     */
    public function late(int $tenantId, array $items): array
    {
        $own = $this->days($tenantId);
        $items = array_values(array_filter($items, static fn (array $item): bool => ($item['answer_days'] ?? $own) > 0));
        if ($items === []) {
            return [];
        }
        $zone = $this->calendar($tenantId)->zone;
        $now = ($this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now'))->setTimezone($zone);
        $today = $now->format('Y-m-d');
        $earliest = $now->modify('-' . self::LOOK_BACK . ' days')->format('Y-m-d');
        $since = [];
        foreach ($items as $item) {
            $since[$item['id']] = min($today, max($earliest, self::day($item['created_at'], $zone)));
        }

        // Working days up to and including each date, so one subtraction counts any stretch.
        $upTo = [];
        $count = 0;
        foreach ($this->workingDays->days($tenantId, null, min($since), $today) as $day) {
            $count += $day['working'] ? 1 : 0;
            $upTo[$day['date']] = $count;
        }

        $opinions = $this->opinions($tenantId, $items, $zone, $today);
        $late = [];
        foreach ($items as $item) {
            $from = $since[$item['id']];
            $used = $upTo[$today] - $upTo[$from];
            // Each stretch once, however many people were asked at the same time.
            foreach ($opinions[$item['route_id'] . ':' . $item['step_id']] ?? [] as [$asked, $until]) {
                $asked = max($asked, $from);
                if ($until > $asked) {
                    $used -= $upTo[$until] - $upTo[$asked];
                    $from = $until;
                }
            }
            $over = $used - ($item['answer_days'] ?? $own);
            if ($over > 0) {
                $late[$item['id']] = $over;
            }
        }

        return $late;
    }

    /**
     * When each step waited for opinions, oldest first.
     *
     * @param non-empty-list<array{id: int, route_id: int, step_id: int, created_at: string, answer_days: ?int}> $items
     * @return array<string, list<array{0: string, 1: string}>> "route:step" => the days it was asked and answered, or fell due
     */
    private function opinions(int $tenantId, array $items, DateTimeZone $zone, string $today): array
    {
        $routes = array_column($items, 'route_id');
        $stmt = $this->db->prepare(
            'SELECT o.route_id, o.step_id, o.requested_at, o.due_at, o.closed_at FROM route_opinions o
              WHERE o.tenant_id = :tenant_id AND o.route_id BETWEEN :first AND :last
              ORDER BY o.requested_at, o.id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':first' => min($routes), ':last' => max($routes)]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $until = self::day(min((string) $row['due_at'], (string) ($row['closed_at'] ?? $row['due_at'])), $zone);
            $out[$row['route_id'] . ':' . $row['step_id']][] = [self::day((string) $row['requested_at'], $zone), min($today, $until)];
        }

        return $out;
    }

    private function calendar(int $tenantId): CalendarSettings
    {
        return CalendarSettings::fromSettings($this->settings->effective($tenantId));
    }

    /** The workspace's day of a moment kept in UTC. */
    private static function day(string $at, DateTimeZone $zone): string
    {
        return (new DateTimeImmutable(substr($at, 0, 19), new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
    }
}
