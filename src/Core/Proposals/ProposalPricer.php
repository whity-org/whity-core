<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Sales\Quotes;

/**
 * What a proposal costs (WHIT-1479, design section 44 §5.3, register
 * PQ.5-PQ.8). One calculation, used for a draft on every change, for the
 * printed proposal and for the quotes it is sent as. Pure: no database.
 *
 * For each item, in catalog order:
 * 1. LIST: minutes ÷ 60 × the rate, rounded to the catalog's step (nearest,
 *    ties up), or the option's fixed price.
 * 2. SHARED WORK: among items with the same feature, the first pays its list
 *    price and each other one the catalog's share of its own.
 * 3. CREDIT: the best unused earlier work with the same feature that this
 *    customer paid for, up to the catalog's cap on the item's own price. A
 *    source is used once, an item gets one source.
 *
 * Each CONTRACT (a phase) then adds its yearly care, and tax on the two
 * together, the way its quote does, so the proposal's total is always the sum
 * of its quotes.
 */
final class ProposalPricer
{
    /**
     * @param array{round_to_minor: int, reuse_share_bp: int, credit_cap_bp: int, care_bp: ?int} $rules
     * @param list<array{id: int, contract: int, pricing: string, minutes: int, fixed_price_minor: ?int, feature_key: ?string, credit_removed: bool}> $items in catalog order
     * @param list<array{item_id: int, feature_key: string, paid_minor: int}> $sources earlier paid work not yet credited
     * @return array{items: array<int, array{list_price_minor: int, reuse_of_item_id: ?int, reuse_minor: int, credit_minor: int, credit_source_item_id: ?int, price_minor: int}>, contracts: array<int, array<string, int>>, totals: array<string, int>}
     */
    public static function price(array $rules, ?int $rateMinor, int $taxBp, array $items, array $sources = []): array
    {
        usort($sources, static fn (array $a, array $b): int => [$b['paid_minor'], $a['item_id']] <=> [$a['paid_minor'], $b['item_id']]);
        $first = [];
        $used = [];
        $priced = [];
        $contracts = [];
        foreach ($items as $item) {
            $list = $item['pricing'] === 'fixed'
                ? (int) $item['fixed_price_minor']
                : self::listPrice($item['minutes'], $rateMinor ?? 0, $rules['round_to_minor']);
            $feature = $item['feature_key'];
            $reuseOf = null;
            $reuse = 0;
            if ($feature !== null) {
                if (isset($first[$feature])) {
                    $reuseOf = $first[$feature];
                    $reuse = $list - self::share($list, $rules['reuse_share_bp']);
                } else {
                    $first[$feature] = $item['id'];
                }
            }
            $own = $list - $reuse;
            $credit = 0;
            $source = null;
            if ($feature !== null && !$item['credit_removed']) {
                foreach ($sources as $s) {
                    if ($s['feature_key'] !== $feature || isset($used[$s['item_id']])) {
                        continue;
                    }
                    $credit = min($s['paid_minor'], self::share($own, $rules['credit_cap_bp']));
                    if ($credit > 0) {
                        $source = $s['item_id'];
                        $used[$source] = true;
                    }
                    break;
                }
            }
            $priced[$item['id']] = [
                'list_price_minor' => $list, 'reuse_of_item_id' => $reuseOf, 'reuse_minor' => $reuse,
                'credit_minor' => $credit, 'credit_source_item_id' => $source, 'price_minor' => $own - $credit,
            ];
            $c = $contracts[$item['contract']] ?? ['built_alone_minor' => 0, 'reuse_minor' => 0, 'credit_minor' => 0, 'build_minor' => 0];
            $c['built_alone_minor'] += $list;
            $c['reuse_minor'] += $reuse;
            $c['credit_minor'] += $credit;
            $c['build_minor'] += $own - $credit;
            $contracts[$item['contract']] = $c;
        }
        $totals = ['built_alone_minor' => 0, 'reuse_minor' => 0, 'credit_minor' => 0, 'build_minor' => 0, 'care_minor' => 0, 'net_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0];
        foreach ($contracts as $key => $c) {
            $c['care_minor'] = $rules['care_bp'] === null ? 0 : self::share($c['build_minor'], $rules['care_bp']);
            [$net, $tax] = Quotes::totals([$taxBp => $c['build_minor'] + $c['care_minor']], false);
            $c += ['net_minor' => $net, 'tax_minor' => $tax, 'total_minor' => $net + $tax];
            $contracts[$key] = $c;
            foreach ($totals as $name => $sum) {
                $totals[$name] = $sum + $c[$name];
            }
        }

        return ['items' => $priced, 'contracts' => $contracts, 'totals' => $totals];
    }

    /** Minutes ÷ 60 × the rate, on the step: nearest, ties up. */
    public static function listPrice(int $minutes, int $rateMinor, int $step): int
    {
        $step = max(1, $step);

        return intdiv($minutes * $rateMinor * 2 + 60 * $step, 120 * $step) * $step;
    }

    /** A share in basis points, rounded half up. */
    private static function share(int $amount, int $bp): int
    {
        return intdiv($amount * $bp + 5000, 10000);
    }
}
