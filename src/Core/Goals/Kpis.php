<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use DateTimeImmutable;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Calendar\CalendarSettings;
use Whity\Core\Db\DbBool;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTextRejected;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Sdk\Metrics\CountsByOu;
use Whity\Sdk\Metrics\Metric;
use Whity\Sdk\Metrics\MetricValue;

/**
 * The workspace's KPIs (WHIT-1511, design section 48 §4, §10, register
 * GK.1-GK.10): what is watched, its targets, and who may change it. What each
 * person may see of one is {@see KpiView}'s.
 *
 * A branch's KPI is seen by the people who reach the branch; to anyone else it
 * does not exist. So is a unit's KPI, counted for the unit and every unit
 * beneath it (#2863). A KPI by the `period` cadence is counted for the
 * periods of one of the workspace's own calendars ({@see KpiPeriodCalendars}). THE AUDIT LOG NEVER HOLDS AN AMOUNT, because reading the log
 * is a different permission from reading the money.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class Kpis
{
    public const MAX_KPIS = 200;
    public const MAX_TARGETS = 24;

    /** What a KPI is made of; changing one would make its old values mean something else. */
    private const FIXED = ['source', 'metric', 'unit', 'currency', 'cadence', 'branch_id', 'ou_id', 'period_calendar_id'];

    private readonly KpiValues $values;

    private readonly KpiPeriodCalendars $calendars;

    /**
     * @param \Closure(int): array<string, string> $effective a workspace's settings
     * @param \Closure(): DateTimeImmutable $now UTC now
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly MetricRegistry $metrics,
        private readonly \Closure $effective,
        private readonly \Closure $now,
        private readonly ?AuditLogger $audit = null,
        ?KpiPeriodCalendars $calendars = null,
    ) {
        $this->values = new KpiValues($db, $now);
        $this->calendars = $calendars ?? new KpiPeriodCalendars($db, $now, $audit);
    }

    public function values(): KpiValues
    {
        return $this->values;
    }

    public function calendars(): KpiPeriodCalendars
    {
        return $this->calendars;
    }

    // ── reading ──────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function list(int $tenantId, KpiViewer $viewer, bool $archived = false): array
    {
        $rows = array_values(array_filter(
            $this->rows($tenantId, $archived ? 'k.archived_at IS NOT NULL' : 'k.archived_at IS NULL'),
            static fn (array $r): bool => KpiView::exists($r, $viewer)
        ));

        return $this->present($tenantId, $rows, $viewer);
    }

    /** @return array<string, mixed> */
    public function get(int $tenantId, int $id, KpiViewer $viewer): array
    {
        $row = $this->visibleRow($tenantId, $id, $viewer);
        $sees = KpiView::sees($row, $viewer);

        return $this->present($tenantId, [$row], $viewer)[0] + [
            'targets' => array_map(static fn (array $t): array => KpiView::target($t, $row, $sees), $this->targets($tenantId, [$id])[$id] ?? []),
        ];
    }

    /**
     * Every value kept, the replaced ones too. Refused to a person who may not
     * see the number: even how often it was corrected says something.
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $tenantId, int $id, KpiViewer $viewer): array
    {
        $row = $this->visibleRow($tenantId, $id, $viewer);
        if (!KpiView::sees($row, $viewer)) {
            throw GoalsRejectedException::forbidden('You can see whether this KPI reaches its target. Its numbers need a permission you don\'t have.');
        }
        $today = $this->today($tenantId);

        $names = $this->periodNames($tenantId, [$row])[(int) $row['id']] ?? [];

        return array_map(static fn (array $v): array => [
            'id' => (int) $v['id'],
            'replaces_id' => InventoryDb::int($v['replaces_id']),
            'replaced_at' => KpiView::at($v['replaced_at']),
            'note' => (string) $v['note'],
        ] + KpiView::value($v, $row, $today, true, $names), $this->values->history($tenantId, $id));
    }

    /**
     * What a new KPI can be made of: the metrics this person holds the
     * permission for, the people who can own one, the branches and units they
     * reach, and the workspace's period calendars.
     *
     * @return array<string, mixed>
     */
    public function choices(int $tenantId, KpiViewer $viewer): array
    {
        $metrics = [];
        foreach ($this->metrics->availableIn($tenantId) as $key => $metric) {
            // One that is only for the whole company needs the whole company's numbers.
            if ($viewer->may($metric->permission()) && ($metric->byBranch() || self::byOu($metric) || $viewer->reads($metric->permission(), null))) {
                $metrics[] = [
                    'key' => $key, 'label' => $metric->label(), 'description' => $metric->description(), 'unit' => $metric->unit(),
                    'direction' => $metric->direction(), 'cadences' => $metric->cadences(), 'by_branch' => $metric->byBranch(), 'by_ou' => self::byOu($metric), 'counts_past' => $metric->countsPast(),
                ];
            }
        }
        $branches = array_values(array_filter(
            $this->db->all('SELECT id, name FROM organizational_units WHERE tenant_id = :tenant_id ORDER BY name, id', [':tenant_id' => $tenantId]),
            static fn (array $b): bool => $viewer->reaches((int) $b['id'])
        ));

        return [
            'metrics' => $metrics,
            'people' => array_map(static fn (array $p): array => ['profile_id' => (int) $p['id'], 'name' => (string) $p['display_name']], $this->db->all(
                "SELECT DISTINCT p.id, p.display_name FROM memberships m JOIN profiles p ON p.id = m.profile_id
                  WHERE m.tenant_id = :tenant_id AND m.status = 'active'" . \Whity\Core\Privacy\PrivatePeople::leaveOut('m.profile_id', 'm.tenant_id') . ' ORDER BY p.display_name, p.id',
                [':tenant_id' => $tenantId]
            )),
            'branches' => array_map(static fn (array $b): array => ['id' => (int) $b['id'], 'name' => (string) $b['name']], $branches),
            'calendars' => $this->calendars->choices($tenantId),
            'currency' => $this->currency($tenantId),
        ];
    }

    // ── changing ─────────────────────────────────────────────────────────

    /**
     * Makes a KPI.
     *
     * @param array<string, mixed> $data `name` (text or {en, ar}), `description`, `source`, `metric` (counted),
     *     `unit`, `currency`, `direction` (typed, sent), `cadence`, `period_calendar_id` (for the `period` cadence),
     *     `branch_id` or `ou_id` (a unit and the units beneath it), `owner_profile_id`, `shown_to_all`, `targets`
     */
    public function create(int $tenantId, KpiViewer $viewer, array $data): int
    {
        $count = (int) ($this->db->one('SELECT COUNT(*) AS n FROM kpis WHERE tenant_id = :tenant_id AND archived_at IS NULL', [':tenant_id' => $tenantId])['n'] ?? 0);
        if ($count >= self::MAX_KPIS) {
            throw new GoalsRejectedException('This workspace has ' . self::MAX_KPIS . ' KPIs. Archive one that nobody looks at first.', 409, ['code' => 'most_kpis', 'max' => self::MAX_KPIS]);
        }
        $source = self::oneOf($data['source'] ?? null, [KpiValues::COUNTED, KpiValues::TYPED, KpiValues::SENT], 'source', 'Choose where the number comes from: counted, typed or sent');
        $metric = null;
        $metricKey = null;
        if ($source === KpiValues::COUNTED) {
            $metricKey = is_string($data['metric'] ?? null) ? $data['metric'] : '';
            $metric = $this->metrics->get($metricKey, $tenantId);
            // A metric the person can't see answers like one that isn't there.
            if ($metric === null || !$viewer->may($metric->permission())) {
                throw GoalsRejectedException::field('metric', 'Choose what Whity should count', code: 'choose_count');
            }
            $unit = $metric->unit();
            $direction = $metric->direction();
        } else {
            $unit = self::oneOf($data['unit'] ?? null, [MetricValue::NUMBER, MetricValue::PERCENT, MetricValue::MONEY], 'unit', 'unit is number, percent or money');
            $direction = self::oneOf($data['direction'] ?? Metric::UP, [Metric::UP, Metric::DOWN], 'direction', 'direction is up or down');
        }
        $cadence = self::oneOf($data['cadence'] ?? Metric::MONTH, $metric?->cadences() ?? KpiPeriods::ALL, 'cadence', $metric === null ? 'cadence is week, month, quarter or period' : 'This is counted by ' . implode(', ', $metric->cadences()) . ' only');
        $calendar = null;
        if ($cadence === Metric::PERIOD) {
            $calendar = $data['period_calendar_id'] ?? null;
            if (!is_int($calendar) || !$this->calendars->exists($tenantId, $calendar)) {
                throw GoalsRejectedException::field('period_calendar_id', 'Choose the calendar whose periods it is counted for', code: 'choose_calendar');
            }
        } elseif (($data['period_calendar_id'] ?? null) !== null) {
            throw GoalsRejectedException::field('period_calendar_id', 'A calendar is only for a KPI counted by period', code: 'calendar_not_used');
        }
        $currency = null;
        if ($unit === MetricValue::MONEY) {
            $currency = is_string($data['currency'] ?? null) && $data['currency'] !== '' ? strtoupper(trim($data['currency'])) : $this->currency($tenantId);
            if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                throw GoalsRejectedException::field('currency', 'currency is three letters, such as USD');
            }
        }
        $branch = $this->branch($tenantId, $viewer, $data['branch_id'] ?? null, 'branch_id');
        if ($branch !== null && $metric !== null && !$metric->byBranch()) {
            throw GoalsRejectedException::field('branch_id', 'This is counted for the whole company only', code: 'whole_company');
        }
        $ou = $this->branch($tenantId, $viewer, $data['ou_id'] ?? null, 'ou_id');
        if ($ou !== null && $branch !== null) {
            throw GoalsRejectedException::field('ou_id', 'Choose a branch or a unit with the units beneath it, not both', code: 'one_place');
        }
        if ($ou !== null && $metric !== null && !self::byOu($metric)) {
            throw GoalsRejectedException::field('ou_id', 'This can\'t be counted for a unit and the units beneath it', code: 'no_units');
        }
        if ($metric !== null && !$viewer->reads($metric->permission(), $branch ?? $ou)) {
            throw GoalsRejectedException::field('branch_id', 'Choose a branch whose numbers you can see', code: 'choose_branch');
        }
        $name = self::name($data['name'] ?? null);
        $shown = self::flag($data['shown_to_all'] ?? ($metric === null), 'shown_to_all');
        $targets = self::cleanTargets($data['targets'] ?? [], $unit, $currency);
        $owner = $this->owner($tenantId, array_key_exists('owner_profile_id', $data) ? $data['owner_profile_id'] : $viewer->profileId);
        $description = self::text($data['description'] ?? '', 'description', 1000);

        $id = $this->db->transaction(function () use ($tenantId, $viewer, $name, $description, $source, $metricKey, $metric, $unit, $currency, $direction, $cadence, $calendar, $branch, $ou, $owner, $shown, $targets): int {
            $stamp = $this->stamp();
            $id = $this->db->insert(
                'INSERT INTO kpis (tenant_id, name, names, description, source, metric_key, data_permission, unit, currency, direction, cadence, period_calendar_id, for_branch, for_ou, ou_id,
                        owner_profile_id, shown_to_all, created_by_profile_id, created_at, updated_at)
                 VALUES (:tenant_id, :name, :names, :description, :source, :metric, :permission, :unit, :currency, :direction, :cadence, :calendar, :for_branch, :for_ou, :ou_id,
                        :owner, :shown, :actor, :at, :at2)',
                [
                    ':tenant_id' => $tenantId, ':name' => $name['en'] ?? $name['ar'] ?? '', ':names' => LocalizedText::encode($name), ':description' => $description,
                    ':source' => $source, ':metric' => $metricKey, ':permission' => $metric?->permission(), ':unit' => $unit, ':currency' => $currency,
                    ':direction' => $direction, ':cadence' => $cadence, ':calendar' => $calendar, ':for_branch' => $branch !== null, ':for_ou' => $ou !== null, ':ou_id' => $branch ?? $ou,
                    ':owner' => $owner, ':shown' => $shown,
                    ':actor' => $viewer->profileId, ':at' => $stamp, ':at2' => $stamp,
                ]
            );
            $this->writeTargets($tenantId, $id, $targets, $viewer->profileId);

            return $id;
        });
        $this->log('kpi.created', $tenantId, $id, ['name' => $name, 'source' => $source, 'metric' => $metricKey, 'cadence' => $cadence, 'target_dates' => array_column($targets, 'by_date')]);
        if ($shown && $metric !== null) {
            $this->log('kpi.shown_to_all', $tenantId, $id, ['name' => $name]);
        }

        return $id;
    }

    /**
     * Renames a KPI, gives it another owner, shows or hides its number, or
     * archives it and brings it back.
     *
     * @param array<string, mixed> $changes
     */
    public function update(int $tenantId, int $id, KpiViewer $viewer, array $changes): void
    {
        $row = $this->visibleRow($tenantId, $id, $viewer);
        foreach (self::FIXED as $field) {
            if (array_key_exists($field, $changes)) {
                throw GoalsRejectedException::field($field, 'This is fixed when the KPI is made, because its old numbers depend on it. Make a new KPI instead.', code: 'fixed_kpi');
            }
        }
        $sets = [];
        $params = [':tenant_id' => $tenantId, ':id' => $id];
        $logged = [];
        if (array_key_exists('name', $changes)) {
            $name = self::name($changes['name']);
            $sets[] = 'name = :name, names = :names';
            $params[':name'] = $name['en'] ?? $name['ar'] ?? '';
            $params[':names'] = LocalizedText::encode($name);
            $logged['name'] = $name;
        }
        if (array_key_exists('description', $changes)) {
            $sets[] = 'description = :description';
            $params[':description'] = self::text($changes['description'], 'description', 1000);
            $logged['description'] = true;
        }
        if (array_key_exists('direction', $changes)) {
            if ($row['source'] === KpiValues::COUNTED) {
                throw GoalsRejectedException::field('direction', 'Whity knows whether more or less of this is better', code: 'direction_known');
            }
            if (!KpiView::sees($row, $viewer)) {
                throw GoalsRejectedException::forbidden('Changing this needs permission to see the number');
            }
            $sets[] = 'direction = :direction';
            $params[':direction'] = self::oneOf($changes['direction'], [Metric::UP, Metric::DOWN], 'direction', 'direction is up or down');
            $logged['direction'] = $params[':direction'];
        }
        if (array_key_exists('owner_profile_id', $changes)) {
            $sets[] = 'owner_profile_id = :owner';
            $params[':owner'] = $this->owner($tenantId, $changes['owner_profile_id']);
            $logged['owner_profile_id'] = $params[':owner'];
        }
        $shown = null;
        if (array_key_exists('shown_to_all', $changes)) {
            $wanted = self::flag($changes['shown_to_all'], 'shown_to_all');
            if ($wanted !== DbBool::of($row['shown_to_all'])) {
                if ($wanted && !KpiView::holdsData($row, $viewer)) {
                    throw GoalsRejectedException::forbidden('Only someone who can see this number may show it to everyone');
                }
                $sets[] = 'shown_to_all = :shown';
                $params[':shown'] = $wanted;
                $shown = $wanted;
            }
        }
        if (array_key_exists('archived', $changes)) {
            $archived = self::flag($changes['archived'], 'archived');
            $sets[] = 'archived_at = :archived';
            $params[':archived'] = $archived ? (self::nullable($row['archived_at']) ?? $this->stamp()) : null;
            $logged['archived'] = $archived;
        }
        if ($sets !== []) {
            $this->db->run('UPDATE kpis SET ' . implode(', ', $sets) . ', updated_at = :at WHERE tenant_id = :tenant_id AND id = :id', $params + [':at' => $this->stamp()]);
        }
        if ($logged !== []) {
            $this->log('kpi.updated', $tenantId, $id, $logged);
        }
        if ($shown !== null) {
            $this->log($shown ? 'kpi.shown_to_all' : 'kpi.hidden_again', $tenantId, $id, ['name' => LocalizedText::decode($row['names'])]);
        }
    }

    /**
     * Replaces the targets with the ones given. Only for someone who sees the
     * number: moving a target and watching the verdict would give it away.
     */
    public function setTargets(int $tenantId, int $id, KpiViewer $viewer, mixed $targets): void
    {
        $row = $this->visibleRow($tenantId, $id, $viewer);
        if (!KpiView::sees($row, $viewer)) {
            throw GoalsRejectedException::forbidden('Changing a target needs permission to see the number');
        }
        $clean = self::cleanTargets($targets, (string) $row['unit'], self::nullable($row['currency']));
        $this->db->transaction(function () use ($tenantId, $id, $clean, $viewer): void {
            $this->db->run('DELETE FROM kpi_targets WHERE tenant_id = :tenant_id AND kpi_id = :kpi_id', [':tenant_id' => $tenantId, ':kpi_id' => $id]);
            $this->writeTargets($tenantId, $id, $clean, $viewer->profileId);
        });
        $this->log('kpi.targets_changed', $tenantId, $id, ['name' => LocalizedText::decode($row['names']), 'target_dates' => array_column($clean, 'by_date')]);
    }

    /**
     * Keeps a number a person typed or another system sent.
     *
     * @param array<string, mixed> $data `date` (any day of the period), `value`, `note`
     */
    public function enter(int $tenantId, int $id, KpiViewer $viewer, array $data): void
    {
        $row = $this->visibleRow($tenantId, $id, $viewer);
        $source = (string) $row['source'];
        if ($source === KpiValues::COUNTED) {
            throw new GoalsRejectedException('Whity counts this KPI, so its number can\'t be typed', 409, ['code' => 'whity_counts']);
        }
        if ($row['archived_at'] !== null) {
            throw new GoalsRejectedException('This KPI is archived. Bring it back to add a number.', 409, ['code' => 'kpi_archived']);
        }
        if ($source === KpiValues::SENT && !$viewer->system) {
            throw GoalsRejectedException::forbidden('This KPI\'s numbers are sent by another system');
        }
        if ($source === KpiValues::TYPED && ($viewer->system || !KpiView::answersFor($row, $viewer))) {
            throw GoalsRejectedException::forbidden('Only the KPI\'s owner or a manager types its number');
        }
        $date = $data['date'] ?? null;
        if (!is_string($date) || !KpiPeriods::isDay($date)) {
            throw GoalsRejectedException::field('date', 'date is a day of the period, such as 2026-12-01');
        }
        $today = $this->today($tenantId);
        $period = $this->periodOf($tenantId, $row, $date);
        if ($period[0] > $today) {
            throw GoalsRejectedException::field('date', 'This period hasn\'t started yet', code: 'period_ahead');
        }
        $amount = KpiAmount::parse($data['value'] ?? null, (string) $row['unit'], self::nullable($row['currency']), 'value');
        $this->values->record($tenantId, $id, $period, $amount, $source, $period[1] >= $today, $viewer->profileId, self::text($data['note'] ?? '', 'note', 500));
    }

    /**
     * The KPI's row, for a person who may have it counted again now.
     *
     * @return array<string, mixed>
     */
    public function countable(int $tenantId, int $id, KpiViewer $viewer): array
    {
        $row = $this->visibleRow($tenantId, $id, $viewer);
        if ($row['source'] !== KpiValues::COUNTED) {
            throw new GoalsRejectedException('This KPI\'s numbers are not counted by Whity', 409, ['code' => 'not_counted']);
        }
        if ($row['archived_at'] !== null) {
            throw new GoalsRejectedException('This KPI is archived. Bring it back to count it.', 409, ['code' => 'kpi_archived']);
        }
        if (!KpiView::answersFor($row, $viewer)) {
            throw GoalsRejectedException::forbidden('Only the KPI\'s owner or a manager has it counted again');
        }

        return $row;
    }

    /**
     * The period of a KPI that a day is in: a week, month or quarter, or one
     * of its calendar's periods.
     *
     * @param array<string, mixed> $row
     * @return array{0: string, 1: string}
     */
    private function periodOf(int $tenantId, array $row, string $date): array
    {
        if ($row['cadence'] !== Metric::PERIOD) {
            return KpiPeriods::containing((string) $row['cadence'], $date, $this->calendar($tenantId)->weekStart);
        }
        $calendar = InventoryDb::int($row['period_calendar_id']);
        $period = $calendar === null ? null : $this->calendars->containing($tenantId, $calendar, $date);
        if ($period === null) {
            throw GoalsRejectedException::field('date', 'That day is in none of the calendar\'s periods', code: 'no_period');
        }

        return [$period['from'], $period['to']];
    }

    // ── for the count and Home ───────────────────────────────────────────

    /** The workspace's day now, `Y-m-d`. */
    public function today(int $tenantId): string
    {
        return ($this->now)()->setTimezone($this->calendar($tenantId)->zone)->format('Y-m-d');
    }

    /** The workspace's zone and the day its week starts. */
    public function calendar(int $tenantId): CalendarSettings
    {
        return CalendarSettings::fromSettings(($this->effective)($tenantId));
    }

    /**
     * The KPIs a person can put on their Home: only those whose number they see.
     *
     * @return list<array{id: int, names: array<string, string>}>
     */
    public function forHome(int $tenantId, KpiViewer $viewer): array
    {
        if (!$viewer->may(CorePermissions::GOALS_READ)) {
            return [];
        }
        $out = [];
        foreach ($this->rows($tenantId, 'k.archived_at IS NULL') as $row) {
            if (KpiView::exists($row, $viewer) && KpiView::sees($row, $viewer)) {
                $out[] = ['id' => (int) $row['id'], 'names' => LocalizedText::decode($row['names'])];
            }
        }

        return $out;
    }

    // ── rows ─────────────────────────────────────────────────────────────

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function present(int $tenantId, array $rows, KpiViewer $viewer): array
    {
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $today = $this->today($tenantId);
        // Twelve quarters and a little more: the longest trend shown.
        $values = $this->values->current($tenantId, $ids, (new DateTimeImmutable($today))->modify('-40 months')->format('Y-m-d'));
        $targets = $this->targets($tenantId, $ids);
        $names = $this->periodNames($tenantId, $rows);

        return array_map(fn (array $r): array => KpiView::of(
            $r,
            $values[(int) $r['id']] ?? [],
            $targets[(int) $r['id']] ?? [],
            is_string($r['metric_key']) ? $this->metrics->get($r['metric_key'], $tenantId) : null,
            $viewer,
            $today,
            $names[(int) $r['id']] ?? []
        ), $rows);
    }

    /**
     * The names of the calendar periods of the KPIs counted by period.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, array<string, array<string, string>>> KPI => first day => names
     */
    private function periodNames(int $tenantId, array $rows): array
    {
        $calendars = [];
        foreach ($rows as $r) {
            $calendar = InventoryDb::int($r['period_calendar_id'] ?? null);
            if ($r['cadence'] === Metric::PERIOD && $calendar !== null) {
                $calendars[(int) $r['id']] = $calendar;
            }
        }
        $names = $this->calendars->names($tenantId, array_values(array_unique($calendars)));
        $out = [];
        foreach ($calendars as $kpi => $calendar) {
            $out[$kpi] = $names[$calendar] ?? [];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function rows(int $tenantId, string $where): array
    {
        return \Whity\Core\Privacy\PrivatePeople::onRecords($this->db->pdo, $this->db->all(
            'SELECT k.*, p.display_name AS owner_name, o.name AS ou_name, c.name AS calendar_name, c.names AS calendar_names
               FROM kpis k
               LEFT JOIN profiles p ON p.id = k.owner_profile_id
               LEFT JOIN organizational_units o ON o.id = k.ou_id AND o.tenant_id = k.tenant_id
               LEFT JOIN kpi_period_calendars c ON c.id = k.period_calendar_id AND c.tenant_id = k.tenant_id
              WHERE k.tenant_id = :tenant_id AND ' . $where . ' ORDER BY k.name, k.id LIMIT 500',
            [':tenant_id' => $tenantId]
        ), $tenantId, ['owner_name' => 'owner_profile_id']);
    }

    /** @return array<string, mixed> */
    private function visibleRow(int $tenantId, int $id, KpiViewer $viewer): array
    {
        $row = $this->rows($tenantId, 'k.id = ' . $id)[0] ?? null;
        if ($row === null || !KpiView::exists($row, $viewer)) {
            throw GoalsRejectedException::notFound();
        }

        return $row;
    }

    /**
     * @param list<int> $kpiIds
     * @return array<int, list<array<string, mixed>>> by KPI, earliest first
     */
    private function targets(int $tenantId, array $kpiIds): array
    {
        if ($kpiIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->all(
            'SELECT kpi_id, by_date, amount FROM kpi_targets
              WHERE tenant_id = :tenant_id AND kpi_id IN (' . implode(', ', array_map('intval', $kpiIds)) . ') ORDER BY by_date',
            [':tenant_id' => $tenantId]
        ) as $row) {
            $out[(int) $row['kpi_id']][] = $row;
        }

        return $out;
    }

    /** @param list<array{by_date: string, amount: int}> $targets */
    private function writeTargets(int $tenantId, int $kpiId, array $targets, int $actor): void
    {
        foreach ($targets as $t) {
            $this->db->insert(
                'INSERT INTO kpi_targets (tenant_id, kpi_id, by_date, amount, created_by_profile_id, created_at) VALUES (:tenant_id, :kpi_id, :by, :amount, :actor, :at)',
                [':tenant_id' => $tenantId, ':kpi_id' => $kpiId, ':by' => $t['by_date'], ':amount' => $t['amount'], ':actor' => $actor, ':at' => $this->stamp()]
            );
        }
    }

    // ── checking ─────────────────────────────────────────────────────────

    /** @return list<array{by_date: string, amount: int}> by date */
    private static function cleanTargets(mixed $targets, string $unit, ?string $currency): array
    {
        if (!is_array($targets) || !array_is_list($targets) || count($targets) > self::MAX_TARGETS) {
            throw GoalsRejectedException::field('targets', 'targets is a list of at most ' . self::MAX_TARGETS, code: 'most_targets', values: ['max' => self::MAX_TARGETS]);
        }
        $out = [];
        foreach ($targets as $i => $t) {
            $by = is_array($t) ? ($t['by_date'] ?? null) : null;
            if (!is_array($t) || !is_string($by) || !KpiPeriods::isDay($by)) {
                throw GoalsRejectedException::field("targets[{$i}].by_date", 'Choose the date to reach it by', code: 'choose_end');
            }
            if (isset($out[$by])) {
                throw GoalsRejectedException::field("targets[{$i}].by_date", 'There is already a target for this date', code: 'target_twice');
            }
            $out[$by] = ['by_date' => $by, 'amount' => KpiAmount::parse($t['value'] ?? null, $unit, $currency, "targets[{$i}].value")];
        }
        ksort($out);

        return array_values($out);
    }

    /** @return array<string, string> */
    private static function name(mixed $name): array
    {
        try {
            return LocalizedText::normalize($name, 'name', 'en', ['en', 'ar'], 200, true);
        } catch (LocalizedTextRejected $e) {
            throw GoalsRejectedException::field('name', $e->getMessage(), code: $e->details['code'] ?? null, values: isset($e->details['max']) ? ['max' => $e->details['max']] : []);
        }
    }

    private static function text(mixed $value, string $field, int $max): string
    {
        if (!is_string($value) || mb_strlen(trim($value)) > $max) {
            throw GoalsRejectedException::field($field, "{$field} is text of at most {$max} characters", code: 'text_long', values: ['max' => $max]);
        }

        return trim($value);
    }

    private static function flag(mixed $value, string $field): bool
    {
        if (!is_bool($value)) {
            throw GoalsRejectedException::field($field, "{$field} is true or false");
        }

        return $value;
    }

    /** @param list<string> $allowed */
    private static function oneOf(mixed $value, array $allowed, string $field, string $message): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw GoalsRejectedException::field($field, $message, code: 'choose_one');
        }

        return $value;
    }

    private function owner(int $tenantId, mixed $id): ?int
    {
        if ($id === null) {
            return null;
        }
        if (!is_int($id) || $this->db->one(
            "SELECT 1 AS hit FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = 'active'",
            [':tenant_id' => $tenantId, ':profile_id' => $id]
        ) === null) {
            throw GoalsRejectedException::field('owner_profile_id', 'Choose someone who works here', code: 'choose_person');
        }

        return $id;
    }

    private function branch(int $tenantId, KpiViewer $viewer, mixed $id, string $field): ?int
    {
        if ($id === null) {
            return null;
        }
        if (!is_int($id) || !$viewer->reaches($id)
            || $this->db->one('SELECT 1 AS hit FROM organizational_units WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]) === null) {
            throw GoalsRejectedException::field($field, 'Choose a branch or team of this company', code: 'choose_branch');
        }

        return $id;
    }

    /** Whether a metric can be counted for a unit and the units beneath it (SDK 1.224). */
    public static function byOu(Metric $metric): bool
    {
        return $metric instanceof CountsByOu && $metric->byOu();
    }

    private function currency(int $tenantId): string
    {
        $currency = strtoupper(trim(($this->effective)($tenantId)[SettingsRegistry::BILLING_DEFAULT_CURRENCY] ?? ''));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'USD';
    }

    /** @param array<string, mixed> $metadata never an amount */
    private function log(string $action, int $tenantId, int $id, array $metadata): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $tenantId, 'target_type' => 'kpi', 'target_id' => $id, 'metadata' => $metadata,
        ]);
    }

    private function stamp(): string
    {
        return ($this->now)()->format('Y-m-d H:i:s');
    }

    private static function nullable(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
