<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Document\Print;

use PHPUnit\Framework\TestCase;
use Whity\Core\Document\Print\PrintLabels;
use Whity\Core\Document\Print\WhityDocumentPrinter;

/**
 * E.16 and #2858: a Chart block prints as a table of its values. A source
 * whose points carry a target (a bullet: a value against its target) prints
 * the target beside the value, in ink like everything else on paper (6.3).
 */
final class ChartPrintTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $data
     * @return array<string, mixed>
     */
    private static function printedChart(?array $data): array
    {
        $printer = new WhityDocumentPrinter(
            [],
            [],
            static fn (array $ref): ?array => null,
            static fn (string $key): ?array => $key === 'attainment' ? $data : null,
            static fn (string $id): ?string => null,
            new PrintLabels(),
        );
        $payload = $printer->payload([
            'title' => 'Attainment',
            'lang' => 'en',
            'blocks' => [['type' => 'chart', 'chart' => 'bar', 'source' => ['query' => 'attainment'], 'title' => 'By branch']],
        ], null, null, null);

        foreach ($payload['content'] as $element) {
            if (($element['type'] ?? null) === 'table') {
                return $element;
            }
        }
        self::fail('The chart printed no table');
    }

    public function testPointsWithATargetPrintTheTargetBesideTheValue(): void
    {
        $table = self::printedChart([
            'value_label' => 'Attainment',
            'points' => [
                ['label' => 'Example Bakery', 'value' => 68, 'target' => 70],
                ['label' => 'Example Florist', 'value' => 81.5, 'target' => 75],
                ['label' => 'Example Cafe', 'value' => 40],
            ],
        ]);

        self::assertSame(['', 'Attainment', 'Target'], $table['columns']);
        self::assertSame([
            ['Example Bakery', '68', '70'],
            ['Example Florist', '81.5', '75'],
            ['Example Cafe', '40', ''],
        ], $table['rows']);
        self::assertSame('By branch', $table['caption']);
        // Ink only (6.3): the printed table carries no colour of its own.
        self::assertArrayNotHasKey('color', $table);
    }

    public function testPointsWithoutATargetPrintAsBefore(): void
    {
        $table = self::printedChart([
            'value_label' => 'Documents',
            'points' => [['label' => 'Jan', 'value' => 3], ['label' => 'Feb', 'value' => 5]],
        ]);

        self::assertSame(['', 'Documents'], $table['columns']);
        self::assertSame([['Jan', '3'], ['Feb', '5']], $table['rows']);
    }

    public function testATargetThatIsNotANumberIsNotPrinted(): void
    {
        $table = self::printedChart([
            'value_label' => 'Documents',
            'points' => [['label' => 'Jan', 'value' => 3, 'target' => 'lots']],
        ]);

        self::assertSame(['', 'Documents'], $table['columns']);
    }
}
