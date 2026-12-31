<?php

declare(strict_types=1);

namespace Whity\Core\Calendar\Shared;

use Whity\Core\Calendar\Availability;
use Whity\Core\Calendar\BranchZones;
use Whity\Core\Calendar\CalendarRejectedException;
use Whity\Core\Calendar\Interval;
use Whity\Core\Db\DbBool;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTextRejected;
use Whity\Core\Inventory\InventoryDb;

/**
 * Events in the workspace's calendar and in each unit's (WHIT-1565, design
 * section 49 §3, SH.2, SH.5 and SH.6). An event names where it belongs: no
 * unit is the workspace's calendar. Days are local and inclusive; an event is
 * all day unless it has times. A closure is an all-day event in a closing
 * category ({@see Closures}).
 *
 * Who sees and who posts is {@see SharedCalendarAccess}'s; this class is told.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class SharedEvents
{
    /** The longest event, and the widest range one list reads. */
    public const MAX_DAYS = 366;
    public const MAX_RANGE_DAYS = 400;

    private const COLUMNS = 'e.id, e.ou_id, e.category_id, e.titles, e.notes, e.start_date, e.end_date, e.start_time, e.end_time,
        e.created_by_profile_id, e.created_at, e.updated_at, ou.name AS ou_name, ou.time_zone AS ou_zone,
        c.names AS category_names, c.colour AS category_colour, c.closes AS category_closes';

    private const FROM = 'calendar_shared_events e
        JOIN calendar_shared_categories c ON c.id = e.category_id AND c.tenant_id = e.tenant_id
        LEFT JOIN organizational_units ou ON ou.id = e.ou_id AND ou.tenant_id = e.tenant_id';

    /** @param \Closure(int): \DateTimeZone $workspaceZone */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly SharedCategories $categories,
        private readonly \Closure $workspaceZone,
    ) {
    }

    /**
     * The events touching `[from, to]` (local days) that this person sees,
     * from every calendar or only one.
     *
     * @param array{0: bool, 1: ?int}|null $only [true, null] the workspace's; [true, id] one unit's; null every calendar seen
     * @return list<array<string, mixed>>
     */
    public function list(int $tenantId, SharedCalendarAccess $access, string $from, string $to, ?array $only = null): array
    {
        [$from, $to] = self::range($from, $to);
        $sql = 'SELECT ' . self::COLUMNS . ' FROM ' . self::FROM . '
                 WHERE e.tenant_id = :tenant_id AND e.start_date <= :to AND e.end_date >= :from';
        $params = [':tenant_id' => $tenantId, ':from' => $from, ':to' => $to];
        if ($only !== null) {
            if ($only[1] === null) {
                $sql .= ' AND e.ou_id IS NULL';
            } else {
                $sql .= ' AND e.ou_id = :ou_id';
                $params[':ou_id'] = $only[1];
            }
        }
        $out = [];
        foreach ($this->db->all($sql . ' ORDER BY e.start_date, e.start_time, e.id', $params) as $row) {
            $ou = InventoryDb::int($row['ou_id']);
            if ($access->sees($ou)) {
                $out[] = $this->present($tenantId, $row, $access);
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function get(int $tenantId, SharedCalendarAccess $access, int $id): array
    {
        $row = $this->row($tenantId, $id);
        if ($row === null || !$access->sees(InventoryDb::int($row['ou_id']))) {
            throw CalendarRejectedException::notFound('Event');
        }

        return $this->present($tenantId, $row, $access);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(int $tenantId, SharedCalendarAccess $access, array $input, ?int $actor): array
    {
        $ou = self::unit($input['ou_id'] ?? null);
        $this->assertPlace($tenantId, $access, $ou);
        $fields = $this->fields($tenantId, $input, null);
        $id = $this->db->insert(
            'INSERT INTO calendar_shared_events
                (tenant_id, ou_id, category_id, titles, notes, start_date, end_date, start_time, end_time, created_by_profile_id, updated_by_profile_id)
             VALUES (:tenant_id, :ou_id, :category_id, :titles, :notes, :start_date, :end_date, :start_time, :end_time, :actor, :actor)',
            [':tenant_id' => $tenantId, ':ou_id' => $ou, ':actor' => $actor] + self::bind($fields)
        );

        return $this->get($tenantId, $access, $id);
    }

    /**
     * Changes an event. Moving it to another calendar needs the right to post
     * to both.
     *
     * @param array<string, mixed> $input
     * @return array{before: array<string, mixed>, after: array<string, mixed>}
     */
    public function update(int $tenantId, SharedCalendarAccess $access, int $id, array $input, ?int $actor): array
    {
        $before = $this->get($tenantId, $access, $id);
        $from = $before['ou'] === null ? null : (int) $before['ou']['id'];
        $this->assertPlace($tenantId, $access, $from);
        $ou = array_key_exists('ou_id', $input) ? self::unit($input['ou_id']) : $from;
        if ($ou !== $from) {
            $this->assertPlace($tenantId, $access, $ou);
        }
        $fields = $this->fields($tenantId, $input, $before);
        $this->db->run(
            'UPDATE calendar_shared_events
                SET ou_id = :ou_id, category_id = :category_id, titles = :titles, notes = :notes, start_date = :start_date, end_date = :end_date,
                    start_time = :start_time, end_time = :end_time, updated_by_profile_id = :actor, updated_at = CURRENT_TIMESTAMP
              WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $id, ':ou_id' => $ou, ':actor' => $actor] + self::bind($fields)
        );

        return ['before' => $before, 'after' => $this->get($tenantId, $access, $id)];
    }

    /** @return array<string, mixed> what was deleted */
    public function delete(int $tenantId, SharedCalendarAccess $access, int $id): array
    {
        $event = $this->get($tenantId, $access, $id);
        $this->assertPlace($tenantId, $access, $event['ou'] === null ? null : (int) $event['ou']['id']);
        $this->db->run('DELETE FROM calendar_shared_events WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);

        return $event;
    }

    /** The zone a unit's days are in: its branch zone, else the workspace's (AP.16). */
    public function zoneOf(int $tenantId, ?int $ouId): \DateTimeZone
    {
        if ($ouId !== null) {
            $name = BranchZones::valid($this->db->one(
                'SELECT time_zone FROM organizational_units WHERE tenant_id = :tenant_id AND id = :id',
                [':tenant_id' => $tenantId, ':id' => $ouId]
            )['time_zone'] ?? null);
            if ($name !== null) {
                return new \DateTimeZone($name);
            }
        }

        return ($this->workspaceZone)($tenantId);
    }

    /**
     * Two local days, in order, at most {@see MAX_RANGE_DAYS} apart.
     *
     * @return array{0: string, 1: string}
     */
    public static function range(mixed $from, mixed $to): array
    {
        $start = self::day($from, 'from');
        $end = self::day($to, 'to');
        if ($end < $start) {
            throw CalendarRejectedException::field('to', 'to is on or after from');
        }
        if (self::daysBetween($start, $end) > self::MAX_RANGE_DAYS) {
            throw CalendarRejectedException::field('to', 'Ask for at most ' . self::MAX_RANGE_DAYS . ' days at once');
        }

        return [$start, $end];
    }

    /** A day such as 2026-12-31, checked. */
    public static function day(mixed $value, string $field): string
    {
        $date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw CalendarRejectedException::field($field, $field . ' is a day such as 2026-12-31', code: 'choose_day');
        }

        return $value;
    }

    public static function daysBetween(string $from, string $to): int
    {
        return (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days;
    }

    /** @return array<string, mixed>|null */
    private function row(int $tenantId, int $id): ?array
    {
        return $this->db->one('SELECT ' . self::COLUMNS . ' FROM ' . self::FROM . ' WHERE e.tenant_id = :tenant_id AND e.id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
    }

    private function assertPlace(int $tenantId, SharedCalendarAccess $access, ?int $ou): void
    {
        if ($ou !== null && $this->db->one('SELECT id FROM organizational_units WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $ou]) === null) {
            throw CalendarRejectedException::field('ou_id', 'That unit is not in this workspace', code: 'unit_gone');
        }
        if (!$access->mayPost($ou)) {
            throw new CalendarRejectedException(
                $ou === null ? 'You need permission to post to the workspace calendar.' : 'You need permission to post to this unit\'s calendar.',
                403,
                ['code' => 'may_not_post'],
            );
        }
    }

    /**
     * The checked fields, from the input over what the event has now.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $before
     * @return array{category_id: int, titles: array<string, string>, notes: array<string, string>, start_date: string, end_date: string, start_time: ?string, end_time: ?string}
     */
    private function fields(int $tenantId, array $input, ?array $before): array
    {
        $categoryId = $input['category_id'] ?? $before['category']['id'] ?? null;
        if (!is_int($categoryId)) {
            throw CalendarRejectedException::field('category_id', 'Choose a category', code: 'choose_category');
        }
        try {
            $category = $this->categories->get($tenantId, $categoryId);
        } catch (CalendarRejectedException) {
            throw CalendarRejectedException::field('category_id', 'That category is not in this workspace', code: 'category_gone');
        }
        if ($category['archived'] && ($before === null || $before['category']['id'] !== $categoryId)) {
            throw CalendarRejectedException::field('category_id', 'That category is archived', code: 'category_archived');
        }

        try {
            $titles = array_key_exists('titles', $input)
                ? LocalizedText::normalize($input['titles'], 'titles', 'en', LocalizedText::BILINGUAL, 200, true)
                : (array) ($before['titles'] ?? throw CalendarRejectedException::field('titles', 'Give the event a title', code: 'text_empty'));
            $notes = array_key_exists('notes', $input)
                ? ($input['notes'] === null || $input['notes'] === '' || $input['notes'] === [] ? [] : LocalizedText::normalize($input['notes'], 'notes', 'en', LocalizedText::BILINGUAL, 2000))
                : (array) ($before['notes'] ?? []);
        } catch (LocalizedTextRejected $e) {
            throw CalendarRejectedException::field(str_starts_with($e->getMessage(), 'notes') ? 'notes' : 'titles', $e->getMessage(), code: $e->details['code'] ?? null, values: array_diff_key($e->details, ['code' => 1]));
        }

        $start = self::day($input['start_date'] ?? $before['start_date'] ?? null, 'start_date');
        $end = array_key_exists('end_date', $input) && $input['end_date'] !== null
            ? self::day($input['end_date'], 'end_date')
            : ($before !== null && !array_key_exists('start_date', $input) ? (string) $before['end_date'] : $start);
        if ($end < $start) {
            throw CalendarRejectedException::field('end_date', 'The last day is on or after the first', code: 'last_day_early');
        }
        if (self::daysBetween($start, $end) + 1 > self::MAX_DAYS) {
            throw CalendarRejectedException::field('end_date', 'An event lasts at most ' . self::MAX_DAYS . ' days', code: 'event_long', values: ['max' => self::MAX_DAYS]);
        }

        $allDay = $input['all_day'] ?? ($before === null ? true : $before['all_day']);
        if (!is_bool($allDay)) {
            throw CalendarRejectedException::field('all_day', 'all_day is true or false');
        }
        $startTime = null;
        $endTime = null;
        if (!$allDay) {
            $startTime = self::time($input['start_time'] ?? $before['start_time'] ?? null, 'start_time');
            $endTime = self::time($input['end_time'] ?? $before['end_time'] ?? null, 'end_time');
            if ($start === $end && $endTime <= $startTime) {
                throw CalendarRejectedException::field('end_time', 'The end is after the start', code: 'end_early');
            }
            if ($category['closes']) {
                throw CalendarRejectedException::field('all_day', 'A closure lasts whole days. Make it all day, or choose another category', code: 'closure_whole_days');
            }
        }

        return [
            'category_id' => $categoryId,
            'titles' => $titles,
            'notes' => $notes,
            'start_date' => $start,
            'end_date' => $end,
            'start_time' => $startTime,
            'end_time' => $endTime,
        ];
    }

    /**
     * @param array{category_id: int, titles: array<string, string>, notes: array<string, string>, start_date: string, end_date: string, start_time: ?string, end_time: ?string} $fields
     * @return array<string, int|string|null>
     */
    private static function bind(array $fields): array
    {
        return [
            ':category_id' => $fields['category_id'],
            ':titles' => LocalizedText::encode($fields['titles']),
            ':notes' => LocalizedText::encode($fields['notes']),
            ':start_date' => $fields['start_date'],
            ':end_date' => $fields['end_date'],
            ':start_time' => $fields['start_time'],
            ':end_time' => $fields['end_time'],
        ];
    }

    private static function unit(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_int($value) || $value < 1) {
            throw CalendarRejectedException::field('ou_id', 'ou_id is a unit, or null for the workspace calendar');
        }

        return $value;
    }

    private static function time(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value) !== 1) {
            throw CalendarRejectedException::field($field, $field . ' is a time such as 08:30', code: 'choose_time');
        }

        return $value;
    }

    private static function instant(string $date, ?string $time, \DateTimeZone $zone): ?string
    {
        $at = $time === null ? null : Availability::localInstant($date, $time, $zone);

        return $at === null ? null : Interval::toApi($at);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(int $tenantId, array $row, SharedCalendarAccess $access): array
    {
        $ou = InventoryDb::int($row['ou_id']);
        $startTime = $row['start_time'] === null ? null : (string) $row['start_time'];
        $endTime = $row['end_time'] === null ? null : (string) $row['end_time'];
        $start = substr((string) $row['start_date'], 0, 10);
        $end = substr((string) $row['end_date'], 0, 10);
        $zoneName = $ou === null ? null : BranchZones::valid($row['ou_zone']);
        $zone = $zoneName !== null ? new \DateTimeZone($zoneName) : ($this->workspaceZone)($tenantId);
        $closes = DbBool::of($row['category_closes']);
        $allDay = $startTime === null;

        return [
            'id' => (int) $row['id'],
            'ou' => $ou === null ? null : ['id' => $ou, 'name' => (string) $row['ou_name']],
            'category' => [
                'id' => (int) $row['category_id'],
                'names' => LocalizedText::decode($row['category_names'], 'en', LocalizedText::BILINGUAL),
                'colour' => (int) $row['category_colour'],
                'closes' => $closes,
            ],
            'titles' => LocalizedText::decode($row['titles'], 'en', LocalizedText::BILINGUAL),
            'notes' => LocalizedText::decode($row['notes'], 'en', LocalizedText::BILINGUAL),
            'start_date' => $start,
            'end_date' => $end,
            'all_day' => $allDay,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'time_zone' => $zone->getName(),
            'starts_at' => self::instant($start, $startTime, $zone),
            'ends_at' => self::instant($end, $endTime, $zone),
            'is_closure' => $closes && $allDay,
            'may_edit' => $access->mayPost($ou),
            'created_by_profile_id' => InventoryDb::int($row['created_by_profile_id']),
            'updated_at' => (string) $row['updated_at'],
        ];
    }
}
