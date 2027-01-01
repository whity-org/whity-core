<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty;

use DateTimeImmutable;
use DateTimeZone;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\InvalidReportQueryException;
use Whity\Core\Report\QueryableReportSource;
use Whity\Core\Report\ReportColumn;
use Whity\Core\Report\ReportSourceInterface;
use Whity\Core\Report\TitledReportSource;

/**
 * How loyalty is doing (WHIT-1524, design section 45 §12, MK.30): by programme,
 * by day, by branch and by staff member, the rewards, who joined, and what
 * expires next.
 *
 * Read from the ledger. An entry that was undone, and the entry that undid it,
 * count nowhere, as if they never were. A day is the workspace's own, so its
 * ends are worked out here and the statements compare times only.
 *
 * These count stamps, points and rewards. What a customer spent is not kept, so
 * there is no sales figure. Staff are listed by name and never ranked.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 *
 * @i18n-keys admin
 *   report.loyalty.programs = Loyalty by programme
 *   report.loyalty.days = Loyalty by day
 *   report.loyalty.branches = Loyalty by branch
 *   report.loyalty.staff = Loyalty by staff member
 *   report.loyalty.rewards = Loyalty rewards
 *   report.loyalty.customers = Customers who joined
 *   report.loyalty.expiring = Stamps and points that expire
 *   report.loyalty.day = Day
 *   report.loyalty.programme = Programme
 *   report.loyalty.branch = Branch
 *   report.loyalty.noBranch = No branch
 *   report.loyalty.person = Staff member
 *   report.loyalty.noPerson = Another system, or someone removed
 *   report.loyalty.reward = Reward
 *   report.loyalty.cost = Costs
 *   report.loyalty.customer = Customer
 *   report.loyalty.mobile = Mobile
 *   report.loyalty.joined = Joined
 *   report.loyalty.served = Customers
 *   report.loyalty.returned = Came back
 *   report.loyalty.given = Given
 *   report.loyalty.handedOver = Rewards
 *   report.loyalty.used = Used
 *   report.loyalty.expired = Expired
 *   report.loyalty.times = Times collected
 *   report.loyalty.hasNow = Has now
 *   report.loyalty.lastTime = Last time
 *   report.loyalty.lastDay = Last day
 *   report.loyalty.expires = Expires
 *
 * @phpstan-type Row array<string, mixed>
 */
final class LoyaltyReportSource implements QueryableReportSource, TitledReportSource
{
    public const PROGRAMS = 'loyalty_programs';
    public const DAYS = 'loyalty_days';
    public const BRANCHES = 'loyalty_branches';
    public const STAFF = 'loyalty_staff';
    public const REWARDS = 'loyalty_rewards';
    public const CUSTOMERS = 'loyalty_customers';
    public const EXPIRING = 'loyalty_expiring';
    public const ALL = [self::PROGRAMS, self::DAYS, self::BRANCHES, self::STAFF, self::REWARDS, self::CUSTOMERS, self::EXPIRING];

    private const MOST_DAYS = 366;

    /** @var list<Row>|null a grouped report is small: worked out once, then cut and counted */
    private ?array $grouped = null;

    /** The first and last day it covers, once it ran. */
    private ?string $dates = null;

    /**
     * @param self::PROGRAMS|self::DAYS|self::BRANCHES|self::STAFF|self::REWARDS|self::CUSTOMERS|self::EXPIRING $report
     * @param \Closure(int): string $zone the workspace's time zone
     * @param (\Closure(): DateTimeImmutable)|null $clock in UTC
     */
    public function __construct(
        private readonly string $report,
        private readonly InventoryDb $db,
        private readonly ServerLabels $labels,
        private readonly \Closure $zone,
        private readonly ?\Closure $clock = null,
        private readonly ?string $from = null,
        private readonly ?string $to = null,
        private readonly string $language = 'en',
    ) {
    }

    public function key(): string
    {
        return $this->report;
    }

    public function requiredPermission(): string
    {
        return $this->report === self::STAFF ? CorePermissions::LOYALTY_MANAGE : CorePermissions::LOYALTY_READ;
    }

    public function queryKeys(): array
    {
        return ['from', 'to'];
    }

    public function withQuery(array $query, string $language): ReportSourceInterface
    {
        $day = static function (string $field) use ($query): ?string {
            $value = $query[$field] ?? '';
            if ($value === '') {
                return null;
            }
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            return $parsed !== false && $parsed->format('Y-m-d') === $value ? $value : throw new InvalidReportQueryException($field . ' is a date written YYYY-MM-DD', $field, 'date_wrong');
        };

        return new self($this->report, $this->db, $this->labels, $this->zone, $this->clock, $day('from'), $day('to'), $language);
    }

    public function label(string $language): string
    {
        return match ($this->report) {
            self::PROGRAMS => $this->t('programs', 'Loyalty by programme'),
            self::DAYS => $this->t('days', 'Loyalty by day'),
            self::BRANCHES => $this->t('branches', 'Loyalty by branch'),
            self::STAFF => $this->t('staff', 'Loyalty by staff member'),
            self::REWARDS => $this->t('rewards', 'Loyalty rewards'),
            self::CUSTOMERS => $this->t('customers', 'Customers who joined'),
            self::EXPIRING => $this->t('expiring', 'Stamps and points that expire'),
        };
    }

    public function title(string $language): string
    {
        return $this->label($language) . ($this->dates === null ? '' : ', ' . $this->dates);
    }

    public function columns(string $language): array
    {
        $programme = ReportColumn::text('programme', $this->t('programme', 'Programme'));
        $served = ReportColumn::number('served', $this->t('served', 'Customers'));
        $given = ReportColumn::number('given', $this->t('given', 'Given'));
        $rewards = ReportColumn::number('rewards', $this->t('handedOver', 'Rewards'));
        $used = ReportColumn::number('used', $this->t('used', 'Used'));
        $customer = [ReportColumn::text('customer', $this->t('customer', 'Customer')), ReportColumn::text('mobile', $this->t('mobile', 'Mobile')), $programme];
        $hasNow = ReportColumn::number('has_now', $this->t('hasNow', 'Has now'));
        $all = [
            $programme,
            ReportColumn::number('joined', $this->t('joined', 'Joined')),
            $served,
            ReportColumn::number('returned', $this->t('returned', 'Came back')),
            $given,
            $rewards,
            $used,
            ReportColumn::number('expired', $this->t('expired', 'Expired')),
        ];

        return match ($this->report) {
            self::PROGRAMS => $all,
            self::DAYS => [ReportColumn::date('day', $this->t('day', 'Day')), ...$all],
            self::BRANCHES => [ReportColumn::text('branch', $this->t('branch', 'Branch')), $programme, $served, $given, $rewards, $used],
            self::STAFF => [ReportColumn::text('person', $this->t('person', 'Staff member')), $programme, $served, $given, $rewards, $used],
            self::REWARDS => [
                ReportColumn::text('reward', $this->t('reward', 'Reward')),
                $programme,
                ReportColumn::number('cost', $this->t('cost', 'Costs')),
                $rewards,
                $used,
                ReportColumn::date('last_time', $this->t('lastTime', 'Last time')),
            ],
            self::CUSTOMERS => [
                ...$customer,
                ReportColumn::date('joined_on', $this->t('joined', 'Joined')),
                ReportColumn::number('times', $this->t('times', 'Times collected')),
                $rewards,
                $hasNow,
                ReportColumn::date('last_time', $this->t('lastTime', 'Last time')),
            ],
            self::EXPIRING => [...$customer, ReportColumn::date('last_day', $this->t('lastDay', 'Last day')), ReportColumn::number('expires', $this->t('expires', 'Expires')), $hasNow],
        };
    }

    public function rows(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu, int $limit): array
    {
        $zone = $this->zoneOf($tenantId);
        [$from, $to] = $this->between($zone);

        return match ($this->report) {
            self::CUSTOMERS => $this->customers($tenantId, $zone, $from, $to, $limit),
            self::EXPIRING => $this->expiring($tenantId, $zone, $from, $to, $limit),
            default => array_slice($this->grouped($tenantId, $zone, $from, $to), 0, $limit),
        };
    }

    public function total(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu): int
    {
        $zone = $this->zoneOf($tenantId);
        [$from, $to] = $this->between($zone);

        return match ($this->report) {
            self::CUSTOMERS => (int) ($this->db->one(
                'SELECT COUNT(*) AS n FROM loy_accounts a WHERE a.tenant_id = :tenant_id AND a.created_at >= :from AND a.created_at < :to',
                [':tenant_id' => $tenantId, ':from' => self::utc($from), ':to' => self::utc($to)]
            )['n'] ?? 0),
            self::EXPIRING => (int) ($this->db->one(
                'SELECT COUNT(*) AS n FROM loy_accounts a WHERE a.tenant_id = :tenant_id AND a.next_expires_at > :from AND a.next_expires_at <= :to',
                [':tenant_id' => $tenantId, ':from' => self::utc(max($from, $this->now())), ':to' => self::utc($to)]
            )['n'] ?? 0),
            default => count($this->grouped($tenantId, $zone, $from, $to)),
        };
    }

    // ── the reports ──────────────────────────────────────────────────────

    /** @return list<Row> */
    private function grouped(int $tenantId, DateTimeZone $zone, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->grouped ??= match ($this->report) {
            self::PROGRAMS => $this->activity($tenantId, $from, $to),
            self::DAYS => $this->days($tenantId, $from, $to),
            self::BRANCHES => $this->branches($tenantId, $from, $to),
            self::STAFF => $this->staff($tenantId, $from, $to),
            default => $this->rewards($tenantId, $zone, $from, $to),
        };
    }

    /** @return list<Row> the latest day first; a day when nothing happened has no row */
    private function days(int $tenantId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $rows = [];
        for ($day = $to->modify('-1 day'); $day >= $from; $day = $day->modify('-1 day')) {
            foreach ($this->activity($tenantId, $day, $day->modify('+1 day')) as $row) {
                $rows[] = ['day' => $day->format('Y-m-d')] + $row;
            }
        }

        return $rows;
    }

    /**
     * Each programme between two times. `returned` is who was there and had
     * collected or used something before it began.
     *
     * @return list<Row>
     */
    private function activity(int $tenantId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $bounds = [':tenant_id' => $tenantId, ':from' => self::utc($from), ':to' => self::utc($to)];
        $rows = [];
        foreach ($this->db->all(
            "SELECT p.id, p.names,
                    SUM(CASE WHEN e.kind = 'earn' THEN e.points ELSE 0 END) AS given,
                    SUM(CASE WHEN e.kind = 'redeem' THEN 1 ELSE 0 END) AS rewards,
                    SUM(CASE WHEN e.kind = 'redeem' THEN -e.points ELSE 0 END) AS used,
                    SUM(CASE WHEN e.kind = 'expire' THEN -e.points ELSE 0 END) AS expired,
                    COUNT(DISTINCT CASE WHEN e.kind <> 'expire' THEN e.account_id END) AS served,
                    COUNT(DISTINCT CASE WHEN e.kind <> 'expire' AND EXISTS (
                        SELECT 1 FROM loy_entries b
                         WHERE b.tenant_id = e.tenant_id AND b.account_id = e.account_id AND b.kind IN ('earn', 'redeem') AND b.created_at < :since
                           AND NOT EXISTS (SELECT 1 FROM loy_entries u WHERE u.tenant_id = b.tenant_id AND u.reverses_entry_id = b.id)
                    ) THEN e.account_id END) AS returned
               FROM loy_entries e
               JOIN loy_accounts a ON a.tenant_id = e.tenant_id AND a.id = e.account_id
               JOIN loy_programs p ON p.tenant_id = a.tenant_id AND p.id = a.program_id
              WHERE e.tenant_id = :tenant_id AND e.created_at >= :from AND e.created_at < :to AND e.kind IN ('earn', 'redeem', 'expire')
                AND NOT EXISTS (SELECT 1 FROM loy_entries r WHERE r.tenant_id = e.tenant_id AND r.reverses_entry_id = e.id)
              GROUP BY p.id, p.names",
            $bounds + [':since' => self::utc($from)]
        ) as $r) {
            $rows[(int) $r['id']] = [
                'programme' => $this->name($r['names']), 'joined' => 0, 'served' => (int) $r['served'], 'returned' => (int) $r['returned'],
                'given' => (int) $r['given'], 'rewards' => (int) $r['rewards'], 'used' => (int) $r['used'], 'expired' => (int) $r['expired'],
            ];
        }
        foreach ($this->db->all(
            'SELECT p.id, p.names, COUNT(*) AS joined
               FROM loy_accounts a JOIN loy_programs p ON p.tenant_id = a.tenant_id AND p.id = a.program_id
              WHERE a.tenant_id = :tenant_id AND a.created_at >= :from AND a.created_at < :to
              GROUP BY p.id, p.names',
            $bounds
        ) as $r) {
            $rows[(int) $r['id']] ??= ['programme' => $this->name($r['names']), 'joined' => 0, 'served' => 0, 'returned' => 0, 'given' => 0, 'rewards' => 0, 'used' => 0, 'expired' => 0];
            $rows[(int) $r['id']]['joined'] = (int) $r['joined'];
        }
        ksort($rows);

        return array_values($rows);
    }

    /** @return list<Row> by name, and what has no branch last */
    private function branches(int $tenantId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return array_map(fn (array $r): array => [
            'branch' => $r['name'] === null ? $this->t('noBranch', 'No branch') : (string) $r['name'], 'programme' => $this->name($r['names']),
            'served' => (int) $r['served'], 'given' => (int) $r['given'], 'rewards' => (int) $r['rewards'], 'used' => (int) $r['used'],
        ], $this->db->all(
            "SELECT o.id AS ou_id, o.name, p.id, p.names,
                    COUNT(DISTINCT e.account_id) AS served,
                    SUM(CASE WHEN e.kind = 'earn' THEN e.points ELSE 0 END) AS given,
                    SUM(CASE WHEN e.kind = 'redeem' THEN 1 ELSE 0 END) AS rewards,
                    SUM(CASE WHEN e.kind = 'redeem' THEN -e.points ELSE 0 END) AS used
               FROM loy_entries e
               JOIN loy_accounts a ON a.tenant_id = e.tenant_id AND a.id = e.account_id
               JOIN loy_programs p ON p.tenant_id = a.tenant_id AND p.id = a.program_id
               LEFT JOIN organizational_units o ON o.tenant_id = e.tenant_id AND o.id = e.ou_id
              WHERE e.tenant_id = :tenant_id AND e.created_at >= :from AND e.created_at < :to AND e.kind IN ('earn', 'redeem')
                AND NOT EXISTS (SELECT 1 FROM loy_entries r WHERE r.tenant_id = e.tenant_id AND r.reverses_entry_id = e.id)
              GROUP BY o.id, o.name, p.id, p.names
              ORDER BY CASE WHEN o.id IS NULL THEN 1 ELSE 0 END, o.name, o.id, p.id",
            [':tenant_id' => $tenantId, ':from' => self::utc($from), ':to' => self::utc($to)]
        ));
    }

    /** @return list<Row> by name, so nobody is ranked */
    private function staff(int $tenantId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return array_map(fn (array $r): array => [
            'person' => $r['display_name'] === null ? $this->t('noPerson', 'Another system, or someone removed') : (string) $r['display_name'], 'programme' => $this->name($r['names']),
            'served' => (int) $r['served'], 'given' => (int) $r['given'], 'rewards' => (int) $r['rewards'], 'used' => (int) $r['used'],
        ], $this->db->all(
            "SELECT w.id AS profile_id, w.display_name, p.id, p.names,
                    COUNT(DISTINCT e.account_id) AS served,
                    SUM(CASE WHEN e.kind = 'earn' THEN e.points ELSE 0 END) AS given,
                    SUM(CASE WHEN e.kind = 'redeem' THEN 1 ELSE 0 END) AS rewards,
                    SUM(CASE WHEN e.kind = 'redeem' THEN -e.points ELSE 0 END) AS used
               FROM loy_entries e
               JOIN loy_accounts a ON a.tenant_id = e.tenant_id AND a.id = e.account_id
               JOIN loy_programs p ON p.tenant_id = a.tenant_id AND p.id = a.program_id
               LEFT JOIN profiles w ON w.id = e.created_by_profile_id
              WHERE e.tenant_id = :tenant_id AND e.created_at >= :from AND e.created_at < :to AND e.kind IN ('earn', 'redeem')
                AND NOT EXISTS (SELECT 1 FROM loy_entries r WHERE r.tenant_id = e.tenant_id AND r.reverses_entry_id = e.id)
              GROUP BY w.id, w.display_name, p.id, p.names
              ORDER BY CASE WHEN w.id IS NULL THEN 1 ELSE 0 END, w.display_name, w.id, p.id",
            [':tenant_id' => $tenantId, ':from' => self::utc($from), ':to' => self::utc($to)]
        ));
    }

    /** @return list<Row> what is given now, also when nobody took it, and what was given then */
    private function rewards(int $tenantId, DateTimeZone $zone, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return array_map(fn (array $r): array => [
            'reward' => $this->name($r['reward_names']), 'programme' => $this->name($r['names']), 'cost' => (int) $r['cost_points'],
            'rewards' => (int) $r['rewards'], 'used' => (int) $r['used'], 'last_time' => self::day($r['last_time'], $zone),
        ], $this->db->all(
            "SELECT w.id, w.names AS reward_names, w.cost_points, w.archived_at, p.id AS program_id, p.names,
                    COUNT(e.id) AS rewards, COALESCE(SUM(-e.points), 0) AS used, MAX(e.created_at) AS last_time
               FROM loy_rewards w
               JOIN loy_programs p ON p.tenant_id = w.tenant_id AND p.id = w.program_id
               LEFT JOIN loy_entries e ON e.tenant_id = w.tenant_id AND e.reward_id = w.id AND e.kind = 'redeem' AND e.created_at >= :from AND e.created_at < :to
                AND NOT EXISTS (SELECT 1 FROM loy_entries r WHERE r.tenant_id = e.tenant_id AND r.reverses_entry_id = e.id)
              WHERE w.tenant_id = :tenant_id
              GROUP BY w.id, w.names, w.cost_points, w.archived_at, p.id, p.names
             HAVING w.archived_at IS NULL OR COUNT(e.id) > 0
              ORDER BY p.id, w.cost_points, w.id",
            [':tenant_id' => $tenantId, ':from' => self::utc($from), ':to' => self::utc($to)]
        ));
    }

    /** @return list<Row> who joined between two times, the latest first, and everything since */
    private function customers(int $tenantId, DateTimeZone $zone, DateTimeImmutable $from, DateTimeImmutable $to, int $limit): array
    {
        return array_map(fn (array $r): array => [
            'customer' => (string) $r['name'], 'mobile' => (string) $r['mobile'], 'programme' => $this->name($r['names']), 'joined_on' => self::day($r['created_at'], $zone),
            'times' => (int) $r['times'], 'rewards' => (int) $r['rewards'], 'has_now' => (int) $r['has_now'], 'last_time' => self::day($r['last_entry_at'], $zone),
        ], $this->db->all(
            "SELECT a.created_at, a.last_entry_at, c.name, c.mobile, p.names,
                    a.balance - CASE WHEN a.next_expires_at <= :now THEN a.next_expires ELSE 0 END AS has_now,
                    (SELECT COUNT(*) FROM loy_entries e WHERE e.tenant_id = a.tenant_id AND e.account_id = a.id AND e.kind = 'earn'
                        AND NOT EXISTS (SELECT 1 FROM loy_entries r WHERE r.tenant_id = e.tenant_id AND r.reverses_entry_id = e.id)) AS times,
                    (SELECT COUNT(*) FROM loy_entries e WHERE e.tenant_id = a.tenant_id AND e.account_id = a.id AND e.kind = 'redeem'
                        AND NOT EXISTS (SELECT 1 FROM loy_entries r WHERE r.tenant_id = e.tenant_id AND r.reverses_entry_id = e.id)) AS rewards
               FROM loy_accounts a
               JOIN contacts c ON c.tenant_id = a.tenant_id AND c.id = a.contact_id
               JOIN loy_programs p ON p.tenant_id = a.tenant_id AND p.id = a.program_id
              WHERE a.tenant_id = :tenant_id AND a.created_at >= :from AND a.created_at < :to
              ORDER BY a.created_at DESC, a.id DESC LIMIT :limit",
            [':tenant_id' => $tenantId, ':now' => self::utc($this->now()), ':from' => self::utc($from), ':to' => self::utc($to), ':limit' => $limit]
        ));
    }

    /** @return list<Row> what each customer loses next, the soonest first */
    private function expiring(int $tenantId, DateTimeZone $zone, DateTimeImmutable $from, DateTimeImmutable $to, int $limit): array
    {
        return array_map(fn (array $r): array => [
            'customer' => (string) $r['name'], 'mobile' => (string) $r['mobile'], 'programme' => $this->name($r['names']),
            'last_day' => self::instant((string) $r['next_expires_at'])->modify('-1 second')->setTimezone($zone)->format('Y-m-d'),
            'expires' => (int) $r['next_expires'], 'has_now' => (int) $r['balance'],
        ], $this->db->all(
            'SELECT a.next_expires_at, a.next_expires, a.balance, c.name, c.mobile, p.names
               FROM loy_accounts a
               JOIN contacts c ON c.tenant_id = a.tenant_id AND c.id = a.contact_id
               JOIN loy_programs p ON p.tenant_id = a.tenant_id AND p.id = a.program_id
              WHERE a.tenant_id = :tenant_id AND a.next_expires_at > :from AND a.next_expires_at <= :to
              ORDER BY a.next_expires_at, c.name, a.id LIMIT :limit',
            [':tenant_id' => $tenantId, ':from' => self::utc(max($from, $this->now())), ':to' => self::utc($to), ':limit' => $limit]
        ));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * The start of the first day and the end of the last, where the workspace
     * is. Left out: this month until today, and for what expires the next 30 days.
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
     */
    private function between(DateTimeZone $zone): array
    {
        $today = $this->now()->setTimezone($zone)->setTime(0, 0);
        $ahead = $this->report === self::EXPIRING;
        $to = $this->to === null ? $today : new DateTimeImmutable($this->to, $zone);
        if ($this->to === null && $ahead) {
            $to = ($this->from === null ? $today : new DateTimeImmutable($this->from, $zone))->modify('+30 days');
        }
        $from = $this->from !== null ? new DateTimeImmutable($this->from, $zone) : ($ahead ? min($today, $to) : $to->modify('first day of this month'));
        if ($from > $to) {
            throw new InvalidReportQueryException('from is on or before to', 'from', 'dates_order');
        }
        if ($from->diff($to)->days >= self::MOST_DAYS) {
            throw new InvalidReportQueryException('Choose at most a year', 'from', 'dates_long');
        }

        $this->dates = $from->format('Y-m-d') . ' – ' . $to->format('Y-m-d');

        return [$from, $to->modify('+1 day')];
    }

    private function zoneOf(int $tenantId): DateTimeZone
    {
        try {
            return new DateTimeZone(($this->zone)($tenantId));
        } catch (\Exception) {
            return new DateTimeZone('UTC');
        }
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock === null ? new DateTimeImmutable('now', new DateTimeZone('UTC')) : ($this->clock)();
    }

    private static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function instant(string $kept): DateTimeImmutable
    {
        return new DateTimeImmutable($kept, new DateTimeZone('UTC'));
    }

    private static function day(mixed $kept, DateTimeZone $zone): ?string
    {
        return $kept === null ? null : self::instant((string) $kept)->setTimezone($zone)->format('Y-m-d');
    }

    private function name(mixed $names): string
    {
        return LocalizedText::resolve(LocalizedText::decode($names), $this->language);
    }

    private function t(string $key, string $english): string
    {
        return $this->labels->label('admin', 'report.loyalty.' . $key, $english);
    }
}
