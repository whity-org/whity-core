<?php

declare(strict_types=1);

namespace Tests\Sdk;

use Tests\Support\FakeRewardsDataset;
use Whity\Sdk\Feed\Condition;
use Whity\Sdk\Feed\Dataset;
use Whity\Sdk\Feed\Field;
use Whity\Sdk\Testing\FeedDatasetContractTestCase;

/**
 * The SDK's feed dataset kit (SDK 1.203, WHIT-1554) run against a dataset in
 * memory, as a plugin author runs it against theirs, and the value classes'
 * own rules.
 */
final class FeedDatasetContractTest extends FeedDatasetContractTestCase
{
    private ?FakeRewardsDataset $dataset = null;

    protected function dataset(): Dataset
    {
        return $this->dataset ??= new FakeRewardsDataset();
    }

    protected function seed(int $workspaceId, int $rows): void
    {
        $dataset = $this->dataset();
        self::assertInstanceOf(FakeRewardsDataset::class, $dataset);
        for ($i = 0; $i < $rows; $i++) {
            // Out of key order on purpose: paging by change must still hold.
            $dataset->add($workspaceId, 'Free coffee ' . $i, sprintf('2026-12-0%d 09:00:00', 9 - $i));
        }
    }

    public function testAFieldIsNamedTypedAndLabelled(): void
    {
        foreach ([
            static fn (): Field => new Field('Bad Name', Field::STRING, ['en' => 'x', 'ar' => 'س']),
            static fn (): Field => new Field('total', 'float', ['en' => 'x', 'ar' => 'س']),
            static fn (): Field => new Field('total', Field::STRING, ['en' => 'x', 'ar' => '']),
            static fn (): Field => new Field('total', Field::DECIMAL, ['en' => 'x', 'ar' => 'س'], true),
        ] as $make) {
            try {
                $make();
                self::fail('a bad field was accepted');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testAConditionComparesLikeSql(): void
    {
        self::assertTrue((new Condition('n', 'ge', 3))->matches('3'));
        self::assertFalse((new Condition('n', 'gt', 3))->matches(3));
        self::assertTrue((new Condition('at', 'lt', '2026-12-02 00:00:00'))->matches('2026-12-01 23:59:59'));
        self::assertTrue((new Condition('n', 'eq', null))->matches(null));
        self::assertTrue((new Condition('n', 'ne', null))->matches(0));
        self::assertFalse((new Condition('n', 'ne', 3))->matches(null), 'an empty value meets no comparison with a value');
        self::assertSame('<>', (new Condition('n', 'ne', 3))->sqlOperator());
        $this->expectException(\InvalidArgumentException::class);
        new Condition('n', 'like', 'x');
    }
}
