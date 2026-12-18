<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Document\Print;

use PHPUnit\Framework\TestCase;
use Whity\Core\Document\Print\ScreenSnapshotPrinter;

/**
 * A blocks screen as a dated PDF snapshot (#2864): the closed vocabulary the
 * web app may send, and the flowing payload it becomes.
 */
final class ScreenSnapshotPrinterTest extends TestCase
{
    private ScreenSnapshotPrinter $printer;

    protected function setUp(): void
    {
        $this->printer = new ScreenSnapshotPrinter();
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function snapshot(array $extra = []): array
    {
        return $extra + [
            'lang' => 'en',
            'selections' => [['label' => 'Branch', 'value' => 'Example Bakery Downtown']],
            'content' => [
                ['type' => 'heading', 'level' => 2, 'text' => 'This month'],
                ['type' => 'facts', 'items' => [
                    ['label' => 'Orders', 'value' => '128'],
                    ['label' => 'Revenue', 'value' => 'JOD 4,210.000'],
                ]],
                ['type' => 'chart', 'title' => 'Orders by week', 'valueLabel' => 'Orders', 'highlight' => 1, 'bars' => [
                    ['label' => 'Week 50', 'value' => 30],
                    ['label' => 'Week 51', 'value' => 42.5, 'display' => '42.5'],
                ]],
                ['type' => 'table', 'caption' => 'Latest orders', 'columns' => ['Order', 'Customer'], 'rows' => [
                    ['SO-1001', 'Amro Saleh'],
                    ['SO-1002', 'Awss Haddad'],
                ]],
                ['type' => 'list', 'title' => 'Waiting', 'items' => ['Deliver SO-1001']],
                ['type' => 'note', 'text' => 'Stock levels could not be loaded.'],
                ['type' => 'text', 'text' => 'Plain words.'],
            ],
        ];
    }

    /** @return array{title: string, madeBy: string, madeAt: \DateTimeImmutable, workspace: string, orientation?: string} */
    private static function context(string $orientation = 'portrait'): array
    {
        return [
            'title' => 'Orders board',
            'madeBy' => 'Amro Saleh',
            'madeAt' => new \DateTimeImmutable('2026-12-18 09:05:00', new \DateTimeZone('Asia/Amman')),
            'workspace' => 'Example Bakery',
            'orientation' => $orientation,
        ];
    }

    public function testAValidSnapshotHasNoErrors(): void
    {
        self::assertSame([], $this->printer->errors(self::snapshot()));
    }

    public function testTheHeaderSaysWhoMadeItAndWhenFromTheServerNotTheRequest(): void
    {
        $payload = $this->printer->payload(self::snapshot(['madeBy' => 'Someone else']), self::context());
        $content = $payload['content'];

        self::assertSame(['type' => 'heading', 'level' => 1, 'text' => 'Orders board', 'unnumbered' => true, 'inContents' => false], $content[0]);
        self::assertSame('Made by Amro Saleh on 2026-12-18 at 09:05 (Asia/Amman)', $content[1]['text']);
        self::assertStringContainsString('snapshot', $content[2]['text']);
        // The selections print as key facts right under the header.
        self::assertSame(['type' => 'facts', 'items' => [['label' => 'Branch', 'value' => 'Example Bakery Downtown']]], $content[3]);
        self::assertStringNotContainsString('Someone else', (string) json_encode($payload));
        self::assertSame('Example Bakery · 2026-12-18 09:05', $payload['footer']['end']);
        self::assertSame(2, $payload['header']['fromPage']);
    }

    public function testEachPartPrintsAsItsRenderBlock(): void
    {
        $content = $this->printer->payload(self::snapshot(), self::context())['content'];
        $types = array_column(array_slice($content, 4), 'type');

        self::assertSame(['heading', 'facts', 'barChart', 'heading', 'table', 'list', 'paragraph', 'paragraph'], $types);
        $chart = $content[6];
        self::assertSame('barChart', $chart['type']);
        self::assertSame(1, $chart['highlight']);
        self::assertSame([['label' => 'Week 50', 'value' => 30], ['label' => 'Week 51', 'value' => 42.5, 'display' => '42.5']], $chart['bars']);
        self::assertArrayNotHasKey('colour', $chart);
        // A table's title is a small heading, not a numbered caption.
        self::assertSame('Latest orders', $content[7]['text']);
        self::assertArrayNotHasKey('caption', $content[8]);
        // A note prints in italics.
        self::assertSame([['text' => 'Stock levels could not be loaded.', 'italic' => true]], $content[10]['runs']);
    }

    public function testManyFactsPrintInRowsOfFour(): void
    {
        $items = array_map(static fn (int $i): array => ['label' => "L{$i}", 'value' => (string) $i], range(1, 9));
        $content = $this->printer->payload(self::snapshot(['selections' => [], 'content' => [['type' => 'facts', 'items' => $items]]]), self::context())['content'];

        $facts = array_values(array_filter($content, static fn (array $b): bool => $b['type'] === 'facts'));
        self::assertSame([4, 4, 1], array_map(static fn (array $b): int => count($b['items']), $facts));
    }

    public function testALongListPrintsAsAOneColumnTable(): void
    {
        $items = array_map(static fn (int $i): string => "Item {$i}", range(1, 31));
        $content = $this->printer->payload(self::snapshot(['content' => [['type' => 'list', 'title' => 'All', 'ordered' => true, 'items' => $items]]]), self::context())['content'];
        $last = end($content);

        self::assertSame('table', $last['type']);
        self::assertSame(['All'], $last['columns']);
        self::assertSame(['1. Item 1'], $last['rows'][0]);
        self::assertCount(31, $last['rows']);
    }

    public function testOrientationPicksThePaperAndArabicPrintsRightToLeft(): void
    {
        $portrait = $this->printer->payload(self::snapshot(), self::context());
        $landscape = $this->printer->payload(self::snapshot(['lang' => 'ar']), self::context('landscape'));

        self::assertSame([210.0, 297.0], [$portrait['page']['widthMm'], $portrait['page']['heightMm']]);
        self::assertSame('ltr', $portrait['direction']);
        self::assertSame([297.0, 210.0], [$landscape['page']['widthMm'], $landscape['page']['heightMm']]);
        self::assertSame('rtl', $landscape['direction']);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidSnapshots(): iterable
    {
        yield 'no content' => [['content' => []], '"content" must list'];
        yield 'an unknown part' => [['content' => [['type' => 'iframe', 'src' => 'https://example.com']]], 'must be one of'];
        yield 'a part that is not an object' => [['content' => ['text']], 'must be an object'];
        yield 'a heading at level 1' => [['content' => [['type' => 'heading', 'level' => 1, 'text' => 'x']]], 'level: 2|3'];
        yield 'a ragged table' => [['content' => [['type' => 'table', 'columns' => ['A', 'B'], 'rows' => [['1']]]]], 'one cell per column'];
        yield 'a non-string cell' => [['content' => [['type' => 'table', 'columns' => ['A'], 'rows' => [[1]]]]], 'cells must be strings'];
        yield 'a chart value that is text' => [['content' => [['type' => 'chart', 'bars' => [['label' => 'A', 'value' => '3']]]]], 'a number'];
        yield 'a highlight past the bars' => [['content' => [['type' => 'chart', 'highlight' => 2, 'bars' => [['label' => 'A', 'value' => 3]]]]], 'index of one of its bars'];
        yield 'too many bars' => [['content' => [['type' => 'chart', 'bars' => array_fill(0, 41, ['label' => 'A', 'value' => 1])]]], 'must list 1-40'];
        yield 'a language Whity does not print' => [['lang' => 'fr'], '"lang" must be en or ar'];
        yield 'a malformed selection' => [['selections' => [['label' => 'A']]], 'selections[0]'];
        yield 'too many parts' => [['content' => array_fill(0, ScreenSnapshotPrinter::MAX_PARTS + 1, ['type' => 'text', 'text' => 'x'])], 'at most 300 parts'];
    }

    /**
     * @param array<string, mixed> $extra
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSnapshots')]
    public function testAnInvalidSnapshotIsRefusedWithASentenceNamingThePart(array $extra, string $message): void
    {
        $errors = $this->printer->errors(self::snapshot($extra));

        self::assertNotSame([], $errors);
        self::assertStringContainsString($message, implode(' ', $errors));
    }

    public function testTheFileNameIsTheScreenAndTheDay(): void
    {
        $at = new \DateTimeImmutable('2026-12-18 23:30:00', new \DateTimeZone('UTC'));

        self::assertSame('orders-board-2026-12-18.pdf', ScreenSnapshotPrinter::fileName('orders-board', $at));
        self::assertSame('screen-2026-12-18.pdf', ScreenSnapshotPrinter::fileName('', $at));
        self::assertSame('rm-2026-12-18.pdf', ScreenSnapshotPrinter::fileName('"; rm', $at));
    }
}
