<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use PDO;
use Whity\Core\Calendar\CalendarSettings;
use Whity\Core\Calendar\Shared\Closures;
use Whity\Core\Calendar\Shared\WorkingDays;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Settings\SettingsService;

/**
 * How long an answer usually takes, and which requests have taken longer (WHIT-1970).
 *
 * The office sets the number on the form, in working days; the calendar's weekend and
 * the workspace's closed days are not counted, and neither is the day it arrived. Nor
 * is the time a request waits for its sender's changes: that is not the office's.
 *
 * It says "usually" and never a date, so nobody reads it as a promise.
 */
final class UsualAnswerTime
{
    /** `forms.usual_answer_days` allows no more (migration 494). */
    public const MAX_DAYS = 60;

    /** Days looked back. Whatever is older is late whatever the form says. */
    private const LOOK_BACK = 1000;

    /** The routes of a submission `s`: its own, or its document's from before migration 233. */
    private const ITS_ROUTE = "((dr.subject_type = 'form_submission' AND dr.subject_id = s.id)
        OR (COALESCE(dr.subject_type, 'document') = 'document' AND s.document_id IS NOT NULL AND dr.document_id = s.document_id))";

    private readonly WorkingDays $workingDays;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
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

    /** The sentence for the person who sent it. */
    public static function sentence(int $days, bool $arabic): string
    {
        if (!$arabic) {
            return "An answer usually takes {$days} working day" . ($days === 1 ? '.' : 's.');
        }

        return 'يستغرق الرد عادةً ' . match (true) {
            $days === 1 => 'يوم عمل واحدًا.',
            $days === 2 => 'يومي عمل.',
            $days <= 10 => "{$days} أيام عمل.",
            default => "{$days} يوم عمل.",
        };
    }

    /**
     * Which of these the office has had for longer than the form says is usual. Whether
     * each still waits for the office is the caller's to know, from its state.
     *
     * @param list<int> $submissionIds
     * @return array<int, true>
     */
    public function longer(int $tenantId, array $submissionIds): array
    {
        if ($submissionIds === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($submissionIds), '?'));
        $sent = $this->rows(
            "SELECT s.id, s.submitted_at, f.usual_answer_days
               FROM form_submissions s
               JOIN forms f ON f.id = s.form_id AND f.tenant_id = s.tenant_id
              WHERE s.tenant_id = ? AND f.usual_answer_days IS NOT NULL AND s.id IN ({$marks})",
            [$tenantId, ...$submissionIds]
        );
        if ($sent === []) {
            return [];
        }

        $zone = $this->calendar($tenantId)->zone;
        $now = $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now');
        $today = $now->setTimezone($zone)->format('Y-m-d');
        $earliest = $now->setTimezone($zone)->modify('-' . self::LOOK_BACK . ' days')->format('Y-m-d');

        $away = [];
        foreach ($this->rows(
            "SELECT s.id, rc.created_at, e.occurred_at
               FROM form_submissions s
               JOIN document_routes dr ON dr.tenant_id = s.tenant_id AND " . self::ITS_ROUTE . "
               JOIN document_route_recipients rc ON rc.route_id = dr.id AND rc.tenant_id = dr.tenant_id AND rc.role = 'author'
               LEFT JOIN document_route_events e ON e.id = rc.closed_by_event_id AND e.tenant_id = rc.tenant_id
              WHERE s.tenant_id = ? AND s.id IN ({$marks})",
            [$tenantId, ...$submissionIds]
        ) as $row) {
            $away[(int) $row['id']][] = [
                self::day((string) $row['created_at'], $zone),
                $row['occurred_at'] === null ? $today : self::day((string) $row['occurred_at'], $zone),
            ];
        }

        $sentOn = [];
        foreach ($sent as $row) {
            $sentOn[(int) $row['id']] = max($earliest, self::day((string) $row['submitted_at'], $zone));
        }
        $working = [];
        foreach ($this->workingDays->days($tenantId, null, min($today, ...array_values($sentOn)), $today) as $day) {
            if ($day['working']) {
                $working[] = $day['date'];
            }
        }

        $longer = [];
        foreach ($sent as $row) {
            $id = (int) $row['id'];
            $used = 0;
            foreach ($working as $date) {
                if ($date <= $sentOn[$id]) {
                    continue;
                }
                foreach ($away[$id] ?? [] as [$from, $until]) {
                    // The day it was sent back is the office's; the day it came again is the sender's.
                    if ($date > $from && $date <= $until) {
                        continue 2;
                    }
                }
                $used++;
            }
            if ($used > (int) $row['usual_answer_days']) {
                $longer[$id] = true;
            }
        }

        return $longer;
    }

    /**
     * The submissions that wait for the office longer than is usual, oldest first.
     *
     * @return list<int>
     */
    public function late(int $tenantId, ?int $formId): array
    {
        $open = array_map(static fn (array $row): int => (int) $row['id'], $this->rows(
            "SELECT s.id
               FROM form_submissions s
               JOIN forms f ON f.id = s.form_id AND f.tenant_id = s.tenant_id
              WHERE s.tenant_id = ? AND s.withdrawn_at IS NULL AND f.usual_answer_days IS NOT NULL"
            . ($formId === null ? '' : ' AND s.form_id = ?') . "
                AND EXISTS (SELECT 1 FROM document_routes dr
                              JOIN document_route_recipients rc ON rc.route_id = dr.id AND rc.tenant_id = dr.tenant_id
                             WHERE dr.tenant_id = s.tenant_id AND rc.closed_by_event_id IS NULL AND rc.role = 'step' AND " . self::ITS_ROUTE . ")
              ORDER BY s.submitted_at, s.id",
            $formId === null ? [$tenantId] : [$tenantId, $formId]
        ));
        $longer = [];
        foreach (array_chunk($open, 500) as $some) {
            $longer += $this->longer($tenantId, $some);
        }

        return array_values(array_filter($open, static fn (int $id): bool => isset($longer[$id])));
    }

    private function calendar(int $tenantId): CalendarSettings
    {
        return CalendarSettings::fromSettings($this->settings->effective($tenantId));
    }

    /** A stored UTC time as the workspace's own day. */
    private static function day(string $at, \DateTimeZone $zone): string
    {
        return (new \DateTimeImmutable(substr($at, 0, 19), new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
    }

    /**
     * @param list<int> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}
