<?php

declare(strict_types=1);

namespace Whity\Tests\Unit\Core\Form\Print;

use PHPUnit\Framework\TestCase;
use Whity\Core\Form\Print\FormPrintLabels;
use Whity\Core\Form\Print\ReviewSheet;

/** The sheet a reviewer writes on: its signature stays on the page of its questions. */
final class ReviewSheetTest extends TestCase
{
    /**
     * @param list<array{label: string, options: list<string>, long: bool}> $inputs
     * @return list<int> The writing lines under each question that has some.
     */
    private static function lines(string $subject, array $inputs): array
    {
        $blocks = (new ReviewSheet())->build([
            'kind' => ReviewSheet::REVIEW,
            'stage' => 'Office',
            'subject' => $subject,
            'reference' => '',
            'receivedAt' => '2026-12-19 08:00:00',
            'person' => 'Omar Zaki',
            'inputs' => $inputs,
            'canAsk' => true,
            'canSendBack' => true,
        ], new FormPrintLabels('en'));

        return array_values(array_filter(array_map(static fn (array $block): int => (int) ($block['answer']['lines'] ?? 0), $blocks)));
    }

    public function testAShortSheetKeepsAllItsRoom(): void
    {
        self::assertSame([5, 3], self::lines('Short walks', []));
    }

    public function testALongTitleAndMoreQuestionsTakeLinesAndNoQuestionLosesItsLast(): void
    {
        $asked = array_fill(0, 2, ['label' => 'Supervisor', 'options' => [], 'long' => false]);
        self::assertSame([2, 1, 1, 1], self::lines('Short walks', $asked));
        self::assertSame([1, 1, 1, 1], self::lines(str_repeat('A long title ', 12), $asked));
        self::assertSame([1, 1, 1, 1, 1, 1, 1, 1], self::lines(str_repeat('A long title ', 30), [...$asked, ...$asked, ...$asked]));
    }
}
