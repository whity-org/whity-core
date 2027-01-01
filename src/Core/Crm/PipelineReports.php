<?php

declare(strict_types=1);

namespace Whity\Core\Crm;

use DateTimeImmutable;
use DateTimeZone;
use Whity\Core\Inventory\InventoryDb;

/**
 * Sales › Reports (WHIT-1459, design section 42 §9, register CR.24-CR.29).
 *
 * Worked out from the deals, their moves, activities and leads each time, like
 * the appointments report (AP.9), so a corrected deal changes the past at once.
 * Every report answers the same shape: `key`, `from`, `to`, `previous_from`,
 * `totals`, `previous` (the period before, for the trend, where it means
 * something) and `rows`. Money is never added across currencies: every amount
 * is a list of `{currency, …}` lines (CU.1-CU.4).
 *
 * WHO SEES WHAT is the caller's: with `owner_profile_id` the figures are that
 * person's (the routes force it to the caller without `deals:reports`).
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class PipelineReports
{
    public const KEYS = ['by_stage', 'forecast', 'win_rate', 'lost_reasons', 'sales_cycle', 'stage_conversion', 'activity', 'leads'];

    public const PERIODS = ['this_month', 'last_month', 'last_3_months', 'last_6_months', 'last_12_months'];

    /** The breakdowns of the win rate. */
    public const WIN_RATE_BY = ['owner', 'pipeline', 'source'];

    /** Months the forecast looks ahead, this one included. */
    public const FORECAST_MONTHS = 6;

    /**
     * @param \Closure(int): DateTimeZone $zone the workspace's time zone
     * @param \Closure(): DateTimeImmutable|null $clock
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly Pipelines $pipelines,
        private readonly \Closure $zone,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * A named period as `[from, to, previousFrom]` in UTC, by the workspace's
     * calendar months; "last n months" includes this one. The period before
     * is as long and ends where this one starts.
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable, 2: DateTimeImmutable}
     */
    public function period(int $tenantId, string $name): array
    {
        if (!in_array($name, self::PERIODS, true)) {
            throw CrmRejectedException::field('period', 'period is one of ' . implode(', ', self::PERIODS));
        }
        $month = $this->now()->setTimezone(($this->zone)($tenantId))->setTime(0, 0)->modify('first day of this month');
        [$from, $to, $prev] = match ($name) {
            'last_month' => [$month->modify('-1 month'), $month, $month->modify('-2 months')],
            'this_month' => [$month, $month->modify('+1 month'), $month->modify('-1 month')],
            default => (static function () use ($month, $name): array {
                $n = (int) preg_replace('/\D/', '', $name);
                $to = $month->modify('+1 month');
                $from = $to->modify('-' . $n . ' months');

                return [$from, $to, $from->modify('-' . $n . ' months')];
            })(),
        };
        $utc = new DateTimeZone('UTC');

        return [$from->setTimezone($utc), $to->setTimezone($utc), $prev->setTimezone($utc)];
    }

    /**
     * Dates typed by a person (`YYYY-MM-DD`, both included) as the same three
     * moments, in the workspace's zone. At most two years.
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable, 2: DateTimeImmutable}
     */
    public function range(int $tenantId, string $from, string $to): array
    {
        $zone = ($this->zone)($tenantId);
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from, $zone);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to, $zone);
        if ($start === false || $end === false || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to) {
            throw CrmRejectedException::field('from', 'from and to are dates such as 2026-12-01', code: 'date_wrong');
        }
        $end = $end->modify('+1 day');
        if ($end <= $start || $end > $start->modify('+2 years')) {
            throw CrmRejectedException::field('to', 'to is on or after from, and at most two years later', code: 'period_wrong');
        }
        $utc = new DateTimeZone('UTC');
        $previous = $start->modify('-' . ($end->getTimestamp() - $start->getTimestamp()) . ' seconds');

        return [$start->setTimezone($utc), $end->setTimezone($utc), $previous->setTimezone($utc)];
    }

    /**
     * One report.
     *
     * @param array{owner_profile_id?: ?int, pipeline_id?: ?int, by?: ?string} $filters
     * @return array<string, mixed>
     */
    public function build(int $tenantId, string $key, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $previousFrom, array $filters = []): array
    {
        $owner = $filters['owner_profile_id'] ?? null;
        $pipelineId = $filters['pipeline_id'] ?? null;
        $base = [
            'key' => $key,
            'from' => self::at($from),
            'to' => self::at($to),
            'previous_from' => self::at($previousFrom),
            'owner_profile_id' => $owner,
            'pipeline_id' => $pipelineId,
        ];

        return $base + match ($key) {
            'by_stage' => $this->byStage($tenantId, $pipelineId, $owner),
            'forecast' => $this->forecast($tenantId, $pipelineId, $owner),
            'win_rate' => $this->winRate($tenantId, $from, $to, $previousFrom, $pipelineId, $owner, $filters['by'] ?? 'owner'),
            'lost_reasons' => $this->lostReasons($tenantId, $from, $to, $previousFrom, $pipelineId, $owner),
            'sales_cycle' => $this->salesCycle($tenantId, $from, $to, $previousFrom, $pipelineId, $owner),
            'stage_conversion' => $this->stageConversion($tenantId, $from, $to, $pipelineId, $owner),
            'activity' => $this->activity($tenantId, $from, $to, $previousFrom, $owner),
            'leads' => $this->leads($tenantId, $from, $to, $previousFrom, $owner),
            default => throw CrmRejectedException::field('key', 'The reports are ' . implode(', ', self::KEYS)),
        };
    }

    /**
     * The dashboard card (§9): open value and weighted value, won this month
     * against last month, and how many deals are going quiet.
     *
     * @return array<string, mixed>
     */
    public function card(int $tenantId, ?int $owner): array
    {
        [$from, $to, $previousFrom] = $this->period($tenantId, 'this_month');
        [$ownerSql, $params] = self::owner('d', $owner);
        $params[':tenant_id'] = $tenantId;
        $open = $this->money($this->db->all(
            "SELECT d.currency, COUNT(*) AS n, SUM(d.value_minor) AS value_minor, SUM(d.value_minor * COALESCE(d.probability_bp, s.probability_bp)) AS weighted_bp
               FROM crm_deals d JOIN crm_stages s ON s.tenant_id = d.tenant_id AND s.id = d.stage_id
              WHERE d.tenant_id = :tenant_id AND d.status = 'open' AND d.archived_at IS NULL{$ownerSql}
              GROUP BY d.currency",
            $params
        ));
        $won = fn (DateTimeImmutable $a, DateTimeImmutable $b): array => $this->money($this->db->all(
            "SELECT d.currency, COUNT(*) AS n, SUM(d.value_minor) AS value_minor
               FROM crm_deals d
              WHERE d.tenant_id = :tenant_id AND d.status = 'won' AND d.archived_at IS NULL AND d.closed_at >= :from AND d.closed_at < :to{$ownerSql}
              GROUP BY d.currency",
            $params + [':from' => self::at($a), ':to' => self::at($b)]
        ));

        return [
            'open' => $open,
            'won' => $won($from, $to),
            'won_previous' => $won($previousFrom, $from),
            'going_quiet' => $this->quietCount($tenantId, $owner),
            'no_next_step' => $this->noNextStepCount($tenantId, $owner),
            'owner_profile_id' => $owner,
        ];
    }

    // ── the reports ──────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function byStage(int $tenantId, ?int $pipelineId, ?int $owner): array
    {
        $pipeline = $this->pipelines->get($tenantId, $pipelineId ?? $this->pipelines->defaultId($tenantId));
        [$ownerSql, $params] = self::owner('d', $owner);
        $rows = $this->db->all(
            "SELECT d.stage_id, d.currency, COUNT(*) AS n, SUM(d.value_minor) AS value_minor,
                    SUM(d.value_minor * COALESCE(d.probability_bp, s.probability_bp)) AS weighted_bp
               FROM crm_deals d JOIN crm_stages s ON s.tenant_id = d.tenant_id AND s.id = d.stage_id
              WHERE d.tenant_id = :tenant_id AND d.pipeline_id = :pipeline_id AND d.status = 'open' AND d.archived_at IS NULL{$ownerSql}
              GROUP BY d.stage_id, d.currency",
            $params + [':tenant_id' => $tenantId, ':pipeline_id' => (int) $pipeline['id']]
        );
        $byStage = [];
        foreach ($rows as $r) {
            $byStage[(int) $r['stage_id']][] = $r;
        }
        $out = [];
        foreach ($pipeline['stages'] as $stage) {
            $money = $this->money($byStage[$stage['id']] ?? []);
            $out[] = [
                'key' => (string) $stage['id'],
                'label' => self::names($stage['names'] ?? null, (string) $stage['name']),
                'count' => array_sum(array_column($money, 'count')),
                'probability' => (int) $stage['probability'],
                'money' => $money,
            ];
        }

        return [
            'pipeline_id' => (int) $pipeline['id'],
            'totals' => ['count' => array_sum(array_column($out, 'count')), 'money' => $this->money($rows)],
            'previous' => null,
            'rows' => $out,
        ];
    }

    /** @return array<string, mixed> */
    private function forecast(int $tenantId, ?int $pipelineId, ?int $owner): array
    {
        $zone = ($this->zone)($tenantId);
        $month = $this->now()->setTimezone($zone)->setTime(0, 0)->modify('first day of this month');
        $today = $this->now()->setTimezone($zone)->format('Y-m-d');
        $end = $month->modify('+' . self::FORECAST_MONTHS . ' months');
        [$ownerSql, $params] = self::owner('d', $owner);
        [$pipelineSql, $pipelineParams] = self::pipeline('d', $pipelineId);
        $params += $pipelineParams + [':tenant_id' => $tenantId];

        $open = $this->db->all(
            "SELECT d.expected_close_on, d.currency, d.value_minor, COALESCE(d.probability_bp, s.probability_bp) AS probability_bp
               FROM crm_deals d JOIN crm_stages s ON s.tenant_id = d.tenant_id AND s.id = d.stage_id
              WHERE d.tenant_id = :tenant_id AND d.status = 'open' AND d.archived_at IS NULL AND d.expected_close_on IS NOT NULL
                AND d.expected_close_on < :end{$ownerSql}{$pipelineSql}",
            $params + [':end' => $end->format('Y-m-d')]
        );
        $won = $this->db->all(
            "SELECT d.closed_at, d.currency, d.value_minor FROM crm_deals d
              WHERE d.tenant_id = :tenant_id AND d.status = 'won' AND d.archived_at IS NULL AND d.closed_at >= :from AND d.closed_at < :to{$ownerSql}{$pipelineSql}",
            $params + [':from' => self::at($month->setTimezone(new DateTimeZone('UTC'))), ':to' => self::at($end->setTimezone(new DateTimeZone('UTC')))]
        );

        $months = [];
        for ($i = 0; $i < self::FORECAST_MONTHS; $i++) {
            $key = $month->modify('+' . $i . ' months')->format('Y-m');
            $months[$key] = ['key' => $key, 'label' => $key, 'count' => 0, 'lines' => []];
        }
        $overdue = ['count' => 0, 'lines' => []];
        foreach ($open as $r) {
            $day = substr((string) $r['expected_close_on'], 0, 10);
            $line = ['currency' => (string) $r['currency'], 'count' => 1, 'value_minor' => (int) $r['value_minor'],
                'weighted_bp' => (int) $r['value_minor'] * (int) $r['probability_bp'], 'won_minor' => 0];
            if ($day < $today) {
                $overdue['count']++;
                $overdue['lines'][] = $line;
                continue;
            }
            $key = substr($day, 0, 7);
            if (isset($months[$key])) {
                $months[$key]['count']++;
                $months[$key]['lines'][] = $line;
            }
        }
        foreach ($won as $r) {
            $key = (new DateTimeImmutable((string) $r['closed_at'], new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m');
            if (isset($months[$key])) {
                $months[$key]['lines'][] = ['currency' => (string) $r['currency'], 'count' => 0, 'value_minor' => 0, 'weighted_bp' => 0, 'won_minor' => (int) $r['value_minor']];
            }
        }
        $rows = array_map(fn (array $m): array => ['key' => $m['key'], 'label' => $m['label'], 'count' => $m['count'], 'money' => $this->forecastMoney($m['lines'])], array_values($months));
        $all = array_merge(...array_map(static fn (array $m): array => $m['lines'], array_values($months)));

        return [
            'totals' => ['count' => array_sum(array_column($rows, 'count')), 'money' => $this->forecastMoney($all)],
            'previous' => null,
            'overdue' => ['count' => $overdue['count'], 'money' => $this->forecastMoney($overdue['lines'])],
            'rows' => $rows,
        ];
    }

    /** @return array<string, mixed> */
    private function winRate(int $tenantId, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $previousFrom, ?int $pipelineId, ?int $owner, mixed $by): array
    {
        if (!is_string($by) || !in_array($by, self::WIN_RATE_BY, true)) {
            throw CrmRejectedException::field('by', 'by is one of ' . implode(', ', self::WIN_RATE_BY));
        }
        $closed = fn (DateTimeImmutable $a, DateTimeImmutable $b): array => $this->closedDeals($tenantId, $a, $b, $pipelineId, $owner);
        $groups = [];
        $all = [];
        foreach ($closed($from, $to) as $r) {
            $key = match ($by) {
                'pipeline' => (string) $r['pipeline_id'],
                'source' => (string) $r['source'],
                default => $r['owner_profile_id'] === null ? 'none' : (string) $r['owner_profile_id'],
            };
            $groups[$key][] = $r;
            $all[] = $r;
        }
        $labels = $this->labels($tenantId, $by, array_keys($groups));
        $rows = [];
        foreach ($groups as $key => $deals) {
            $rows[] = ['key' => (string) $key, 'label' => $labels[(string) $key] ?? (string) $key] + self::rate($deals);
        }
        usort($rows, static fn (array $a, array $b): int => [$b['won'] + $b['lost'], $a['key']] <=> [$a['won'] + $a['lost'], $b['key']]);

        return ['by' => $by, 'totals' => self::rate($all), 'previous' => self::rate($closed($previousFrom, $from)), 'rows' => $rows];
    }

    /** @return array<string, mixed> */
    private function lostReasons(int $tenantId, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $previousFrom, ?int $pipelineId, ?int $owner): array
    {
        $lost = fn (DateTimeImmutable $a, DateTimeImmutable $b): array => array_values(array_filter(
            $this->closedDeals($tenantId, $a, $b, $pipelineId, $owner),
            static fn (array $r): bool => $r['status'] === 'lost'
        ));
        $reasons = [];
        foreach ($this->db->all('SELECT id, name, names FROM crm_lost_reasons WHERE tenant_id = :tenant_id', [':tenant_id' => $tenantId]) as $r) {
            $reasons[(string) $r['id']] = self::names($r['names'], (string) $r['name']);
        }
        $groups = [];
        $deals = $lost($from, $to);
        foreach ($deals as $r) {
            $key = $r['lost_reason_id'] === null ? 'none' : (string) $r['lost_reason_id'];
            $groups[$key][] = ['currency' => $r['currency'], 'n' => 1, 'value_minor' => $r['value_minor']];
        }
        $rows = [];
        foreach ($groups as $key => $lines) {
            $rows[] = ['key' => (string) $key, 'label' => $reasons[(string) $key] ?? ['en' => 'No reason given', 'ar' => 'بلا سبب'], 'count' => count($lines), 'money' => $this->money($lines)];
        }
        usort($rows, static fn (array $a, array $b): int => [$b['count'], $a['key']] <=> [$a['count'], $b['key']]);
        $lines = array_map(static fn (array $r): array => ['currency' => $r['currency'], 'n' => 1, 'value_minor' => $r['value_minor']], $deals);

        return ['totals' => ['count' => count($deals), 'money' => $this->money($lines)], 'previous' => ['count' => count($lost($previousFrom, $from))], 'rows' => $rows];
    }

    /** @return array<string, mixed> */
    private function salesCycle(int $tenantId, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $previousFrom, ?int $pipelineId, ?int $owner): array
    {
        $won = fn (DateTimeImmutable $a, DateTimeImmutable $b): array => array_values(array_filter(
            $this->closedDeals($tenantId, $a, $b, $pipelineId, $owner),
            static fn (array $r): bool => $r['status'] === 'won'
        ));
        $days = static fn (array $deals): array => array_map(
            static fn (array $r): float => max(0, strtotime($r['closed_at'] . ' UTC') - strtotime($r['created_at'] . ' UTC')) / 86400,
            $deals
        );
        $deals = $won($from, $to);

        // Days in each stage, from the moves of the deals won in the period.
        $inStage = [];
        if ($deals !== []) {
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $deals);
            $marks = [];
            $params = [':tenant_id' => $tenantId];
            foreach ($ids as $i => $id) {
                $marks[] = ':d' . $i;
                $params[':d' . $i] = $id;
            }
            $moves = $this->db->all(
                'SELECT m.deal_id, m.to_stage_id, m.moved_at FROM crm_deal_moves m
                  WHERE m.tenant_id = :tenant_id AND m.deal_id IN (' . implode(', ', $marks) . ')
                  ORDER BY m.deal_id, m.moved_at, m.id',
                $params
            );
            $previous = null;
            foreach ($moves as $m) {
                if ($previous !== null && $previous['deal_id'] === $m['deal_id'] && $previous['to_stage_id'] !== null) {
                    $inStage[(string) $previous['to_stage_id']][] = max(0, strtotime($m['moved_at'] . ' UTC') - strtotime($previous['moved_at'] . ' UTC')) / 86400;
                }
                $previous = $m;
            }
        }
        $stages = [];
        foreach ($this->db->all('SELECT id, name, names, pipeline_id, position FROM crm_stages WHERE tenant_id = :tenant_id ORDER BY pipeline_id, position, id', [':tenant_id' => $tenantId]) as $s) {
            $stages[(string) $s['id']] = self::names($s['names'], (string) $s['name']);
        }
        $rows = [];
        foreach ($stages as $id => $label) {
            if (isset($inStage[$id])) {
                $rows[] = ['key' => $id, 'label' => $label, 'count' => count($inStage[$id]), 'average_days' => self::average($inStage[$id]), 'median_days' => self::median($inStage[$id])];
            }
        }
        $now = array_values($days($deals));
        $before = array_values($days($won($previousFrom, $from)));

        return [
            'totals' => ['count' => count($now), 'average_days' => self::average($now), 'median_days' => self::median($now)],
            'previous' => ['count' => count($before), 'average_days' => self::average($before), 'median_days' => self::median($before)],
            'rows' => $rows,
        ];
    }

    /** @return array<string, mixed> */
    private function stageConversion(int $tenantId, DateTimeImmutable $from, DateTimeImmutable $to, ?int $pipelineId, ?int $owner): array
    {
        $pipeline = $this->pipelines->get($tenantId, $pipelineId ?? $this->pipelines->defaultId($tenantId));
        $position = [];
        foreach ($pipeline['stages'] as $stage) {
            $position[(int) $stage['id']] = (int) $stage['position'];
        }
        [$ownerSql, $params] = self::owner('d', $owner);
        // Every move of the pipeline's deals that entered a stage in the period, with what happened after.
        $entered = $this->db->all(
            "SELECT DISTINCT m.deal_id, m.to_stage_id, d.status FROM crm_deal_moves m
               JOIN crm_deals d ON d.tenant_id = m.tenant_id AND d.id = m.deal_id
              WHERE m.tenant_id = :tenant_id AND m.to_pipeline_id = :pipeline_id AND m.to_stage_id IS NOT NULL
                AND m.moved_at >= :from AND m.moved_at < :to AND d.archived_at IS NULL{$ownerSql}",
            $params + [':tenant_id' => $tenantId, ':pipeline_id' => (int) $pipeline['id'], ':from' => self::at($from), ':to' => self::at($to)]
        );
        $furthest = [];
        if ($entered !== []) {
            $ids = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['deal_id'], $entered)));
            $marks = [];
            $p = [':tenant_id' => $tenantId];
            foreach ($ids as $i => $id) {
                $marks[] = ':d' . $i;
                $p[':d' . $i] = $id;
            }
            foreach ($this->db->all(
                'SELECT m.deal_id, m.to_stage_id FROM crm_deal_moves m WHERE m.tenant_id = :tenant_id AND m.to_stage_id IS NOT NULL AND m.deal_id IN (' . implode(', ', $marks) . ')',
                $p
            ) as $m) {
                $pos = $position[(int) $m['to_stage_id']] ?? -1;
                $furthest[(int) $m['deal_id']] = max($furthest[(int) $m['deal_id']] ?? -1, $pos);
            }
        }
        $rows = [];
        foreach ($pipeline['stages'] as $stage) {
            $deals = array_values(array_filter($entered, static fn (array $r): bool => (int) $r['to_stage_id'] === (int) $stage['id']));
            $n = count($deals);
            $movedOn = count(array_filter($deals, static fn (array $r): bool => $r['status'] === 'won' || ($furthest[(int) $r['deal_id']] ?? -1) > (int) $stage['position']));
            $won = count(array_filter($deals, static fn (array $r): bool => $r['status'] === 'won'));
            $rows[] = [
                'key' => (string) $stage['id'],
                'label' => self::names($stage['names'] ?? null, (string) $stage['name']),
                'entered' => $n,
                'moved_on' => $movedOn,
                'won' => $won,
                'moved_on_rate' => $n === 0 ? null : round($movedOn / $n, 4),
                'won_rate' => $n === 0 ? null : round($won / $n, 4),
            ];
        }

        return ['pipeline_id' => (int) $pipeline['id'], 'totals' => ['entered' => count(array_unique(array_column($entered, 'deal_id')))], 'previous' => null, 'rows' => $rows];
    }

    /** @return array<string, mixed> */
    private function activity(int $tenantId, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $previousFrom, ?int $owner): array
    {
        $count = function (DateTimeImmutable $a, DateTimeImmutable $b) use ($tenantId, $owner): array {
            $params = [':tenant_id' => $tenantId, ':from' => self::at($a), ':to' => self::at($b)];
            $ownerSql = '';
            if ($owner !== null) {
                $ownerSql = ' AND a.created_by_profile_id = :owner';
                $params[':owner'] = $owner;
            }

            return $this->db->all(
                "SELECT a.created_by_profile_id AS profile_id, p.display_name, a.kind, COUNT(*) AS n
                   FROM crm_activities a LEFT JOIN profiles p ON p.id = a.created_by_profile_id
                  WHERE a.tenant_id = :tenant_id AND a.deleted_at IS NULL AND a.done_at IS NOT NULL
                    AND a.occurred_at >= :from AND a.occurred_at < :to{$ownerSql}
                  GROUP BY a.created_by_profile_id, p.display_name, a.kind",
                $params
            );
        };
        $people = [];
        $totals = ['total' => 0] + array_fill_keys(Activities::KINDS, 0);
        foreach ($count($from, $to) as $r) {
            $key = $r['profile_id'] === null ? 'none' : (string) $r['profile_id'];
            $people[$key] ??= ['key' => $key, 'label' => is_string($r['display_name']) && $r['display_name'] !== '' ? $r['display_name'] : '—', 'total' => 0] + array_fill_keys(Activities::KINDS, 0);
            $kind = in_array($r['kind'], Activities::KINDS, true) ? (string) $r['kind'] : 'note';
            $people[$key][$kind] += (int) $r['n'];
            $people[$key]['total'] += (int) $r['n'];
            $totals[$kind] += (int) $r['n'];
            $totals['total'] += (int) $r['n'];
        }
        $rows = array_values($people);
        usort($rows, static fn (array $a, array $b): int => [$b['total'], $a['key']] <=> [$a['total'], $b['key']]);
        $previous = array_sum(array_map(static fn (array $r): int => (int) $r['n'], $count($previousFrom, $from)));

        return [
            'totals' => $totals + ['no_next_step' => $this->noNextStepCount($tenantId, $owner), 'going_quiet' => $this->quietCount($tenantId, $owner)],
            'previous' => ['total' => $previous],
            'rows' => $rows,
        ];
    }

    /** @return array<string, mixed> */
    private function leads(int $tenantId, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $previousFrom, ?int $owner): array
    {
        $fetch = function (DateTimeImmutable $a, DateTimeImmutable $b) use ($tenantId, $owner): array {
            $params = [':tenant_id' => $tenantId, ':from' => self::at($a), ':to' => self::at($b)];
            $ownerSql = '';
            if ($owner !== null) {
                $ownerSql = ' AND l.owner_profile_id = :owner';
                $params[':owner'] = $owner;
            }

            return $this->db->all(
                "SELECT l.source, l.status, l.created_at, l.converted_at FROM crm_leads l
                  WHERE l.tenant_id = :tenant_id AND l.archived_at IS NULL AND l.created_at >= :from AND l.created_at < :to{$ownerSql}",
                $params
            );
        };
        $sum = static function (array $leads): array {
            $converted = array_values(array_filter($leads, static fn (array $l): bool => $l['status'] === 'converted'));
            $days = array_map(static fn (array $l): float => max(0, strtotime((string) $l['converted_at'] . ' UTC') - strtotime($l['created_at'] . ' UTC')) / 86400, array_filter($converted, static fn (array $l): bool => is_string($l['converted_at'])));
            $n = count($leads);

            return [
                'new' => $n,
                'converted' => count($converted),
                'disqualified' => count(array_filter($leads, static fn (array $l): bool => $l['status'] === 'disqualified')),
                'open' => count(array_filter($leads, static fn (array $l): bool => in_array($l['status'], ['new', 'contacted'], true))),
                'conversion_rate' => $n === 0 ? null : round(count($converted) / $n, 4),
                'average_days_to_convert' => self::average(array_values($days)),
            ];
        };
        $leads = $fetch($from, $to);
        $bySource = [];
        foreach ($leads as $l) {
            $bySource[(string) $l['source']][] = $l;
        }
        $rows = [];
        foreach ($bySource as $source => $group) {
            $rows[] = ['key' => (string) $source, 'label' => (string) $source] + $sum($group);
        }
        usort($rows, static fn (array $a, array $b): int => [$b['new'], $a['key']] <=> [$a['new'], $b['key']]);

        return ['totals' => $sum($leads), 'previous' => $sum($fetch($previousFrom, $from)), 'rows' => $rows];
    }

    // ── shared reads ─────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> deals won or lost in the window */
    private function closedDeals(int $tenantId, DateTimeImmutable $from, DateTimeImmutable $to, ?int $pipelineId, ?int $owner): array
    {
        [$ownerSql, $params] = self::owner('d', $owner);
        [$pipelineSql, $pipelineParams] = self::pipeline('d', $pipelineId);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'status' => (string) $r['status'], 'currency' => (string) $r['currency'], 'value_minor' => (int) $r['value_minor'],
            'pipeline_id' => (int) $r['pipeline_id'], 'owner_profile_id' => InventoryDb::int($r['owner_profile_id']), 'source' => (string) $r['source'],
            'lost_reason_id' => InventoryDb::int($r['lost_reason_id']), 'created_at' => (string) $r['created_at'], 'closed_at' => (string) $r['closed_at'],
        ], $this->db->all(
            "SELECT d.id, d.status, d.currency, d.value_minor, d.pipeline_id, d.owner_profile_id, d.source, d.lost_reason_id, d.created_at, d.closed_at
               FROM crm_deals d
              WHERE d.tenant_id = :tenant_id AND d.status IN ('won', 'lost') AND d.archived_at IS NULL
                AND d.closed_at >= :from AND d.closed_at < :to{$ownerSql}{$pipelineSql}",
            $params + $pipelineParams + [':tenant_id' => $tenantId, ':from' => self::at($from), ':to' => self::at($to)]
        ));
    }

    /**
     * Open deals quiet for longer than their stage allows (as the deal page
     * counts it: since the later of the last activity and entering the stage).
     */
    public function quietCount(int $tenantId, ?int $owner): int
    {
        return count($this->quietDeals($tenantId, $owner));
    }

    /**
     * @return list<array{id: int, title: string, owner_profile_id: ?int, quiet_days: int, quiet_told_at: ?string, quiet_since: string}>
     */
    public function quietDeals(int $tenantId, ?int $owner = null): array
    {
        [$ownerSql, $params] = self::owner('d', $owner);
        $out = [];
        $now = $this->now()->getTimestamp();
        foreach ($this->db->all(
            "SELECT d.id, d.title, d.owner_profile_id, d.last_activity_at, d.stage_entered_at, d.quiet_told_at, s.stale_after_days
               FROM crm_deals d JOIN crm_stages s ON s.tenant_id = d.tenant_id AND s.id = d.stage_id
              WHERE d.tenant_id = :tenant_id AND d.status = 'open' AND d.archived_at IS NULL AND s.stale_after_days IS NOT NULL{$ownerSql}",
            $params + [':tenant_id' => $tenantId]
        ) as $r) {
            $since = max((string) ($r['last_activity_at'] ?? ''), (string) $r['stage_entered_at']);
            $days = $since === '' ? 0 : (int) floor(($now - strtotime($since . ' UTC')) / 86400);
            if ($days > (int) $r['stale_after_days']) {
                $out[] = [
                    'id' => (int) $r['id'], 'title' => (string) $r['title'], 'owner_profile_id' => InventoryDb::int($r['owner_profile_id']),
                    'quiet_days' => $days, 'quiet_told_at' => is_string($r['quiet_told_at']) ? $r['quiet_told_at'] : null, 'quiet_since' => $since,
                ];
            }
        }

        return $out;
    }

    private function noNextStepCount(int $tenantId, ?int $owner): int
    {
        [$ownerSql, $params] = self::owner('d', $owner);

        return (int) ($this->db->one(
            "SELECT COUNT(*) AS n FROM crm_deals d
              WHERE d.tenant_id = :tenant_id AND d.status = 'open' AND d.archived_at IS NULL AND d.next_activity_at IS NULL{$ownerSql}",
            $params + [':tenant_id' => $tenantId]
        )['n'] ?? 0);
    }

    /**
     * Names for a breakdown's keys.
     *
     * @param list<int|string> $keys
     * @return array<string, mixed>
     */
    private function labels(int $tenantId, string $by, array $keys): array
    {
        $out = [];
        if ($by === 'owner') {
            foreach ($this->db->all(
                "SELECT DISTINCT p.id, p.display_name FROM memberships m JOIN profiles p ON p.id = m.profile_id WHERE m.tenant_id = :tenant_id",
                [':tenant_id' => $tenantId]
            ) as $p) {
                $out[(string) $p['id']] = (string) $p['display_name'];
            }
            $out['none'] = ['en' => 'No owner', 'ar' => 'بلا مسؤول'];
        } elseif ($by === 'pipeline') {
            foreach ($this->db->all('SELECT id, name, names FROM crm_pipelines WHERE tenant_id = :tenant_id', [':tenant_id' => $tenantId]) as $p) {
                $out[(string) $p['id']] = self::names($p['names'], (string) $p['name']);
            }
        }
        unset($keys);

        return $out;
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * Lines per currency: `{currency, count, value_minor, weighted_minor}`
     * from rows with `currency`, `n`, `value_minor` and maybe `weighted_bp`.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{currency: string, count: int, value_minor: int, weighted_minor: int}>
     */
    private function money(array $rows): array
    {
        $by = [];
        foreach ($rows as $r) {
            $c = (string) $r['currency'];
            $by[$c] ??= ['currency' => $c, 'count' => 0, 'value_minor' => 0, 'weighted_bp' => 0];
            $by[$c]['count'] += (int) ($r['n'] ?? 1);
            $by[$c]['value_minor'] += (int) ($r['value_minor'] ?? 0);
            $by[$c]['weighted_bp'] += (int) ($r['weighted_bp'] ?? 0);
        }
        ksort($by);

        return array_values(array_map(static fn (array $l): array => [
            'currency' => $l['currency'], 'count' => $l['count'], 'value_minor' => $l['value_minor'], 'weighted_minor' => self::divide($l['weighted_bp'], 10000),
        ], $by));
    }

    /**
     * @param list<array{currency: string, count: int, value_minor: int, weighted_bp: int, won_minor: int}> $lines
     * @return list<array{currency: string, count: int, value_minor: int, weighted_minor: int, won_minor: int}>
     */
    private function forecastMoney(array $lines): array
    {
        $by = [];
        foreach ($lines as $l) {
            $c = $l['currency'];
            $by[$c] ??= ['currency' => $c, 'count' => 0, 'value_minor' => 0, 'weighted_bp' => 0, 'won_minor' => 0];
            $by[$c]['count'] += $l['count'];
            $by[$c]['value_minor'] += $l['value_minor'];
            $by[$c]['weighted_bp'] += $l['weighted_bp'];
            $by[$c]['won_minor'] += $l['won_minor'];
        }
        ksort($by);

        return array_values(array_map(static fn (array $l): array => [
            'currency' => $l['currency'], 'count' => $l['count'], 'value_minor' => $l['value_minor'],
            'weighted_minor' => self::divide($l['weighted_bp'], 10000), 'won_minor' => $l['won_minor'],
        ], $by));
    }

    /**
     * Won and lost by count, and by value per currency.
     *
     * @param list<array<string, mixed>> $deals
     * @return array{won: int, lost: int, rate: ?float, money: list<array{currency: string, won_minor: int, lost_minor: int, rate: ?float}>}
     */
    private static function rate(array $deals): array
    {
        $won = count(array_filter($deals, static fn (array $r): bool => $r['status'] === 'won'));
        $lost = count($deals) - $won;
        $money = [];
        foreach ($deals as $r) {
            $c = (string) $r['currency'];
            $money[$c] ??= ['currency' => $c, 'won_minor' => 0, 'lost_minor' => 0];
            $money[$c][$r['status'] === 'won' ? 'won_minor' : 'lost_minor'] += (int) $r['value_minor'];
        }
        ksort($money);

        return [
            'won' => $won,
            'lost' => $lost,
            'rate' => $won + $lost === 0 ? null : round($won / ($won + $lost), 4),
            'money' => array_values(array_map(static fn (array $m): array => $m + [
                'rate' => $m['won_minor'] + $m['lost_minor'] === 0 ? null : round($m['won_minor'] / ($m['won_minor'] + $m['lost_minor']), 4),
            ], $money)),
        ];
    }

    /** @return array{0: string, 1: array<string, int>} */
    private static function owner(string $alias, ?int $owner): array
    {
        return $owner === null ? ['', []] : [" AND {$alias}.owner_profile_id = :owner", [':owner' => $owner]];
    }

    /** @return array{0: string, 1: array<string, int>} */
    private static function pipeline(string $alias, ?int $pipelineId): array
    {
        return $pipelineId === null ? ['', []] : [" AND {$alias}.pipeline_id = :pipeline", [':pipeline' => $pipelineId]];
    }

    /** @return array<string, string>|string */
    private static function names(mixed $names, string $fallback): array|string
    {
        $decoded = is_string($names) ? json_decode($names, true) : $names;

        return is_array($decoded) && $decoded !== [] ? array_map('strval', $decoded) : $fallback;
    }

    /** @param list<float> $values */
    private static function average(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / count($values), 1);
    }

    /** @param list<float> $values */
    private static function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return round($n % 2 === 1 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2, 1);
    }

    private static function divide(int $a, int $b): int
    {
        return (int) round($a / $b, 0, PHP_ROUND_HALF_UP);
    }

    private static function at(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
