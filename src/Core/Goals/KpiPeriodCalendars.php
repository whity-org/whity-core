<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use Whity\Core\Audit\AuditLogger;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTextRejected;
use Whity\Core\Inventory\InventoryDb;
use Whity\Sdk\Metrics\CalendarPeriod;

/**
 * The workspace's own period calendars (#2863, design section 48 §4.3): terms,
 * semesters, fiscal years, each a list of named periods with a first and last
 * day. A KPI with the `period` cadence is counted for each period of one.
 *
 * Two kinds of owner. A calendar made in the settings is changed there by the
 * people who manage KPIs. A calendar a plugin keeps (`plugin` set) is changed
 * only by that plugin, through the SDK's `Metrics\PeriodCalendars`, so that it
 * can't drift from the plugin's own table of terms; the settings show it and
 * say which app keeps it.
 *
 * Periods of one calendar never overlap, so a day is in one period at most.
 * A calendar can't be removed while a KPI is counted by it. Removing or moving
 * a period never touches the numbers already counted: those keep their days.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 *
 * @phpstan-type Period array{id?: int, key?: string, names: array<string, string>, starts_on: string, ends_on: string}
 */
final class KpiPeriodCalendars
{
    public const MAX_CALENDARS = 20;
    public const MAX_PERIODS = 500;

    /** @param \Closure(): \DateTimeImmutable $now UTC now */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly \Closure $now,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    // ── reading ──────────────────────────────────────────────────────────

    /**
     * Every calendar of the workspace with its periods, earliest first.
     *
     * @return list<array<string, mixed>>
     */
    public function list(int $tenantId): array
    {
        $calendars = $this->db->all(
            'SELECT c.*, (SELECT COUNT(*) FROM kpis k WHERE k.tenant_id = c.tenant_id AND k.period_calendar_id = c.id) AS kpi_count
               FROM kpi_period_calendars c WHERE c.tenant_id = :tenant_id ORDER BY c.name, c.id',
            [':tenant_id' => $tenantId]
        );
        $periods = [];
        foreach ($this->db->all(
            'SELECT * FROM kpi_periods WHERE tenant_id = :tenant_id ORDER BY starts_on, id',
            [':tenant_id' => $tenantId]
        ) as $p) {
            $periods[(int) $p['calendar_id']][] = self::period($p);
        }

        return array_map(static fn (array $c): array => self::calendar($c, $periods[(int) $c['id']] ?? []), $calendars);
    }

    /** @return array<string, mixed> */
    public function get(int $tenantId, int $id): array
    {
        foreach ($this->list($tenantId) as $calendar) {
            if ($calendar['id'] === $id) {
                return $calendar;
            }
        }
        throw GoalsRejectedException::notFound('Calendar');
    }

    /**
     * The calendars to choose from when making a KPI: no periods, just names.
     *
     * @return list<array{id: int, name: string, names: array<string, string>}>
     */
    public function choices(int $tenantId): array
    {
        return array_map(static fn (array $c): array => [
            'id' => (int) $c['id'], 'name' => (string) $c['name'], 'names' => LocalizedText::decode($c['names']),
        ], $this->db->all('SELECT id, name, names FROM kpi_period_calendars WHERE tenant_id = :tenant_id ORDER BY name, id', [':tenant_id' => $tenantId]));
    }

    public function exists(int $tenantId, int $id): bool
    {
        return $this->db->one('SELECT 1 AS hit FROM kpi_period_calendars WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]) !== null;
    }

    /**
     * The period a day is in, or null when it falls between two periods.
     *
     * @return array{id: int, key: ?string, from: string, to: string}|null
     */
    public function containing(int $tenantId, int $calendarId, string $day): ?array
    {
        $row = $this->db->one(
            'SELECT id, period_key, starts_on, ends_on FROM kpi_periods
              WHERE tenant_id = :tenant_id AND calendar_id = :calendar_id AND starts_on <= :day AND ends_on >= :day2
              ORDER BY starts_on LIMIT 1',
            [':tenant_id' => $tenantId, ':calendar_id' => $calendarId, ':day' => $day, ':day2' => $day]
        );

        return $row === null ? null : self::span($row);
    }

    /**
     * The periods that have started by a day, the latest first: the running
     * one (if the day is in one) and those before it.
     *
     * @return list<array{id: int, key: ?string, from: string, to: string}>
     */
    public function startedBy(int $tenantId, int $calendarId, string $day, int $limit): array
    {
        return array_map(self::span(...), $this->db->all(
            'SELECT id, period_key, starts_on, ends_on FROM kpi_periods
              WHERE tenant_id = :tenant_id AND calendar_id = :calendar_id AND starts_on <= :day
              ORDER BY starts_on DESC LIMIT ' . max(1, min(self::MAX_PERIODS, $limit)),
            [':tenant_id' => $tenantId, ':calendar_id' => $calendarId, ':day' => $day]
        ));
    }

    /**
     * The names of the periods of some calendars, by their first day, so a
     * value can say "2026/27 Term 1" rather than two dates.
     *
     * @param list<int> $calendarIds
     * @return array<int, array<string, array<string, string>>> calendar => first day => names
     */
    public function names(int $tenantId, array $calendarIds): array
    {
        if ($calendarIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->all(
            'SELECT calendar_id, starts_on, name, names FROM kpi_periods
              WHERE tenant_id = :tenant_id AND calendar_id IN (' . implode(', ', array_map('intval', $calendarIds)) . ')',
            [':tenant_id' => $tenantId]
        ) as $p) {
            $out[(int) $p['calendar_id']][self::day($p['starts_on'])] = self::namesOf($p);
        }

        return $out;
    }

    // ── changing, in the settings ────────────────────────────────────────

    /**
     * Makes a calendar in the settings.
     *
     * @param array<string, mixed> $data `name` (text or {en, ar}), `periods` [{name, starts_on, ends_on}]
     */
    public function create(int $tenantId, array $data): int
    {
        $count = (int) ($this->db->one('SELECT COUNT(*) AS n FROM kpi_period_calendars WHERE tenant_id = :tenant_id', [':tenant_id' => $tenantId])['n'] ?? 0);
        if ($count >= self::MAX_CALENDARS) {
            throw new GoalsRejectedException('This workspace has ' . self::MAX_CALENDARS . ' calendars. Remove one that no KPI uses first.', 409);
        }
        $name = self::name($data['name'] ?? null, 'name');
        $periods = self::cleanPeriods($data['periods'] ?? [], true);
        $id = $this->db->transaction(function () use ($tenantId, $name, $periods): int {
            $stamp = $this->stamp();
            $id = $this->db->insert(
                'INSERT INTO kpi_period_calendars (tenant_id, calendar_key, plugin, name, names, created_at, updated_at)
                 VALUES (:tenant_id, NULL, NULL, :name, :names, :at, :at2)',
                [':tenant_id' => $tenantId, ':name' => self::plain($name), ':names' => LocalizedText::encode($name), ':at' => $stamp, ':at2' => $stamp]
            );
            $this->writePeriods($tenantId, $id, $periods, 'id');

            return $id;
        });
        $this->log('kpi_calendar.created', $tenantId, $id, ['name' => $name, 'periods' => count($periods)]);

        return $id;
    }

    /**
     * Renames a calendar made in the settings and replaces its periods with
     * the ones given. A period sent with its `id` keeps it; one left out is
     * removed.
     *
     * @param array<string, mixed> $data
     */
    public function update(int $tenantId, int $id, array $data): void
    {
        $row = $this->ownRow($tenantId, $id);
        $name = array_key_exists('name', $data) ? self::name($data['name'], 'name') : LocalizedText::decode($row['names']);
        $periods = array_key_exists('periods', $data) ? self::cleanPeriods($data['periods'], true) : null;
        $this->db->transaction(function () use ($tenantId, $id, $name, $periods): void {
            $this->db->run(
                'UPDATE kpi_period_calendars SET name = :name, names = :names, updated_at = :at WHERE tenant_id = :tenant_id AND id = :id',
                [':name' => self::plain($name), ':names' => LocalizedText::encode($name), ':at' => $this->stamp(), ':tenant_id' => $tenantId, ':id' => $id]
            );
            if ($periods !== null) {
                $this->writePeriods($tenantId, $id, $periods, 'id');
            }
        });
        $this->log('kpi_calendar.updated', $tenantId, $id, ['name' => $name] + ($periods === null ? [] : ['periods' => count($periods)]));
    }

    public function delete(int $tenantId, int $id): void
    {
        $row = $this->ownRow($tenantId, $id);
        $this->refuseWhileUsed($tenantId, $id);
        $this->db->run('DELETE FROM kpi_periods WHERE tenant_id = :tenant_id AND calendar_id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
        $this->db->run('DELETE FROM kpi_period_calendars WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
        $this->log('kpi_calendar.removed', $tenantId, $id, ['name' => LocalizedText::decode($row['names'])]);
    }

    // ── changing, by a plugin ────────────────────────────────────────────

    /**
     * A plugin's calendar holds exactly these periods afterwards.
     *
     * @param array<mixed> $name
     * @param list<mixed> $periods
     */
    public function sync(int $tenantId, string $plugin, string $key, array $name, array $periods): int
    {
        $fullKey = self::pluginKey($plugin, $key);
        $names = self::name($name, 'name');
        $clean = [];
        foreach ($periods as $i => $p) {
            if (!$p instanceof CalendarPeriod) {
                throw GoalsRejectedException::field("periods[{$i}]", 'Each period is a Metrics\\CalendarPeriod');
            }
            $clean[] = ['key' => $p->key, 'names' => self::name($p->name, "periods[{$i}].name"), 'starts_on' => $p->startsOn, 'ends_on' => $p->endsOn];
        }
        $clean = self::checked($clean);

        $id = $this->db->transaction(function () use ($tenantId, $plugin, $fullKey, $names, $clean): int {
            $stamp = $this->stamp();
            $row = $this->db->one(
                'SELECT id FROM kpi_period_calendars WHERE tenant_id = :tenant_id AND calendar_key = :key',
                [':tenant_id' => $tenantId, ':key' => $fullKey]
            );
            if ($row === null) {
                $count = (int) ($this->db->one('SELECT COUNT(*) AS n FROM kpi_period_calendars WHERE tenant_id = :tenant_id', [':tenant_id' => $tenantId])['n'] ?? 0);
                if ($count >= self::MAX_CALENDARS) {
                    throw new GoalsRejectedException('This workspace has ' . self::MAX_CALENDARS . ' calendars already', 409);
                }
                $id = $this->db->insert(
                    'INSERT INTO kpi_period_calendars (tenant_id, calendar_key, plugin, name, names, created_at, updated_at)
                     VALUES (:tenant_id, :key, :plugin, :name, :names, :at, :at2)',
                    [':tenant_id' => $tenantId, ':key' => $fullKey, ':plugin' => $plugin, ':name' => self::plain($names), ':names' => LocalizedText::encode($names), ':at' => $stamp, ':at2' => $stamp]
                );
            } else {
                $id = (int) $row['id'];
                $this->db->run(
                    'UPDATE kpi_period_calendars SET name = :name, names = :names, updated_at = :at WHERE tenant_id = :tenant_id AND id = :id',
                    [':name' => self::plain($names), ':names' => LocalizedText::encode($names), ':at' => $stamp, ':tenant_id' => $tenantId, ':id' => $id]
                );
            }
            $this->writePeriods($tenantId, $id, $clean, 'key');

            return $id;
        });
        $this->log('kpi_calendar.synced', $tenantId, $id, ['name' => $names, 'plugin' => $plugin, 'periods' => count($clean)]);

        return $id;
    }

    /** @return list<CalendarPeriod> */
    public function pluginPeriods(int $tenantId, string $plugin, string $key): array
    {
        $out = [];
        foreach ($this->db->all(
            'SELECT p.* FROM kpi_periods p JOIN kpi_period_calendars c ON c.tenant_id = p.tenant_id AND c.id = p.calendar_id
              WHERE p.tenant_id = :tenant_id AND c.calendar_key = :key ORDER BY p.starts_on, p.id',
            [':tenant_id' => $tenantId, ':key' => self::pluginKey($plugin, $key)]
        ) as $p) {
            $out[] = new CalendarPeriod((string) $p['period_key'], self::namesOf($p), self::day($p['starts_on']), self::day($p['ends_on']), (int) $p['id']);
        }

        return $out;
    }

    public function removePlugin(int $tenantId, string $plugin, string $key): bool
    {
        $row = $this->db->one(
            'SELECT id, names FROM kpi_period_calendars WHERE tenant_id = :tenant_id AND calendar_key = :key',
            [':tenant_id' => $tenantId, ':key' => self::pluginKey($plugin, $key)]
        );
        if ($row === null) {
            return false;
        }
        $id = (int) $row['id'];
        $this->refuseWhileUsed($tenantId, $id);
        $this->db->run('DELETE FROM kpi_periods WHERE tenant_id = :tenant_id AND calendar_id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
        $this->db->run('DELETE FROM kpi_period_calendars WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
        $this->log('kpi_calendar.removed', $tenantId, $id, ['name' => LocalizedText::decode($row['names']), 'plugin' => $plugin]);

        return true;
    }

    // ── rows ─────────────────────────────────────────────────────────────

    /**
     * @param list<Period> $periods checked, by first day
     * @param 'id'|'key' $by how a period finds the one already there
     */
    private function writePeriods(int $tenantId, int $calendarId, array $periods, string $by): void
    {
        $existing = [];
        foreach ($this->db->all('SELECT id, period_key FROM kpi_periods WHERE tenant_id = :tenant_id AND calendar_id = :calendar_id', [':tenant_id' => $tenantId, ':calendar_id' => $calendarId]) as $row) {
            $existing[$by === 'id' ? (string) $row['id'] : (string) $row['period_key']] = (int) $row['id'];
        }
        $kept = [];
        $stamp = $this->stamp();
        // Out of the way first, so a period that moves never meets itself on the way.
        $toInsert = [];
        foreach ($periods as $i => $p) {
            $match = $by === 'id' ? (isset($p['id']) ? (string) $p['id'] : null) : ($p['key'] ?? null);
            if ($match !== null && isset($existing[$match])) {
                $kept[$existing[$match]] = $p;
            } elseif ($by === 'id' && isset($p['id'])) {
                throw GoalsRejectedException::field("periods[{$i}].id", 'This period is not one of this calendar\'s');
            } else {
                $toInsert[] = $p;
            }
        }
        $gone = array_diff(array_values($existing), array_keys($kept));
        if ($gone !== []) {
            $this->db->run(
                'DELETE FROM kpi_periods WHERE tenant_id = :tenant_id AND calendar_id = :calendar_id AND id IN (' . implode(', ', array_map('intval', $gone)) . ')',
                [':tenant_id' => $tenantId, ':calendar_id' => $calendarId]
            );
        }
        foreach ($kept as $id => $p) {
            $this->db->run(
                'UPDATE kpi_periods SET name = :name, names = :names, starts_on = :from, ends_on = :to, updated_at = :at
                  WHERE tenant_id = :tenant_id AND calendar_id = :calendar_id AND id = :id',
                [':name' => self::plain($p['names']), ':names' => LocalizedText::encode($p['names']), ':from' => $p['starts_on'], ':to' => $p['ends_on'],
                    ':at' => $stamp, ':tenant_id' => $tenantId, ':calendar_id' => $calendarId, ':id' => $id]
            );
        }
        foreach ($toInsert as $p) {
            $this->db->insert(
                'INSERT INTO kpi_periods (tenant_id, calendar_id, period_key, name, names, starts_on, ends_on, created_at, updated_at)
                 VALUES (:tenant_id, :calendar_id, :key, :name, :names, :from, :to, :at, :at2)',
                [':tenant_id' => $tenantId, ':calendar_id' => $calendarId, ':key' => $p['key'] ?? null, ':name' => self::plain($p['names']), ':names' => LocalizedText::encode($p['names']),
                    ':from' => $p['starts_on'], ':to' => $p['ends_on'], ':at' => $stamp, ':at2' => $stamp]
            );
        }
        $this->db->run('UPDATE kpi_period_calendars SET updated_at = :at WHERE tenant_id = :tenant_id AND id = :id', [':at' => $stamp, ':tenant_id' => $tenantId, ':id' => $calendarId]);
    }

    /** @return array<string, mixed> a calendar made in the settings */
    private function ownRow(int $tenantId, int $id): array
    {
        $row = $this->db->one('SELECT * FROM kpi_period_calendars WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
        if ($row === null) {
            throw GoalsRejectedException::notFound('Calendar');
        }
        if ($row['plugin'] !== null) {
            throw new GoalsRejectedException('An app keeps this calendar in step with its own dates. Change them in the app.', 409, ['code' => 'kept_by_app']);
        }

        return $row;
    }

    private function refuseWhileUsed(int $tenantId, int $id): void
    {
        $used = (int) ($this->db->one(
            'SELECT COUNT(*) AS n FROM kpis WHERE tenant_id = :tenant_id AND period_calendar_id = :id',
            [':tenant_id' => $tenantId, ':id' => $id]
        )['n'] ?? 0);
        if ($used > 0) {
            throw new GoalsRejectedException(
                $used === 1 ? 'A KPI is counted by this calendar, so it stays. Its periods can still change.' : "{$used} KPIs are counted by this calendar, so it stays. Its periods can still change.",
                409,
                ['code' => 'in_use']
            );
        }
    }

    // ── checking ─────────────────────────────────────────────────────────

    /** @return list<Period> */
    private static function cleanPeriods(mixed $periods, bool $withIds): array
    {
        if (!is_array($periods) || !array_is_list($periods)) {
            throw GoalsRejectedException::field('periods', 'periods is a list');
        }
        $clean = [];
        foreach ($periods as $i => $p) {
            if (!is_array($p)) {
                throw GoalsRejectedException::field("periods[{$i}]", 'Each period has a name, a first day and a last day');
            }
            $days = [];
            foreach (['starts_on', 'ends_on'] as $field) {
                $day = $p[$field] ?? null;
                if (!is_string($day) || !KpiPeriods::isDay($day)) {
                    throw GoalsRejectedException::field("periods[{$i}].{$field}", 'Write the day as 2026-09-01');
                }
                $days[$field] = $day;
            }
            $row = ['names' => self::name($p['name'] ?? null, "periods[{$i}].name"), 'starts_on' => $days['starts_on'], 'ends_on' => $days['ends_on']];
            if ($withIds && array_key_exists('id', $p) && $p['id'] !== null) {
                if (!is_int($p['id'])) {
                    throw GoalsRejectedException::field("periods[{$i}].id", 'id is a whole number');
                }
                $row['id'] = $p['id'];
            }
            $clean[] = $row;
        }

        return self::checked($clean);
    }

    /**
     * Sorted by first day; refused when one ends before it starts, two overlap, or there are too many.
     *
     * @param list<Period> $periods
     * @return list<Period>
     */
    private static function checked(array $periods): array
    {
        if (count($periods) > self::MAX_PERIODS) {
            throw GoalsRejectedException::field('periods', 'A calendar has at most ' . self::MAX_PERIODS . ' periods');
        }
        $keys = [];
        foreach ($periods as $i => $p) {
            if ($p['ends_on'] < $p['starts_on']) {
                throw GoalsRejectedException::field("periods[{$i}].ends_on", 'A period ends on or after the day it starts');
            }
            $key = $p['key'] ?? null;
            if (is_string($key)) {
                if (isset($keys[$key])) {
                    throw GoalsRejectedException::field("periods[{$i}].key", 'Two periods have the key ' . $key);
                }
                $keys[$key] = true;
            }
        }
        usort($periods, static fn (array $a, array $b): int => [$a['starts_on'], $a['ends_on']] <=> [$b['starts_on'], $b['ends_on']]);
        for ($i = 1, $n = count($periods); $i < $n; $i++) {
            if ($periods[$i]['starts_on'] <= $periods[$i - 1]['ends_on']) {
                throw GoalsRejectedException::field('periods', sprintf(
                    '%s and %s overlap. A day can be in one period only.',
                    self::plain($periods[$i - 1]['names']),
                    self::plain($periods[$i]['names'])
                ));
            }
        }

        return $periods;
    }

    /** @return array<string, string> */
    private static function name(mixed $name, string $field): array
    {
        try {
            return LocalizedText::normalize($name, $field, 'en', ['en', 'ar'], 200, true);
        } catch (LocalizedTextRejected $e) {
            throw GoalsRejectedException::field($field, $e->getMessage(), code: $e->details['code'] ?? null, values: isset($e->details['max']) ? ['max' => $e->details['max']] : []);
        }
    }

    private static function pluginKey(string $plugin, string $key): string
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,59}$/', $key) !== 1) {
            throw GoalsRejectedException::field('key', 'A calendar key is lowercase letters, digits and underscores, up to 60');
        }

        return $plugin . '.' . $key;
    }

    // ── answers ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $c
     * @param list<array<string, mixed>> $periods
     * @return array<string, mixed>
     */
    private static function calendar(array $c, array $periods): array
    {
        return [
            'id' => (int) $c['id'],
            'name' => (string) $c['name'],
            'names' => LocalizedText::decode($c['names']),
            'plugin' => is_string($c['plugin']) && $c['plugin'] !== '' ? $c['plugin'] : null,
            'kpi_count' => (int) $c['kpi_count'],
            'periods' => $periods,
        ];
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private static function period(array $p): array
    {
        return [
            'id' => (int) $p['id'],
            'key' => is_string($p['period_key']) && $p['period_key'] !== '' ? $p['period_key'] : null,
            'name' => (string) $p['name'],
            'names' => self::namesOf($p),
            'starts_on' => self::day($p['starts_on']),
            'ends_on' => self::day($p['ends_on']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, key: ?string, from: string, to: string}
     */
    private static function span(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'key' => is_string($row['period_key']) && $row['period_key'] !== '' ? $row['period_key'] : null,
            'from' => self::day($row['starts_on']),
            'to' => self::day($row['ends_on']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private static function namesOf(array $row): array
    {
        $names = LocalizedText::decode($row['names']);

        return $names === [] ? ['en' => (string) $row['name']] : $names;
    }

    /** @param array<string, string> $names */
    private static function plain(array $names): string
    {
        return $names['en'] ?? $names['ar'] ?? '';
    }

    private static function day(mixed $value): string
    {
        return substr((string) $value, 0, 10);
    }

    /** @param array<string, mixed> $metadata */
    private function log(string $action, int $tenantId, int $id, array $metadata): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $tenantId, 'target_type' => 'kpi_calendar', 'target_id' => $id, 'metadata' => $metadata,
        ]);
    }

    private function stamp(): string
    {
        return ($this->now)()->format('Y-m-d H:i:s');
    }
}
