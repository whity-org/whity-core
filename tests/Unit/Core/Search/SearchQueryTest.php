<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Search;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Search\SearchHit;
use Whity\Core\Search\SearchQuery;
use Whity\Core\Search\SearchScore;

/** How what was typed is read, and how a record is judged against it (WHIT-2300). */
final class SearchQueryTest extends TestCase
{
    private const NOW = '2026-12-31 09:00:00';

    /** @return iterable<string, array{string, string, string}> */
    public static function times(): iterable
    {
        yield 'last month' => ['invoices last month', '2026-11-01', '2026-12-01'];
        yield 'in Arabic' => ['الشهر الماضي', '2026-11-01', '2026-12-01'];
        yield 'next month, over the new year' => ['next month', '2027-01-01', '2027-02-01'];
        yield 'the nearest January' => ['january', '2027-01-01', '2027-02-01'];
        yield 'the nearest September' => ['sept', '2026-09-01', '2026-10-01'];
        yield 'a month of a year' => ['march 2025', '2025-03-01', '2025-04-01'];
        yield 'in the Levant' => ['تشرين الثاني', '2026-11-01', '2026-12-01'];
        yield 'yesterday' => ['yesterday', '2026-12-30', '2026-12-31'];
        yield 'last week' => ['last week', '2026-12-21', '2026-12-28'];
        yield 'a year' => ['2025', '2025-01-01', '2026-01-01'];
    }

    #[DataProvider('times')]
    public function testATimeIsReadFromNow(string $typed, string $from, string $to): void
    {
        $times = array_values(array_filter(array_map(static fn ($term) => $term->time, $this->read($typed)->terms)));
        self::assertSame(["{$from} 00:00:00", "{$to} 00:00:00"], $times[0]);
    }

    public function testPhrasesFillersAndNumbers(): void
    {
        self::assertSame(['fixes', 'ovens'], $this->words('the guy who fixes ovens'));
        self::assertSame(['who'], $this->words('who'), 'a small word alone is still a search');
        self::assertSame(['not paid', 'northwind'], $this->words('not paid northwind'));
        self::assertSame(['unpaid'], $this->read('not paid')->terms[0]->states);
        self::assertSame(['079 555 0142'], $this->words('٠٧٩ ٥٥٥ ٠١٤٢'));
        self::assertSame([], $this->words('%% __ .*'));
        self::assertCount(8, $this->read(implode(' ', range('b', 'z')))->terms);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function pairs(): iterable
    {
        foreach ([
            ['invioce', 'Invoice', true], ['kichen', 'Kitchen', true], ['compalint', 'Complaint', true], ['helicoptre', 'Helicopter', true],
            ['but5', 'BUT-5', true], ['114', 'INV-2026-0114', true], ['0795550142', '079 555 0142', true], ['الفرن', 'أفران', true],
            ['cat', 'car', false], ['0114', '0115', false], ['paid', 'unpaid', false], ['house', 'horse race', true], ['rice', 'price', false],
        ] as [$typed, $title, $found]) {
            yield "{$typed} for {$title}" => [$typed, $title, $found];
        }
    }

    #[DataProvider('pairs')]
    public function testHowCloseIsCloseEnough(string $typed, string $title, bool $found): void
    {
        $match = SearchScore::of($this->read($typed), new SearchHit('x', '1', $title), ['title' => [$title, 1.5]]);
        self::assertSame($found, $match !== null);
    }

    public function testTheExactOneBeatsTheCloseOneAndTheNewerBreaksATie(): void
    {
        $query = $this->read('sunrise order');
        $titles = ['1' => 'Sunrise order', '2' => 'Sunrise order', '3' => 'Sunrize order', '4' => 'Order for Sunrise', '5' => 'Another order'];
        $matches = [];
        foreach ($titles as $id => $title) {
            $matches[] = SearchScore::of($query, new SearchHit('x', (string) $id, $title), ['title' => [$title, 1.5]], [], "2026-01-0{$id} 00:00:00");
        }
        $order = array_map(static fn ($match): string => $match->hit->id, SearchScore::best(array_values(array_filter($matches))));
        self::assertSame(['2', '1', '4', '3'], array_slice($order, 0, 4));
    }

    private function read(string $typed): SearchQuery
    {
        return SearchQuery::read($typed, new DateTimeImmutable(self::NOW));
    }

    /** @return list<string> */
    private function words(string $typed): array
    {
        return array_map(static fn ($term): string => $term->word, $this->read($typed)->terms);
    }
}
