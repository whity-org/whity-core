<?php

declare(strict_types=1);

namespace Tests\Core\Proposals;

use PHPUnit\Framework\TestCase;
use Whity\Core\Proposals\ProposalPricer;

/**
 * The pricing rules (WHIT-1479, design section 44 §5.3), starting with the
 * spec's own example (§5.4): Example Bakery's ordering app.
 */
final class ProposalPricerTest extends TestCase
{
    private const RULES = ['round_to_minor' => 5000, 'reuse_share_bp' => 4000, 'credit_cap_bp' => 6000, 'care_bp' => null];

    public function testTheSpecsExample(): void
    {
        $priced = ProposalPricer::price(self::RULES, 33500, 1600, [
            self::item(1, 1800, 'found'), self::item(2, 960), self::item(3, 1200, 'found'), self::item(4, 300),
        ], [['item_id' => 90, 'feature_key' => 'found', 'paid_minor' => 900000]]);

        self::assertSame([1005000, 535000, 670000, 170000], array_column($priced['items'], 'list_price_minor'));
        self::assertSame(603000, $priced['items'][1]['credit_minor'], '60% of 1,005.000');
        self::assertSame(90, $priced['items'][1]['credit_source_item_id']);
        self::assertSame(1, $priced['items'][3]['reuse_of_item_id']);
        self::assertSame(402000, $priced['items'][3]['reuse_minor']);
        self::assertSame([402000, 535000, 268000, 170000], array_column($priced['items'], 'price_minor'));
        self::assertSame(
            ['built_alone_minor' => 2380000, 'reuse_minor' => 402000, 'credit_minor' => 603000, 'build_minor' => 1375000, 'care_minor' => 0, 'net_minor' => 1375000, 'tax_minor' => 220000, 'total_minor' => 1595000],
            $priced['totals']
        );
    }

    public function testListPricesGoToTheNearestStepTiesUp(): void
    {
        self::assertSame(170000, ProposalPricer::listPrice(300, 33500, 5000), '167.500 is halfway, so up');
        self::assertSame(165000, ProposalPricer::listPrice(299, 33400, 5000));
        self::assertSame(2792, ProposalPricer::listPrice(5, 33500, 0), 'no step: the nearest smallest unit');
        self::assertSame(0, ProposalPricer::listPrice(0, 33500, 5000));
    }

    public function testEachSourceIsUsedOnceTheBestFirstAndNeverForMoreThanWasPaid(): void
    {
        $sources = [
            ['item_id' => 90, 'feature_key' => 'found', 'paid_minor' => 50000],
            ['item_id' => 91, 'feature_key' => 'found', 'paid_minor' => 100000],
            ['item_id' => 92, 'feature_key' => 'chat', 'paid_minor' => 999999],
        ];
        $items = [self::item(1, 600, 'found'), self::item(2, 600, 'found'), self::item(3, 600, 'found'), self::item(4, 600)];
        $priced = ProposalPricer::price(self::RULES, 30000, 0, $items, $sources)['items'];
        self::assertSame([91, 90, null, null], array_column($priced, 'credit_source_item_id'));
        self::assertSame([100000, 50000, 0, 0], array_column($priced, 'credit_minor'));

        $items[0]['credit_removed'] = true;
        $priced = ProposalPricer::price(self::RULES, 30000, 0, $items, $sources)['items'];
        self::assertSame([null, 91, 90, null], array_column($priced, 'credit_source_item_id'), 'a credit left out goes to the next item');
        self::assertSame(72000, $priced[2]['credit_minor'], '60% of the 120.000 left after shared work');
    }

    public function testEachContractHasItsOwnCareAndTaxAndTheTotalIsTheirSum(): void
    {
        $fixed = ['pricing' => 'fixed', 'fixed_price_minor' => 33333] + self::item(1, 0);
        $priced = ProposalPricer::price(['care_bp' => 1500] + self::RULES, null, 1600, [$fixed, ['id' => 2, 'contract' => 7] + $fixed]);
        self::assertSame(5000, $priced['contracts'][0]['care_minor'], '15% of 33.333, rounded');
        self::assertSame(38333, $priced['contracts'][0]['net_minor']);
        self::assertSame(6133, $priced['contracts'][0]['tax_minor']);
        self::assertSame(2 * 6133, $priced['totals']['tax_minor']);
        self::assertSame($priced['contracts'][0]['total_minor'] + $priced['contracts'][7]['total_minor'], $priced['totals']['total_minor']);
    }

    /** @return array{id: int, contract: int, pricing: string, minutes: int, fixed_price_minor: ?int, feature_key: ?string, credit_removed: bool} */
    private static function item(int $id, int $minutes, ?string $feature = null): array
    {
        return ['id' => $id, 'contract' => 0, 'pricing' => 'hours', 'minutes' => $minutes, 'fixed_price_minor' => null, 'feature_key' => $feature, 'credit_removed' => false];
    }
}
