<?php

declare(strict_types=1);

namespace Tests\Sdk\Frontend;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Sdk\Frontend\Blocks\BlockContract;
use Whity\Sdk\Frontend\Blocks\BlockText;
use Whity\Sdk\Frontend\Blocks\BlockValidator;

/**
 * #2860: status, target, sparkline and drill-down links on `dataStat`, and
 * drill-down links on `dataList` items and `chart` points.
 *
 * The `href` on all three is the SAME templated internal path a
 * `dataTable.rowActions` href is, so these tests also pin that the two are
 * judged by one rule: whatever one refuses, the other refuses.
 */
final class BlockStatDrillDownTest extends TestCase
{
    /**
     * @param array<string, mixed> $props
     *
     * @return array{ok: bool, errors: list<string>}
     */
    private static function stat(array $props): array
    {
        return BlockValidator::validate([[
            'type' => 'dataStat',
            'source' => '/api/v1/acme/kpis/attendance',
            'label' => 'Attendance',
            'valueField' => 'value',
            ...$props,
        ]]);
    }

    public function testTheContractDeclaresTheNewPropsAsOptional(): void
    {
        $stat = BlockContract::rulesFor('dataStat');
        $this->assertNotNull($stat);
        foreach (['statusField' => 'string', 'statusLabels' => 'statusLabels', 'targetField' => 'string', 'sparklineField' => 'string', 'href' => 'rowHref'] as $prop => $kind) {
            $this->assertSame(['type' => $kind, 'required' => false], $stat['props'][$prop] ?? null, $prop);
        }

        foreach (['dataList', 'chart'] as $type) {
            $rules = BlockContract::rulesFor($type);
            $this->assertNotNull($rules);
            $this->assertSame(['type' => 'rowHref', 'required' => false], $rules['props']['href'] ?? null, $type);
        }
    }

    public function testAFullDecisionTileIsValid(): void
    {
        $result = self::stat([
            'statusField' => 'status',
            'statusLabels' => ['good' => 'Healthy', 'bad' => ['en' => 'Behind', 'ar' => 'متأخر']],
            'targetField' => 'target',
            'sparklineField' => 'history',
            'href' => '/plugins/acme/sections/{id}?term={term}',
        ]);

        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
    }

    public function testListItemsAndChartPointsMayLink(): void
    {
        $result = BlockValidator::validate([
            ['type' => 'dataList', 'source' => '/api/v1/acme/sections', 'itemField' => 'name', 'href' => '/plugins/acme/sections/{id}'],
            [
                'type' => 'chart',
                'source' => '/api/v1/acme/sections/by-status',
                'chartType' => 'bar',
                'xField' => 'status',
                'series' => [['key' => 'count', 'label' => 'Sections', 'color' => 1]],
                'href' => '/plugins/acme/sections?status={status}',
            ],
        ]);

        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function badHrefs(): iterable
    {
        yield 'absolute URL' => ['https://example.com/x'];
        yield 'protocol-relative' => ['//example.com/x'];
        yield 'relative without slash' => ['sections/{id}'];
        yield 'empty' => [''];
        yield 'not a string' => [42];
    }

    #[DataProvider('badHrefs')]
    public function testEveryDrillDownHrefRefusesWhatARowActionHrefRefuses(mixed $href): void
    {
        $rowAction = BlockValidator::validate([[
            'type' => 'dataTable',
            'source' => '/api/v1/acme/sections',
            'columns' => [['key' => 'name', 'label' => 'Name']],
            'rowActions' => [['label' => 'Open', 'href' => $href]],
        ]]);
        $this->assertFalse($rowAction['ok'], 'the row-action rule this reuses must refuse it too');

        $stat = self::stat(['href' => $href]);
        $this->assertFalse($stat['ok']);
        $this->assertStringContainsString("'dataStat.href' must be an internal path", implode('; ', $stat['errors']));

        $list = BlockValidator::validate([[
            'type' => 'dataList', 'source' => '/api/v1/acme/sections', 'itemField' => 'name', 'href' => $href,
        ]]);
        $this->assertFalse($list['ok']);

        $chart = BlockValidator::validate([[
            'type' => 'chart',
            'source' => '/api/v1/acme/rows',
            'chartType' => 'line',
            'series' => [['key' => 'n', 'label' => 'N', 'color' => 2]],
            'href' => $href,
        ]]);
        $this->assertFalse($chart['ok']);
    }

    public function testStatusLabelsRefuseAnUnknownStatus(): void
    {
        $result = self::stat(['statusField' => 'status', 'statusLabels' => ['great' => 'Great']]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString("keys must be one of [good, warning, bad, neutral], got 'great'", implode('; ', $result['errors']));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function badStatusLabels(): iterable
    {
        yield 'a list' => [['On track']];
        yield 'empty' => [[]];
        yield 'a string' => ['On track'];
        yield 'blank word' => [['good' => '  ']];
        yield 'a number' => [['good' => 1]];
        yield 'localized with no words' => [['good' => ['en' => '', 'ar' => '']]];
    }

    #[DataProvider('badStatusLabels')]
    public function testStatusLabelsMustBeWordsKeyedByStatus(mixed $labels): void
    {
        $this->assertFalse(self::stat(['statusLabels' => $labels])['ok']);
    }

    public function testStatusLabelsAreServedInTheReadersLanguage(): void
    {
        $node = [
            'type' => 'dataStat',
            'statusLabels' => ['good' => ['en' => 'Healthy', 'ar' => 'سليم'], 'bad' => 'Behind'],
        ];

        $this->assertSame(['good' => 'سليم', 'bad' => 'Behind'], BlockText::resolve($node, 'ar')['statusLabels']);
        $this->assertSame(['good' => 'Healthy', 'bad' => 'Behind'], BlockText::resolve($node, 'en')['statusLabels']);
    }
}
