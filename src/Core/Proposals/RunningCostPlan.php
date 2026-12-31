<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

/**
 * What the customer pays the providers in the first 24 months, month by month,
 * and a year after that (WHIT-1486, design section 44 §9.2, PQ.17). Works on
 * the lines {@see Proposals} made from the picked options; no database.
 *
 * - AN INTRODUCTORY PRICE holds for its months, then the renewal price.
 * - BY THE YEAR is paid in full when the year starts, and again on moving to
 *   a larger size in the middle of one: rather too much than too little.
 * - BY USE (for 1,000, for each) grows with the growth a person typed, and
 *   the free quantity comes off every month.
 * - A SIZE (`sizes`, smallest first) is the smallest that holds what the
 *   person expects that month; as it grows, the plan moves to the next one.
 *
 * A line the provider prices, or whose price nobody has filled in, has no
 * months: nothing is guessed.
 */
final class RunningCostPlan
{
    public const MONTHS = 24;
    public const MAX_GROWTH_BP = 3000;
    private const MAX_SIZES = 20;
    /** Far beyond any price, and safely a whole number. */
    private const CEILING = 9.0e15;

    /** What a line has, for proposals sent before there were plans. */
    private const EMPTY = ['tier_group' => null, 'capacity' => null, 'capacity_unit' => '', 'months' => null, 'first_24_minor' => null, 'yearly_after_minor' => null, 'moves' => [], 'too_small' => false];

    private function __construct()
    {
    }

    /**
     * What a person typed: how fast it grows and the sizes they expect.
     *
     * @return array{growth_bp: int, sizes: list<array{unit: string, amount: int}>}
     */
    public static function inputs(mixed $raw): array
    {
        if ($raw === null) {
            return ['growth_bp' => 0, 'sizes' => []];
        }
        if (!is_array($raw)) {
            throw ProposalsRejectedException::field('cost_inputs', 'cost_inputs is {growth_bp, sizes}');
        }
        $growth = $raw['growth_bp'] ?? 0;
        if (!is_int($growth) || $growth < 0 || $growth > self::MAX_GROWTH_BP) {
            throw ProposalsRejectedException::field('cost_inputs', 'Growth is 0 to 30% a month', code: 'growth_range');
        }
        $sizes = $raw['sizes'] ?? [];
        if (!is_array($sizes) || !array_is_list($sizes) || count($sizes) > self::MAX_SIZES) {
            throw ProposalsRejectedException::field('cost_inputs', 'sizes is a list of {unit, amount}');
        }
        $out = [];
        foreach ($sizes as $size) {
            $unit = is_array($size) && is_string($size['unit'] ?? null) ? trim($size['unit']) : '';
            $amount = is_array($size) ? ($size['amount'] ?? null) : null;
            if ($unit === '' || mb_strlen($unit) > 40 || !is_int($amount) || $amount < 1 || $amount > 1000000000) {
                throw ProposalsRejectedException::field('cost_inputs', 'Each size is a whole number from 1 of what the price book counts, such as 500 users', code: 'size_wrong');
            }
            $out[$unit] = ['unit' => $unit, 'amount' => $amount];
        }

        return ['growth_bp' => $growth, 'sizes' => array_values($out)];
    }

    /** @return array{growth_bp: int, sizes: list<array{unit: string, amount: int}>} */
    public static function stored(mixed $json): array
    {
        try {
            return self::inputs(is_string($json) && $json !== '' ? json_decode($json, true) : null);
        } catch (ProposalsRejectedException) {
            return self::inputs(null);
        }
    }

    /**
     * @param list<array<string, mixed>> $lines each with `sizes`: the price book entries to pick from, smallest first (one when it has no sizes)
     * @param array{growth_bp: int, sizes: list<array{unit: string, amount: int}>} $inputs
     * @return list<array<string, mixed>> the lines, each at the size it starts with, with its months
     */
    public static function plan(array $lines, array $inputs): array
    {
        $expected = array_column($inputs['sizes'], 'amount', 'unit');

        return array_map(static fn (array $line): array => self::line($line, $inputs['growth_bp'] / 10000, $expected), $lines);
    }

    /**
     * Lines as they were stored when the proposal went out.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    public static function frozen(array $lines): array
    {
        return array_map(static fn (array $line): array => $line + self::EMPTY, $lines);
    }

    /**
     * The months of every line together, a total for each currency.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array{currency: string, months: list<int>, first_24_minor: int, yearly_after_minor: int, complete: bool}>
     */
    public static function totals(array $lines): array
    {
        $totals = [];
        $complete = true;
        foreach ($lines as $line) {
            if ($line['months'] === null) {
                $complete = false;
                continue;
            }
            $currency = (string) $line['currency'];
            $was = $totals[$currency] ?? ['months' => array_fill(0, self::MONTHS, 0), 'first_24_minor' => 0, 'yearly_after_minor' => 0];
            $months = [];
            foreach ($was['months'] as $i => $minor) {
                $months[] = $minor + (int) ($line['months'][$i] ?? 0);
            }
            $totals[$currency] = [
                'months' => $months, 'first_24_minor' => $was['first_24_minor'] + (int) $line['first_24_minor'],
                'yearly_after_minor' => $was['yearly_after_minor'] + (int) $line['yearly_after_minor'],
            ];
        }
        $out = [];
        foreach ($totals as $currency => $total) {
            $out[] = ['currency' => $currency] + $total + ['complete' => $complete];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $line
     * @param array<array-key, int> $expected what is expected at the start, by what is counted
     * @return array<string, mixed>
     */
    private static function line(array $line, float $growth, array $expected): array
    {
        /** @var non-empty-list<array<string, mixed>> $sizes */
        $sizes = $line['sizes'];
        unset($line['sizes']);
        $quantity = (int) $line['quantity'];
        $need = $sizes[0]['capacity'] === null ? null : ($expected[$sizes[0]['capacity_unit']] ?? null);
        $first = $current = $need === null ? $sizes[0] : self::fitting($sizes, $need)[0];
        $used = [$first];
        $months = [];
        $moves = [];
        $tooSmall = false;
        // The month the running year (or the one payment) is paid from.
        $paidFrom = 1;
        for ($month = 1; $month <= self::MONTHS; $month++) {
            $factor = (1 + $growth) ** ($month - 1);
            if ($need !== null) {
                [$size, $fits] = self::fitting($sizes, self::up($need * $factor));
                $tooSmall = $tooSmall || !$fits;
                if ($size['id'] !== $current['id']) {
                    $moves[] = ['month' => $month, 'price_entry_id' => $size['id'], 'items' => $size['items'], 'capacity' => $size['capacity']];
                    $current = $size;
                    $used[] = $size;
                    $paidFrom = $month;
                }
            }
            $due = match ($current['unit']) {
                'year' => ($month - $paidFrom) % 12 === 0,
                'once' => $month === $paidFrom,
                default => true,
            };
            $months[] = $due ? self::price($current, $quantity, $factor, $month) : 0;
        }
        $priced = !$line['provider_quoted'] && array_filter($used, static fn (array $s): bool => $s['price_minor'] === null) === [];
        $after = $current['unit'] === 'once' ? 0 : self::price($current, $quantity, (1 + $growth) ** (self::MONTHS - 1), PHP_INT_MAX) * ($current['unit'] === 'year' ? 1 : 12);

        return array_merge($line, array_intersect_key($first, [
            'items' => 1, 'unit' => 1, 'price_minor' => 1, 'currency' => 1, 'free_quantity' => 1, 'free_unit' => 1, 'intro_months' => 1, 'renewal_price_minor' => 1,
            'source_url' => 1, 'checked_on' => 1, 'tier_group' => 1, 'capacity' => 1, 'capacity_unit' => 1,
        ]), [
            'price_entry_id' => $first['id'],
            // Every size it goes through needs a price, and a fresh one.
            'missing_price' => array_filter($used, static fn (array $s): bool => $s['missing_price']) !== [],
            'stale' => array_filter($used, static fn (array $s): bool => $s['stale'] && !$s['missing_price']) !== [],
            'months' => $priced ? $months : null, 'first_24_minor' => $priced ? array_sum($months) : null, 'yearly_after_minor' => $priced ? $after : null,
            'moves' => $moves, 'too_small' => $tooSmall,
        ]);
    }

    /**
     * The smallest that holds it, or the largest there is.
     *
     * @param non-empty-list<array<string, mixed>> $sizes
     * @return array{0: array<string, mixed>, 1: bool}
     */
    private static function fitting(array $sizes, int $need): array
    {
        foreach ($sizes as $size) {
            if ($size['capacity'] !== null && $size['capacity'] >= $need) {
                return [$size, true];
            }
        }

        return [$sizes[count($sizes) - 1], false];
    }

    /** @param array<string, mixed> $size */
    private static function price(array $size, int $quantity, float $factor, int $month): int
    {
        $price = (int) $size['price_minor'];
        $intro = $size['intro_months'] ?? ($size['unit'] === 'year' ? 12 : null);
        if ($size['renewal_price_minor'] !== null && $intro !== null && $month > $intro) {
            $price = (int) $size['renewal_price_minor'];
        }
        if (!in_array($size['unit'], ['per_1000', 'per_unit'], true)) {
            return self::up((float) $price * $quantity);
        }
        $each = $size['unit'] === 'per_1000' ? 1000 : 1;
        $paid = max(0, self::up($quantity * $each * $factor) - (int) $size['free_quantity']);

        return self::up((float) $price * $paid / $each);
    }

    /** Rounded up to a whole number, past what floats leave behind. */
    private static function up(float $value): int
    {
        return (int) ceil(round(min($value, self::CEILING), 4));
    }
}
