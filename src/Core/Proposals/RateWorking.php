<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Money\Currency;

/**
 * Works out what an hour must cost (WHIT-1484, design section 44 §7, register
 * PQ.11, PQ.12):
 *
 *     cost per hour = costs in the period ÷ billable hours in the period
 *     rate          = cost per hour ÷ (1 − margin), rounded up to the step
 *
 * - COSTS are the books' posted running costs, as the profit and loss shows
 *   them, so a closed year's closing entry does not empty them. Cost of sales
 *   starts unticked: goods are priced on their own. A person ticks and unticks
 *   accounts, and the choice is kept on the catalog.
 * - BILLABLE HOURS are what people logged. Under 100 hours it says so, and a
 *   person may type a capacity estimate instead. It is never guessed.
 * - THE PERIOD is whole months that have ended, six by default.
 *
 * It shows salary totals, so callers check `proposals:rates` and
 * `accounting:read`. It reads only, apart from {@see saveSetup()}.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class RateWorking
{
    public const FEW_MINUTES = 6000;
    private const DEFAULT_MONTHS = 6;
    private const MAX_MONTHS = 24;

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    /**
     * @param \Closure(int, string, string): array<string, mixed> $profitAndLoss workspace, first and last day: the whole company's FinancialReports::profitAndLoss
     * @param (\Closure(): \DateTimeImmutable)|null $now UTC now
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly \Closure $profitAndLoss,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * How a catalog's rate is worked out: `margin_bp` (null until a person
     * types it), `step_minor` and the `accounts` chosen by hand.
     *
     * @return array{margin_bp: ?int, step_minor: int, accounts: array<int, bool>}
     */
    public function setup(int $tenantId, int $catalogId): array
    {
        $row = $this->catalog($tenantId, $catalogId);
        $accounts = [];
        $stored = is_string($row['rate_accounts']) ? json_decode($row['rate_accounts'], true) : null;
        foreach (is_array($stored) ? $stored : [] as $id => $on) {
            $accounts[(int) $id] = $on === true;
        }

        return [
            'margin_bp' => InventoryDb::int($row['rate_margin_bp']),
            // Half a unit until a person says otherwise: 0.500 JOD, 0.50 USD.
            'step_minor' => InventoryDb::int($row['rate_step_minor']) ?? max(1, intdiv(Currency::minorUnitsPerMajor((string) $row['currency']), 2)),
            'accounts' => $accounts,
        ];
    }

    /**
     * @param array<string, mixed> $data `margin_bp`, `step_minor`, `accounts` ({"<account id>": true|false})
     * @return array{margin_bp: ?int, step_minor: int, accounts: array<int, bool>}
     */
    public function saveSetup(int $tenantId, int $catalogId, array $data): array
    {
        $setup = $this->setup($tenantId, $catalogId);
        if (array_key_exists('margin_bp', $data)) {
            $setup['margin_bp'] = self::whole($data['margin_bp'], 'margin_bp', 0, 9500, 'The margin is between 0% and 95%', 'margin_range');
        }
        if (array_key_exists('step_minor', $data)) {
            $setup['step_minor'] = self::whole($data['step_minor'], 'step_minor', 1, 100000000, 'The step to round up to is more than 0', 'amount_wrong');
        }
        if (array_key_exists('accounts', $data)) {
            if (!is_array($data['accounts'])) {
                throw ProposalsRejectedException::field('accounts', 'accounts is an object of account ids, each true or false', code: 'cost_accounts');
            }
            $known = array_map(static fn (array $r): int => (int) $r['id'], $this->db->all(
                "SELECT id FROM acc_accounts WHERE tenant_id = :tenant_id AND type = 'expense'",
                [':tenant_id' => $tenantId]
            ));
            foreach ($data['accounts'] as $id => $on) {
                if (!in_array((int) $id, $known, true) || !is_bool($on)) {
                    throw ProposalsRejectedException::field('accounts', 'Only the cost accounts of this workspace can be ticked or unticked', code: 'cost_accounts');
                }
                $setup['accounts'][(int) $id] = $on;
            }
        }
        $this->db->run(
            'UPDATE prop_catalogs SET rate_margin_bp = :margin, rate_step_minor = :step, rate_accounts = :accounts WHERE tenant_id = :tenant_id AND id = :id',
            [
                ':margin' => $setup['margin_bp'], ':step' => $setup['step_minor'],
                ':accounts' => $setup['accounts'] === [] ? null : json_encode($setup['accounts'], JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
                ':tenant_id' => $tenantId, ':id' => $catalogId,
            ]
        );

        return $setup;
    }

    /**
     * The rate, line by line. `rate_minor` is null while `problems` names why
     * it can't be worked out: `other_currency` (the books are in another one),
     * `no_costs`, `no_hours` or `no_margin`. `few_hours` is a warning.
     *
     * @param array<string, mixed> $query `from` and `to` as YYYY-MM; `estimate` with `people`, `hours_a_week`, `weeks`, `billable_share_bp`
     * @return array<string, mixed>
     */
    public function work(int $tenantId, int $catalogId, array $query = []): array
    {
        $currency = (string) $this->catalog($tenantId, $catalogId)['currency'];
        $setup = $this->setup($tenantId, $catalogId);
        [$from, $to] = $this->period($query['from'] ?? null, $query['to'] ?? null);
        $books = ($this->profitAndLoss)($tenantId, $from, $to);
        $accounts = [];
        $costs = 0;
        foreach ($books['sections'] as $section) {
            if (!in_array($section['key'], ['running_costs', 'cost_of_sales'], true)) {
                continue;
            }
            foreach ($section['rows'] as $row) {
                $included = $setup['accounts'][(int) $row['account_id']] ?? $section['key'] === 'running_costs';
                $costs += $included ? (int) $row['amount_minor'] : 0;
                $accounts[] = [
                    'account_id' => (int) $row['account_id'], 'code' => (string) $row['code'], 'name' => (string) $row['name'], 'names' => $row['names'],
                    'kind' => $section['key'], 'amount_minor' => (int) $row['amount_minor'], 'included' => $included,
                ];
            }
        }
        $people = $this->people($tenantId, $from, $to);
        $logged = array_sum(array_column($people, 'billable_minutes'));
        $estimate = self::estimate($query['estimate'] ?? null);
        $minutes = $estimate === null ? $logged : $estimate['minutes'];

        $problems = [];
        if ((string) $books['currency'] !== $currency) {
            $problems[] = 'other_currency';
        } elseif ($costs <= 0) {
            $problems[] = 'no_costs';
        }
        if ($minutes <= 0) {
            $problems[] = 'no_hours';
        }
        if ($setup['margin_bp'] === null) {
            $problems[] = 'no_margin';
        }
        $known = $costs > 0 && $minutes > 0 && !in_array('other_currency', $problems, true);

        return [
            'catalog_id' => $catalogId, 'currency' => $currency, 'books_currency' => (string) $books['currency'],
            'period_from' => $from, 'period_to' => $to,
            'accounts' => $accounts, 'costs_minor' => $costs,
            'people' => $people, 'logged_minutes' => $logged, 'few_hours' => $estimate === null && $logged < self::FEW_MINUTES,
            'estimate' => $estimate, 'billable_minutes' => $minutes,
            'margin_bp' => $setup['margin_bp'], 'markup_bp' => $setup['margin_bp'] === null ? null : self::markup($setup['margin_bp']),
            'step_minor' => $setup['step_minor'],
            'cost_per_hour_minor' => $known ? intdiv($costs * 60 + intdiv($minutes, 2), $minutes) : null,
            'before_rounding_minor' => $known && $setup['margin_bp'] !== null ? self::rate($costs, $minutes, $setup['margin_bp'], 1) : null,
            'rate_minor' => $problems === [] ? self::rate($costs, $minutes, (int) $setup['margin_bp'], $setup['step_minor']) : null,
            'problems' => $problems,
        ];
    }

    /** Exact until the end, then up to the next step, so rounding never eats the margin. */
    public static function rate(int $costsMinor, int $minutes, int $marginBp, int $stepMinor): int
    {
        $above = $costsMinor * 60 * 10000;
        $below = $minutes * (10000 - $marginBp) * $stepMinor;

        return (intdiv($above, $below) + ($above % $below === 0 ? 0 : 1)) * $stepMinor;
    }

    /** A margin as a share of the cost: 40% margin is 66.67% on cost. */
    public static function markup(int $marginBp): int
    {
        return (int) round($marginBp * 10000 / (10000 - $marginBp));
    }

    /** @return list<array{profile_id: int, name: ?string, billable_minutes: int}> */
    private function people(int $tenantId, string $from, string $to): array
    {
        return array_map(static fn (array $r): array => [
            'profile_id' => (int) $r['profile_id'], 'name' => is_string($r['name']) ? $r['name'] : null, 'billable_minutes' => (int) $r['minutes'],
        ], $this->db->all(
            'SELECT e.profile_id, p.display_name AS name, SUM(e.minutes) AS minutes
               FROM time_entries e LEFT JOIN profiles p ON p.id = e.profile_id
              WHERE e.tenant_id = :tenant_id AND e.billable AND e.work_date >= :from AND e.work_date <= :to
              GROUP BY e.profile_id, p.display_name HAVING SUM(e.minutes) > 0 ORDER BY SUM(e.minutes) DESC, p.display_name',
            [':tenant_id' => $tenantId, ':from' => $from, ':to' => $to]
        ));
    }

    /** @return array{0: string, 1: string} the first and last day */
    private function period(mixed $from, mixed $to): array
    {
        $thisMonth = new \DateTimeImmutable(($this->now)()->format('Y-m-01'), new \DateTimeZone('UTC'));
        $end = $to === null || $to === '' ? $thisMonth->modify('-1 month') : self::month($to, 'to');
        $start = $from === null || $from === '' ? $end->modify('-' . (self::DEFAULT_MONTHS - 1) . ' months') : self::month($from, 'from');
        if ($end >= $thisMonth) {
            throw ProposalsRejectedException::field('to', 'Choose months that have ended, so their costs and hours are all in', code: 'months_ended');
        }
        if ($start > $end) {
            throw ProposalsRejectedException::field('from', 'The first month is not after the last one', code: 'months_order');
        }
        if ($start < $end->modify('-' . (self::MAX_MONTHS - 1) . ' months')) {
            throw ProposalsRejectedException::field('from', 'Choose at most ' . self::MAX_MONTHS . ' months', code: 'months_many', more: ['max' => self::MAX_MONTHS]);
        }

        return [$start->format('Y-m-d'), $end->modify('last day of this month')->format('Y-m-d')];
    }

    private static function month(mixed $value, string $field): \DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/', $value) !== 1) {
            throw ProposalsRejectedException::field($field, $field . ' is a month, such as 2026-11', code: 'choose_month');
        }

        return new \DateTimeImmutable($value . '-01', new \DateTimeZone('UTC'));
    }

    /** @return array{people: int, hours_a_week: int, weeks: int, billable_share_bp: int, minutes: int}|null */
    private static function estimate(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw)) {
            throw ProposalsRejectedException::field('estimate', 'The estimate needs the people, hours a week, weeks and billable share', code: 'estimate_missing');
        }
        $people = self::whole($raw['people'] ?? null, 'people', 1, 10000, 'Type how many people work for customers');
        $hours = self::whole($raw['hours_a_week'] ?? null, 'hours_a_week', 1, 100, 'Type the hours each works in a week, 1 to 100');
        $weeks = self::whole($raw['weeks'] ?? null, 'weeks', 1, 110, 'Type the weeks worked in the period, 1 to 110');
        $share = self::whole($raw['billable_share_bp'] ?? null, 'billable_share_bp', 1, 10000, 'Type the share of the time customers pay for, up to 100%', 'share_range');

        return ['people' => $people, 'hours_a_week' => $hours, 'weeks' => $weeks, 'billable_share_bp' => $share, 'minutes' => intdiv($people * $hours * $weeks * 60 * $share, 10000)];
    }

    private static function whole(mixed $value, string $field, int $min, int $max, string $message, string $code = 'number_range'): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw ProposalsRejectedException::field($field, $message, code: $code, more: ['min' => $min, 'max' => $max]);
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private function catalog(int $tenantId, int $catalogId): array
    {
        return $this->db->one(
            'SELECT currency, rate_margin_bp, rate_step_minor, rate_accounts FROM prop_catalogs WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $catalogId]
        ) ?? throw ProposalsRejectedException::notFound('Catalog');
    }
}
