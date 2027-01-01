<?php

declare(strict_types=1);

namespace Whity\Core\Hours;

use Whity\Core\Calendar\BranchZones;
use Whity\Core\Calendar\Shared\Closures;
use Whity\Core\Catalogue\CatalogueRejectedException;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTextRejected;
use Whity\Core\Inventory\InventoryDb;
use Whity\Sdk\Hours\OpeningHours as Subjects;
use Whity\Sdk\Hours\Schedule;

/**
 * Where opening hours are kept (WHIT-1520, design section 45 §6.1, register
 * MK.9): one table for everything that opens. The rules about time are
 * {@see Schedule}'s.
 *
 * A kind of subject is named once here with how to find one, so a new kind
 * (a delivery zone) is one line. Hours are always replaced as a whole.
 *
 * Closures in the shared calendars (WHIT-1565, design section 49 §5, SH.10)
 * close the workspace's and a branch's days in the hours in force, winning
 * over hours typed for that date; listings follow the workspace. What was
 * typed ({@see own()}) is left as it is.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class OpeningHours
{
    private const MAX_DATES = 200;

    /** How far back and ahead closures are read into the hours in force. */
    private const CLOSURES_BEFORE_DAYS = 1;
    private const CLOSURES_AHEAD_DAYS = 366;

    /**
     * @param \Closure(int): \DateTimeZone $workspaceZone
     * @param array<string, \Closure(int, int): bool> $subjects kind => whether this workspace has one with this id
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly \Closure $workspaceZone,
        private readonly array $subjects,
        private readonly ?Closures $closures = null,
    ) {
    }

    /**
     * The hours in force: its own, or the workspace's for a branch with none.
     *
     * @throws CatalogueRejectedException 404 for something this workspace doesn't have
     */
    public function of(int $tenantId, string $type, int $id = 0): Schedule
    {
        $own = $this->own($tenantId, $type, $id);
        if (!$own->isSet() && $type === Subjects::BRANCH) {
            $shared = $this->own($tenantId, Subjects::WORKSPACE, 0);
            $own = new Schedule($shared->weekly(), $shared->dates(), $own->timeZone);
        }

        return $this->closed($tenantId, $type, $id, $own);
    }

    /**
     * The days the shared calendars close for this subject, from yesterday to
     * a year ahead in its zone: the workspace's and a branch's own, and the
     * workspace's for a listing (WHIT-1565, SH.10).
     *
     * @return list<array{date: string, event_id: int, titles: array<string, string>}>
     */
    public function closures(int $tenantId, string $type, int $id = 0): array
    {
        if ($this->closures === null) {
            return [];
        }
        $this->check($tenantId, $type, $id);
        $zone = $type === Subjects::BRANCH ? ($this->branchZone($tenantId, $id) ?? ($this->workspaceZone)($tenantId)) : ($this->workspaceZone)($tenantId);
        $today = new \DateTimeImmutable('today', $zone);
        $out = [];
        foreach ($this->closures->days(
            $tenantId,
            $type === Subjects::BRANCH ? $id : null,
            $today->modify('-' . self::CLOSURES_BEFORE_DAYS . ' days')->format('Y-m-d'),
            $today->modify('+' . self::CLOSURES_AHEAD_DAYS . ' days')->format('Y-m-d'),
        ) as $date => $closure) {
            $out[] = ['date' => $date, 'event_id' => $closure['event_id'], 'titles' => $closure['titles']];
        }

        return $out;
    }

    /** Only what was written for this subject, for changing it. */
    public function own(int $tenantId, string $type, int $id = 0): Schedule
    {
        $this->check($tenantId, $type, $id);

        return $this->read($tenantId, $type, [$id])[$id];
    }

    /**
     * The hours of many listings at once, for a menu.
     *
     * @param list<int> $ids
     * @return array<int, Schedule>
     */
    public function ofListings(int $tenantId, array $ids): array
    {
        $hours = $this->read($tenantId, Subjects::LISTING, $ids);
        $closed = $hours === [] ? [] : $this->closures($tenantId, Subjects::WORKSPACE);

        return array_map(static fn (Schedule $s): Schedule => self::withClosed($s, $closed), $hours);
    }

    /**
     * Replaces the hours. Both lists empty: none of its own.
     *
     * @param array<string, mixed> $input `weekly` [{weekday, opens, closes}], `dates` [{date, times: [{opens, closes}], note}]
     */
    public function replace(int $tenantId, string $type, int $id, array $input): Schedule
    {
        $this->check($tenantId, $type, $id);
        $schedule = self::fromInput($input);
        $this->db->transaction(function () use ($tenantId, $type, $id, $schedule): void {
            $key = [':tenant_id' => $tenantId, ':type' => $type, ':id' => $id];
            $this->db->run('DELETE FROM opening_hours WHERE tenant_id = :tenant_id AND subject_type = :type AND subject_id = :id', $key);
            $insert = 'INSERT INTO opening_hours (tenant_id, subject_type, subject_id, weekday, on_date, opens, closes, note)
                       VALUES (:tenant_id, :type, :id, :weekday, :on_date, :opens, :closes, :note)';
            foreach ($schedule->weekly() as $row) {
                $this->db->run($insert, $key + [':weekday' => $row['weekday'], ':on_date' => null, ':opens' => $row['opens'], ':closes' => $row['closes'], ':note' => null]);
            }
            foreach ($schedule->dates() as $row) {
                $note = $row['note'] === [] ? null : LocalizedText::encode($row['note']);
                foreach ($row['times'] === [] ? [['opens' => null, 'closes' => null]] : $row['times'] as $time) {
                    $this->db->run($insert, $key + [':weekday' => null, ':on_date' => $row['date'], ':opens' => $time['opens'], ':closes' => $time['closes'], ':note' => $note]);
                }
            }
        });

        return $this->own($tenantId, $type, $id);
    }

    /** @return array<string, mixed> what the API answers */
    public static function present(Schedule $schedule, \DateTimeInterface $now): array
    {
        return [
            'time_zone' => $schedule->timeZone->getName(),
            'weekly' => $schedule->weekly(),
            'dates' => array_map(static fn (array $d): array => ['note' => $d['note'] === [] ? null : $d['note']] + $d, $schedule->dates()),
            'is_set' => $schedule->isSet(),
            'open_now' => $schedule->isOpen($now),
            'closes_at' => $schedule->closesAt($now)?->format(DATE_ATOM),
            'opens_at' => $schedule->nextOpening($now)?->format(DATE_ATOM),
        ];
    }

    /** The hours with each closed day as a closed date. */
    private function closed(int $tenantId, string $type, int $id, Schedule $hours): Schedule
    {
        return self::withClosed($hours, $this->closures($tenantId, $type, $id));
    }

    /**
     * Hours nobody wrote mean "always open", and a schedule cannot say "always
     * open but on these days", so those stay as they are.
     *
     * @param list<array{date: string, event_id: int, titles: array<string, string>}> $closed
     */
    private static function withClosed(Schedule $hours, array $closed): Schedule
    {
        if ($closed === [] || !$hours->isSet()) {
            return $hours;
        }
        $dates = [];
        foreach ($hours->dates() as $row) {
            $dates[$row['date']] = $row;
        }
        foreach ($closed as $day) {
            $dates[$day['date']] = ['date' => $day['date'], 'times' => [], 'note' => $day['titles']];
        }
        ksort($dates);

        return new Schedule($hours->weekly(), array_values($dates), $hours->timeZone);
    }

    private function check(int $tenantId, string $type, int $id): void
    {
        $exists = $this->subjects[$type] ?? null;
        if ($exists === null || !$exists($tenantId, $id)) {
            throw CatalogueRejectedException::notFound('Place');
        }
    }

    /**
     * @param list<int> $ids
     * @return array<int, Schedule>
     */
    private function read(int $tenantId, string $type, array $ids): array
    {
        $weekly = array_fill_keys($ids, []);
        $dates = array_fill_keys($ids, []);
        foreach ($ids === [] ? [] : $this->db->all(
            'SELECT subject_id, weekday, on_date, opens, closes, note FROM opening_hours
              WHERE tenant_id = :tenant_id AND subject_type = :type AND subject_id IN (' . implode(',', array_map(intval(...), $ids)) . ')
              ORDER BY on_date, weekday, opens, id',
            [':tenant_id' => $tenantId, ':type' => $type]
        ) as $row) {
            $id = (int) $row['subject_id'];
            $time = $row['opens'] === null ? null : ['opens' => (string) $row['opens'], 'closes' => (string) $row['closes']];
            if ($row['weekday'] !== null && $time !== null) {
                $weekly[$id][] = ['weekday' => (int) $row['weekday']] + $time;
                continue;
            }
            $date = substr((string) $row['on_date'], 0, 10);
            $dates[$id][$date] ??= ['date' => $date, 'times' => [], 'note' => LocalizedText::decode($row['note'])];
            if ($time !== null) {
                $dates[$id][$date]['times'][] = $time;
            }
        }
        $zone = ($this->workspaceZone)($tenantId);
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = new Schedule($weekly[$id], array_values($dates[$id]), $type === Subjects::BRANCH ? $this->branchZone($tenantId, $id) ?? $zone : $zone);
        }

        return $out;
    }

    private function branchZone(int $tenantId, int $unitId): ?\DateTimeZone
    {
        $name = BranchZones::valid($this->db->one(
            'SELECT time_zone FROM organizational_units WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $unitId]
        )['time_zone'] ?? null);

        return $name === null ? null : new \DateTimeZone($name);
    }

    /** @param array<string, mixed> $input */
    private static function fromInput(array $input): Schedule
    {
        $weekly = [];
        foreach (self::listOf($input['weekly'] ?? [], 'weekly', 7 * 6) as $row) {
            if (!is_int($row['weekday'] ?? null)) {
                throw CatalogueRejectedException::field('weekly', 'weekday is 1 (Monday) to 7 (Sunday)');
            }
            $weekly[] = ['weekday' => $row['weekday']] + self::time($row, 'weekly');
        }
        $dates = [];
        foreach (self::listOf($input['dates'] ?? [], 'dates', self::MAX_DATES) as $row) {
            if (!is_string($row['date'] ?? null)) {
                throw CatalogueRejectedException::field('dates', 'date is a day such as 2026-12-31');
            }
            $note = $row['note'] ?? null;
            try {
                $dates[] = [
                    'date' => $row['date'],
                    'times' => array_map(static fn (array $t): array => self::time($t, 'dates'), self::listOf($row['times'] ?? [], 'dates', 6)),
                    'note' => $note === null || $note === '' || $note === [] ? [] : LocalizedText::normalize($note, 'note', 'en', LocalizedText::BILINGUAL, 100),
                ];
            } catch (LocalizedTextRejected $e) {
                throw CatalogueRejectedException::field('dates', $e->getMessage(), code: $e->details['code'] ?? null, values: isset($e->details['max']) ? ['max' => $e->details['max']] : []);
            }
        }
        try {
            return new Schedule($weekly, $dates);
        } catch (\InvalidArgumentException $e) {
            throw CatalogueRejectedException::field($weekly !== [] && $dates === [] ? 'weekly' : 'hours', $e->getMessage(), code: 'hours_wrong');
        }
    }

    /** @return list<array<mixed>> */
    private static function listOf(mixed $value, string $field, int $max): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > $max || array_filter($value, is_array(...)) !== $value) {
            throw CatalogueRejectedException::field($field, $field . ' is a list of at most ' . $max, code: 'hours_many', values: ['max' => $max]);
        }

        return $value;
    }

    /**
     * @param array<mixed> $row
     * @return array{opens: string, closes: string}
     */
    private static function time(array $row, string $field): array
    {
        if (!is_string($row['opens'] ?? null) || !is_string($row['closes'] ?? null)) {
            throw CatalogueRejectedException::field($field, 'opens and closes are times such as 08:30', code: 'hours_wrong');
        }

        return ['opens' => $row['opens'], 'closes' => $row['closes']];
    }
}
